<?php
declare(strict_types=1);

namespace Shopagg\Commerce\Services;

use App\Plugins\Contracts\PaymentGatewayInterface;
use App\Plugins\Contracts\PaymentReconcilerInterface;
use App\Plugins\DTO\PaymentRequest;
use App\Plugins\DTO\PaymentResult;
use App\Plugins\DTO\RefundRequest;
use App\Plugins\PluginContext;
use Shopagg\Commerce\Domain\OrderStateMachine;
use Shopagg\Commerce\Domain\Support;

final class PaymentCoordinator
{
    public function __construct(private PluginContext $plugin) {}

    /** @return array<string,array{id:string,label:string,type:string}> */
    public function availablePaymentMethods(): array
    {
        $methods = [];
        foreach ($this->gateways() as $id => $gateway) {
            $label = match (strtolower($id)) {
                'stripe' => 'Stripe (Credit Card / Apple Pay)',
                'paypal' => 'PayPal (Online Payment)',
                default => ucfirst($id) . ' (Online Payment)',
            };
            $methods[$id] = [
                'id' => $id,
                'label' => $label,
                'type' => 'online',
            ];
        }
        if ((bool)$this->plugin->settings()->get('bank_transfer_enabled', true)) {
            $methods['bank_transfer'] = [
                'id' => 'bank_transfer',
                'label' => 'Bank Transfer (T/T Wire)',
                'type' => 'offline',
            ];
        }
        return $methods;
    }

    /** @return array<string,PaymentGatewayInterface> */
    public function gateways(): array
    {
        $result = [];
        foreach ($this->plugin->services()->all('payment.gateway') as $service) {
            if ($service instanceof PaymentGatewayInterface) {
                $result[$service->id()] = $service;
            }
        }
        return $result;
    }

    public function initiateOnlinePayment(array $order, string $plainAccessToken): PaymentResult
    {
        $gatewayId = (string)$order['payment_method'];
        $gateway = $this->gateways()[$gatewayId] ?? null;
        if ($gateway === null) {
            throw new \RuntimeException("支付网关 {$gatewayId} 未安装或未启用");
        }

        $orderService = new OrderService($this->plugin);
        $orderRef = $orderService->toOrderRef($order);
        $baseUrl = rtrim($this->plugin->urls()->base(), '/');
        $returnUrl = $baseUrl . url('/commerce/payment/return/' . rawurlencode($gatewayId) . '?order=' . rawurlencode((string)$order['order_number']) . '&token=' . rawurlencode($plainAccessToken));
        $notifyUrl = $baseUrl . url('/commerce/payment/webhook/' . rawurlencode($gatewayId));

        $req = new PaymentRequest(
            $orderRef,
            Support::money((int)$order['total_minor'], (string)$order['currency']),
            $returnUrl,
            $notifyUrl,
            ['order_number' => (string)$order['order_number']]
        );

        $res = $gateway->pay($req);
        $this->recordAttempt(
            (int)$order['id'],
            $gatewayId,
            'pay:' . $order['order_number'] . ':' . ($res->transactionId ?: bin2hex(random_bytes(6))),
            $res->transactionId,
            (int)$order['total_minor'],
            (string)$order['currency'],
            $res->status,
            $res->data
        );

        return $res;
    }

    public function handleWebhook(string $gatewayId, string $rawBody, array $headers): PaymentResult
    {
        $gateway = $this->gateways()[$gatewayId] ?? null;
        if ($gateway === null) {
            throw new \InvalidArgumentException('支付网关不存在');
        }

        $result = $gateway->webhook($rawBody, $headers);
        $orderNumber = (string)($result->data['order_number'] ?? '');
        $txId = $result->transactionId;

        if ($orderNumber === '' && $txId !== null) {
            $attempt = $this->plugin->database()->fetchOne(
                'SELECT order_id FROM ' . $this->plugin->database()->table('payment_attempts') . ' WHERE gateway = :gw AND transaction_id = :tx',
                [':gw' => $gatewayId, ':tx' => $txId]
            );
            if ($attempt !== null) {
                $ord = (new OrderService($this->plugin))->getOrderById((int)$attempt['order_id']);
                $orderNumber = (string)($ord['order_number'] ?? '');
            }
        }

        if ($orderNumber === '') {
            return $result;
        }

        $orderService = new OrderService($this->plugin);
        $order = $orderService->getOrderByNumber($orderNumber);
        if ($order === null) {
            return $result;
        }

        $idemKey = 'webhook:' . $gatewayId . ':' . ($txId ?: hash('sha256', $rawBody));
        if ($this->hasProcessedIdempotencyKey($idemKey)) {
            return $result;
        }

        $this->recordAttempt(
            (int)$order['id'],
            $gatewayId,
            $idemKey,
            $txId,
            (int)$order['total_minor'],
            (string)$order['currency'],
            $result->status,
            $result->data
        );

        if ($result->status === 'paid' && in_array((string)$order['status'], [OrderStateMachine::STATUS_PENDING_PAYMENT, OrderStateMachine::STATUS_AWAITING_TRANSFER], true)) {
            $orderService->markPaid((int)$order['id'], 'webhook', $gatewayId, "收到 {$gatewayId} 支付回调确认收款", $txId);
        }

        return $result;
    }

    public function reconcileOrder(array $order): ?PaymentResult
    {
        $gatewayId = (string)$order['payment_method'];
        $reconciler = null;
        foreach ($this->plugin->services()->all('payment.reconciler') as $svc) {
            if ($svc instanceof PaymentReconcilerInterface && $svc instanceof PaymentGatewayInterface && $svc->id() === $gatewayId) {
                $reconciler = $svc;
                break;
            }
        }
        if ($reconciler === null) {
            return null;
        }

        $attempt = $this->plugin->database()->fetchOne(
            'SELECT transaction_id FROM ' . $this->plugin->database()->table('payment_attempts') . ' WHERE order_id = :oid AND transaction_id IS NOT NULL ORDER BY id DESC LIMIT 1',
            [':oid' => (int)$order['id']]
        );
        if ($attempt === null || empty($attempt['transaction_id'])) {
            return null;
        }

        $res = $reconciler->reconcile((string)$attempt['transaction_id'], ['order_number' => (string)$order['order_number']]);
        if ($res->status === 'paid' && (string)$order['status'] === OrderStateMachine::STATUS_PENDING_PAYMENT) {
            (new OrderService($this->plugin))->markPaid((int)$order['id'], 'reconciler', $gatewayId, "主动对账确认 {$gatewayId} 已收款", $res->transactionId);
        }
        return $res;
    }

    public function refundIfOnline(array $order, string $reason): void
    {
        $gatewayId = (string)$order['payment_method'];
        $gateway = $this->gateways()[$gatewayId] ?? null;
        if ($gateway === null) {
            return;
        }

        $attempt = $this->plugin->database()->fetchOne(
            'SELECT transaction_id FROM ' . $this->plugin->database()->table('payment_attempts') . " WHERE order_id = :oid AND status = 'paid' AND transaction_id IS NOT NULL ORDER BY id DESC LIMIT 1",
            [':oid' => (int)$order['id']]
        );
        if ($attempt === null || empty($attempt['transaction_id'])) {
            return;
        }

        $refundRes = $gateway->refund(new RefundRequest(
            (string)$attempt['transaction_id'],
            Support::money((int)$order['total_minor'], (string)$order['currency']),
            $reason,
            ['order_number' => (string)$order['order_number']]
        ));

        $this->recordAttempt(
            (int)$order['id'],
            $gatewayId,
            'refund:' . $order['order_number'] . ':' . bin2hex(random_bytes(4)),
            $refundRes->transactionId,
            (int)$order['total_minor'],
            (string)$order['currency'],
            'refunded',
            $refundRes->data
        );
    }

    private function hasProcessedIdempotencyKey(string $key): bool
    {
        $row = $this->plugin->database()->fetchOne(
            'SELECT id FROM ' . $this->plugin->database()->table('payment_attempts') . ' WHERE idempotency_key = :k',
            [':k' => $key]
        );
        return $row !== null;
    }

    private function recordAttempt(
        int $orderId,
        string $gateway,
        string $idempotencyKey,
        ?string $transactionId,
        int $amountMinor,
        string $currency,
        string $status,
        array $payload
    ): void {
        $table = $this->plugin->database()->table('payment_attempts');
        $now = Support::nowIso();
        $stmt = $this->plugin->database()->prepare(
            "INSERT OR IGNORE INTO {$table} (
                order_id, gateway, idempotency_key, transaction_id, amount_minor, currency, status, raw_payload_json, created_at, updated_at
            ) VALUES (:oid, :gw, :idem, :tx, :amt, :cur, :st, :raw, :now, :now)"
        );
        $stmt->bindValue(':oid', $orderId, SQLITE3_INTEGER);
        $stmt->bindValue(':gw', $gateway, SQLITE3_TEXT);
        $stmt->bindValue(':idem', $idempotencyKey, SQLITE3_TEXT);
        $stmt->bindValue(':tx', $transactionId, $transactionId === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':amt', $amountMinor, SQLITE3_INTEGER);
        $stmt->bindValue(':cur', $currency, SQLITE3_TEXT);
        $stmt->bindValue(':st', $status, SQLITE3_TEXT);
        $stmt->bindValue(':raw', json_encode($payload, JSON_UNESCAPED_UNICODE), SQLITE3_TEXT);
        $stmt->bindValue(':now', $now, SQLITE3_TEXT);
        $stmt->execute();
    }
}
