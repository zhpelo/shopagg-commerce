<?php
declare(strict_types=1);

namespace Shopagg\Commerce\Services;

use App\Plugins\Contracts\OrderManagerInterface;
use App\Plugins\DTO\OrderRef;
use App\Plugins\PluginContext;
use Shopagg\Commerce\Domain\InventoryService;
use Shopagg\Commerce\Domain\OrderStateMachine;
use Shopagg\Commerce\Domain\Support;

final class OrderService implements OrderManagerInterface
{
    public function __construct(private PluginContext $plugin) {}

    public function find(string|int $id): ?OrderRef
    {
        $row = is_int($id) || ctype_digit((string)$id)
            ? $this->getOrderById((int)$id)
            : $this->getOrderByNumber((string)$id);
        return $row ? $this->toOrderRef($row) : null;
    }

    public function changeStatus(string|int $id, string $status): OrderRef
    {
        $row = is_int($id) || ctype_digit((string)$id)
            ? $this->getOrderById((int)$id)
            : $this->getOrderByNumber((string)$id);
        if ($row === null) {
            throw new \InvalidArgumentException('订单不存在');
        }

        $this->transition((int)$row['id'], $status, 'system', '', '状态变更');
        $updated = $this->getOrderById((int)$row['id']);
        return $this->toOrderRef($updated);
    }

    public function forMember(string|int $memberId, array $filters = []): array
    {
        $table = $this->plugin->database()->table('orders');
        $rows = $this->plugin->database()->fetchAll(
            "SELECT * FROM {$table} WHERE member_id = :mid ORDER BY id DESC LIMIT 100",
            [':mid' => (int)$memberId]
        );
        return array_map(fn(array $r): OrderRef => $this->toOrderRef($r), $rows);
    }

    public function getOrderById(int $id): ?array
    {
        return $this->plugin->database()->fetchOne(
            'SELECT * FROM ' . $this->plugin->database()->table('orders') . ' WHERE id = :id',
            [':id' => $id]
        );
    }

    public function getOrderByNumber(string $number): ?array
    {
        return $this->plugin->database()->fetchOne(
            'SELECT * FROM ' . $this->plugin->database()->table('orders') . ' WHERE order_number = :num',
            [':num' => trim($number)]
        );
    }

    public function getOrderItems(int $orderId): array
    {
        return $this->plugin->database()->fetchAll(
            'SELECT * FROM ' . $this->plugin->database()->table('order_items') . ' WHERE order_id = :oid ORDER BY id ASC',
            [':oid' => $orderId]
        );
    }

    public function getOrderShipments(int $orderId): array
    {
        return $this->plugin->database()->fetchAll(
            'SELECT * FROM ' . $this->plugin->database()->table('order_shipments') . ' WHERE order_id = :oid ORDER BY id DESC',
            [':oid' => $orderId]
        );
    }

    public function getOrderEvents(int $orderId): array
    {
        return $this->plugin->database()->fetchAll(
            'SELECT * FROM ' . $this->plugin->database()->table('order_events') . ' WHERE order_id = :oid ORDER BY id DESC',
            [':oid' => $orderId]
        );
    }

    public function getOrderPaymentAttempts(int $orderId): array
    {
        return $this->plugin->database()->fetchAll(
            'SELECT * FROM ' . $this->plugin->database()->table('payment_attempts') . ' WHERE order_id = :oid ORDER BY id DESC',
            [':oid' => $orderId]
        );
    }

    public function listOrders(string $status = '', string $query = '', int $limit = 50, int $offset = 0): array
    {
        $table = $this->plugin->database()->table('orders');
        $where = ['1=1'];
        $params = [];
        if ($status !== '' && isset(OrderStateMachine::allStatuses()[$status])) {
            $where[] = 'status = :st';
            $params[':st'] = $status;
        }
        $q = trim($query);
        if ($q !== '') {
            $where[] = '(order_number LIKE :q OR customer_email LIKE :q OR customer_name LIKE :q)';
            $params[':q'] = '%' . $q . '%';
        }
        $sqlWhere = implode(' AND ', $where);
        $totalRow = $this->plugin->database()->fetchOne("SELECT COUNT(*) AS cnt FROM {$table} WHERE {$sqlWhere}", $params);
        $items = $this->plugin->database()->fetchAll(
            "SELECT * FROM {$table} WHERE {$sqlWhere} ORDER BY id DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $params
        );
        return [
            'total' => (int)($totalRow['cnt'] ?? 0),
            'items' => $items,
        ];
    }

    public function recordEvent(
        int $orderId,
        string $eventType,
        string $actorType,
        string $actorId,
        string $message,
        array $context = []
    ): void {
        $table = $this->plugin->database()->table('order_events');
        $stmt = $this->plugin->database()->prepare(
            "INSERT INTO {$table} (order_id, event_type, actor_type, actor_id, message, context_json, created_at)
             VALUES (:oid, :type, :atype, :aid, :msg, :ctx, :now)"
        );
        $stmt->bindValue(':oid', $orderId, SQLITE3_INTEGER);
        $stmt->bindValue(':type', $eventType, SQLITE3_TEXT);
        $stmt->bindValue(':atype', $actorType, SQLITE3_TEXT);
        $stmt->bindValue(':aid', $actorId, SQLITE3_TEXT);
        $stmt->bindValue(':msg', $message, SQLITE3_TEXT);
        $stmt->bindValue(':ctx', json_encode($context, JSON_UNESCAPED_UNICODE), SQLITE3_TEXT);
        $stmt->bindValue(':now', Support::nowIso(), SQLITE3_TEXT);
        $stmt->execute();
    }

    public function markPaid(int $orderId, string $actorType, string $actorId, string $note = '', ?string $transactionId = null): array
    {
        $order = $this->transition($orderId, OrderStateMachine::STATUS_PAID, $actorType, $actorId, $note !== '' ? $note : '确认收款成功', [
            'transaction_id' => $transactionId,
        ]);
        $mailer = new OrderMailerService($this->plugin);
        $mailer->enqueuePaymentConfirmation($order, $this->getOrderItems($orderId), $transactionId);
        $mailer->enqueueMerchantAlert($order, $this->getOrderItems($orderId), 'paid');
        $this->plugin->events()->dispatch('order.paid', ['order_id' => $orderId, 'order_number' => $order['order_number']]);
        return $order;
    }

    public function shipOrder(
        int $orderId,
        string $carrier,
        string $trackingNumber,
        string $trackingUrl,
        string $note,
        string $actorId
    ): array {
        $carrier = trim($carrier);
        $trackingNumber = trim($trackingNumber);
        if ($carrier === '' || $trackingNumber === '') {
            throw new \InvalidArgumentException('请填写物流承运商和运单号');
        }

        $now = Support::nowIso();
        $shipmentTable = $this->plugin->database()->table('order_shipments');
        $order = $this->plugin->database()->transaction(function () use ($orderId, $carrier, $trackingNumber, $trackingUrl, $note, $actorId, $now, $shipmentTable): array {
            $current = $this->getOrderById($orderId);
            if ($current === null) {
                throw new \InvalidArgumentException('订单不存在');
            }
            OrderStateMachine::assertTransition((string)$current['status'], OrderStateMachine::STATUS_SHIPPED);

            $stmt = $this->plugin->database()->prepare(
                "INSERT INTO {$shipmentTable} (order_id, carrier, tracking_number, tracking_url, note, shipped_at)
                 VALUES (:oid, :car, :tn, :turl, :note, :now)"
            );
            $stmt->bindValue(':oid', $orderId, SQLITE3_INTEGER);
            $stmt->bindValue(':car', $carrier, SQLITE3_TEXT);
            $stmt->bindValue(':tn', $trackingNumber, SQLITE3_TEXT);
            $stmt->bindValue(':turl', trim($trackingUrl), SQLITE3_TEXT);
            $stmt->bindValue(':note', trim($note), SQLITE3_TEXT);
            $stmt->bindValue(':now', $now, SQLITE3_TEXT);
            $stmt->execute();

            $ordersTable = $this->plugin->database()->table('orders');
            $u = $this->plugin->database()->prepare(
                "UPDATE {$ordersTable} SET status = :st, shipped_at = :now, updated_at = :now WHERE id = :id"
            );
            $u->bindValue(':st', OrderStateMachine::STATUS_SHIPPED, SQLITE3_TEXT);
            $u->bindValue(':now', $now, SQLITE3_TEXT);
            $u->bindValue(':id', $orderId, SQLITE3_INTEGER);
            $u->execute();

            $this->recordEvent($orderId, 'order.shipped', 'admin', $actorId, "已发货：{$carrier} / {$trackingNumber}", [
                'carrier' => $carrier,
                'tracking_number' => $trackingNumber,
                'tracking_url' => trim($trackingUrl),
            ]);

            return $this->getOrderById($orderId);
        });

        $mailer = new OrderMailerService($this->plugin);
        $mailer->enqueueShipmentNotice($order, $this->getOrderItems($orderId), [
            'carrier' => $carrier,
            'tracking_number' => $trackingNumber,
            'tracking_url' => trim($trackingUrl),
            'note' => trim($note),
        ]);
        $this->plugin->events()->dispatch('order.shipped', ['order_id' => $orderId, 'order_number' => $order['order_number']]);
        return $order;
    }

    public function cancelOrExpire(int $orderId, string $targetStatus, string $actorType, string $actorId, string $reason): array
    {
        if (!in_array($targetStatus, [OrderStateMachine::STATUS_CANCELLED, OrderStateMachine::STATUS_EXPIRED], true)) {
            throw new \InvalidArgumentException('无效的关闭状态');
        }
        return $this->transition($orderId, $targetStatus, $actorType, $actorId, $reason);
    }

    public function refundOrder(int $orderId, string $reason, bool $restock, string $actorId): array
    {
        $order = $this->getOrderById($orderId);
        if ($order === null) {
            throw new \InvalidArgumentException('订单不存在');
        }
        OrderStateMachine::assertTransition((string)$order['status'], OrderStateMachine::STATUS_REFUNDED);

        // 若存在线上网关成功交易，先调用支付网关执行退款
        $coordinator = new PaymentCoordinator($this->plugin);
        $coordinator->refundIfOnline($order, $reason);

        return $this->plugin->database()->transaction(function () use ($orderId, $reason, $restock, $actorId): array {
            $current = $this->getOrderById($orderId);
            $now = Support::nowIso();
            $invState = (string)($current['inventory_state'] ?? 'none');
            $nextInvState = $invState;

            if ($restock && $invState === 'committed') {
                (new InventoryService($this->plugin->database()))->restockItems($this->getOrderItems($orderId));
                $nextInvState = 'restocked';
            }

            $ordersTable = $this->plugin->database()->table('orders');
            $stmt = $this->plugin->database()->prepare(
                "UPDATE {$ordersTable} SET status = :st, inventory_state = :inv, updated_at = :now WHERE id = :id"
            );
            $stmt->bindValue(':st', OrderStateMachine::STATUS_REFUNDED, SQLITE3_TEXT);
            $stmt->bindValue(':inv', $nextInvState, SQLITE3_TEXT);
            $stmt->bindValue(':now', $now, SQLITE3_TEXT);
            $stmt->bindValue(':id', $orderId, SQLITE3_INTEGER);
            $stmt->execute();

            $this->recordEvent($orderId, 'order.refunded', 'admin', $actorId, '已执行订单退款' . ($reason !== '' ? '：' . $reason : ''), [
                'reason' => $reason,
                'restocked' => $restock && $invState === 'committed',
            ]);
            return $this->getOrderById($orderId);
        });
    }

    public function transition(
        int $orderId,
        string $targetStatus,
        string $actorType,
        string $actorId,
        string $message,
        array $context = []
    ): array {
        return $this->plugin->database()->transaction(function () use ($orderId, $targetStatus, $actorType, $actorId, $message, $context): array {
            $current = $this->getOrderById($orderId);
            if ($current === null) {
                throw new \InvalidArgumentException('订单不存在');
            }
            $from = (string)$current['status'];
            if ($from === $targetStatus) {
                return $current;
            }
            OrderStateMachine::assertTransition($from, $targetStatus);

            $now = Support::nowIso();
            $invState = (string)($current['inventory_state'] ?? 'none');
            $nextInvState = $invState;
            $inventory = new InventoryService($this->plugin->database());
            $items = $this->getOrderItems($orderId);

            if ($targetStatus === OrderStateMachine::STATUS_PAID && $invState === 'reserved') {
                $inventory->commitItems($items);
                $nextInvState = 'committed';
            } elseif (in_array($targetStatus, [OrderStateMachine::STATUS_CANCELLED, OrderStateMachine::STATUS_EXPIRED], true) && $invState === 'reserved') {
                $inventory->releaseItems($items);
                $nextInvState = 'released';
            }

            $ordersTable = $this->plugin->database()->table('orders');
            $extraSql = '';
            if ($targetStatus === OrderStateMachine::STATUS_PAID) {
                $extraSql = ', paid_at = :now';
            } elseif ($targetStatus === OrderStateMachine::STATUS_COMPLETED) {
                $extraSql = ', completed_at = :now';
            }

            $stmt = $this->plugin->database()->prepare(
                "UPDATE {$ordersTable} SET status = :st, inventory_state = :inv, updated_at = :now{$extraSql} WHERE id = :id"
            );
            $stmt->bindValue(':st', $targetStatus, SQLITE3_TEXT);
            $stmt->bindValue(':inv', $nextInvState, SQLITE3_TEXT);
            $stmt->bindValue(':now', $now, SQLITE3_TEXT);
            $stmt->bindValue(':id', $orderId, SQLITE3_INTEGER);
            $stmt->execute();

            $this->recordEvent($orderId, 'order.status.' . $targetStatus, $actorType, $actorId, $message, $context);
            return $this->getOrderById($orderId);
        });
    }

    public function toOrderRef(array $row): OrderRef
    {
        return new OrderRef(
            (int)$row['id'],
            (string)$row['order_number'],
            isset($row['member_id']) ? (int)$row['member_id'] : null,
            Support::money((int)$row['total_minor'], (string)$row['currency']),
            (string)$row['status'],
            [
                'customer_name' => (string)$row['customer_name'],
                'customer_email' => (string)$row['customer_email'],
                'payment_method' => (string)$row['payment_method'],
            ]
        );
    }
}
