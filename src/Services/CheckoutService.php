<?php
declare(strict_types=1);

namespace Shopagg\Commerce\Services;

use App\Plugins\PluginContext;
use Shopagg\Commerce\Domain\InventoryService;
use Shopagg\Commerce\Domain\OrderAccessToken;
use Shopagg\Commerce\Domain\OrderStateMachine;
use Shopagg\Commerce\Domain\PricingCalculator;
use Shopagg\Commerce\Domain\Support;

final class CheckoutService
{
    public function __construct(private PluginContext $plugin) {}

    /**
     * @return array{order:array,access_token:string,redirect_url:?string}
     */
    public function placeOrder(array $input): array
    {
        $cart = new CartService($this->plugin);
        $items = $cart->items();
        if (empty($items)) {
            throw new \InvalidArgumentException('购物车为空，请先添加商品');
        }

        $name = trim((string)($input['customer_name'] ?? ''));
        $email = trim((string)($input['customer_email'] ?? ''));
        $phone = trim((string)($input['customer_phone'] ?? ''));
        $country = trim((string)($input['country'] ?? ''));
        $addressLine = trim((string)($input['address'] ?? ''));
        $city = trim((string)($input['city'] ?? ''));
        $postalCode = trim((string)($input['postal_code'] ?? ''));
        $note = trim((string)($input['customer_note'] ?? ''));
        $paymentMethod = trim((string)($input['payment_method'] ?? 'bank_transfer'));

        if ($name === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('请填写有效的联系人姓名与邮箱');
        }
        if ($country === '' || $addressLine === '') {
            throw new \InvalidArgumentException('请填写完整的收货国家与详细地址');
        }

        $coordinator = new PaymentCoordinator($this->plugin);
        $availableMethods = $coordinator->availablePaymentMethods();
        if (!isset($availableMethods[$paymentMethod])) {
            throw new \InvalidArgumentException('所选支付方式不可用');
        }

        $address = [
            'country' => $country,
            'city' => $city,
            'postal_code' => $postalCode,
            'address' => $addressLine,
        ];

        $pricing = new PricingCalculator($this->plugin);
        $totals = $pricing->calculateOrderTotals($items, $address, $input);

        $isOffline = ($paymentMethod === 'bank_transfer');
        $initialStatus = $isOffline
            ? OrderStateMachine::STATUS_AWAITING_TRANSFER
            : OrderStateMachine::STATUS_PENDING_PAYMENT;

        $expiryMinutes = max(5, (int)$this->plugin->settings()->get('online_payment_expiry_minutes', 30));
        $expiryHours = max(1, (int)$this->plugin->settings()->get('bank_transfer_expiry_hours', 72));
        $expiresAt = $isOffline
            ? gmdate('c', time() + $expiryHours * 3600)
            : gmdate('c', time() + $expiryMinutes * 60);

        $tokenPair = OrderAccessToken::generate();
        $prefix = (string)$this->plugin->settings()->get('order_prefix', 'SO');
        $orderNumber = Support::generateOrderNumber($prefix);
        $now = Support::nowIso();

        $orderService = new OrderService($this->plugin);

        $order = $this->plugin->database()->transaction(function () use (
            $items,
            $orderNumber,
            $tokenPair,
            $initialStatus,
            $paymentMethod,
            $totals,
            $name,
            $email,
            $phone,
            $address,
            $note,
            $expiresAt,
            $now,
            $orderService
        ): array {
            $inventory = new InventoryService($this->plugin->database());
            $reservedAny = $inventory->reserveItems($items);

            $ordersTable = $this->plugin->database()->table('orders');
            $stmt = $this->plugin->database()->prepare(
                "INSERT INTO {$ordersTable} (
                    order_number, access_token_hash, member_id, status, payment_method, currency,
                    subtotal_minor, shipping_minor, discount_minor, total_minor,
                    customer_name, customer_email, customer_phone, shipping_address_json, customer_note,
                    inventory_state, expires_at, created_at, updated_at
                ) VALUES (
                    :num, :hash, NULL, :st, :pm, :cur,
                    :sub, :ship, :disc, :tot,
                    :cname, :cemail, :cphone, :addr, :note,
                    :inv, :exp, :now, :now
                )"
            );
            $stmt->bindValue(':num', $orderNumber, SQLITE3_TEXT);
            $stmt->bindValue(':hash', $tokenPair['hash'], SQLITE3_TEXT);
            $stmt->bindValue(':st', $initialStatus, SQLITE3_TEXT);
            $stmt->bindValue(':pm', $paymentMethod, SQLITE3_TEXT);
            $stmt->bindValue(':cur', $totals['currency'], SQLITE3_TEXT);
            $stmt->bindValue(':sub', $totals['subtotal_minor'], SQLITE3_INTEGER);
            $stmt->bindValue(':ship', $totals['shipping_minor'], SQLITE3_INTEGER);
            $stmt->bindValue(':disc', $totals['discount_minor'], SQLITE3_INTEGER);
            $stmt->bindValue(':tot', $totals['total_minor'], SQLITE3_INTEGER);
            $stmt->bindValue(':cname', $name, SQLITE3_TEXT);
            $stmt->bindValue(':cemail', $email, SQLITE3_TEXT);
            $stmt->bindValue(':cphone', $phone, SQLITE3_TEXT);
            $stmt->bindValue(':addr', json_encode($address, JSON_UNESCAPED_UNICODE), SQLITE3_TEXT);
            $stmt->bindValue(':note', $note, SQLITE3_TEXT);
            $stmt->bindValue(':inv', $reservedAny ? 'reserved' : 'none', SQLITE3_TEXT);
            $stmt->bindValue(':exp', $expiresAt, SQLITE3_TEXT);
            $stmt->bindValue(':now', $now, SQLITE3_TEXT);
            $stmt->execute();

            $orderId = $this->plugin->database()->lastInsertId();
            $itemsTable = $this->plugin->database()->table('order_items');
            foreach ($items as $item) {
                $is = $this->plugin->database()->prepare(
                    "INSERT INTO {$itemsTable} (
                        order_id, product_id, sku_id, title_snapshot, sku_name_snapshot,
                        image_snapshot, unit_price_minor, quantity, line_total_minor
                    ) VALUES (:oid, :pid, :sid, :title, :sku, :img, :up, :qty, :lt)"
                );
                $is->bindValue(':oid', $orderId, SQLITE3_INTEGER);
                $is->bindValue(':pid', (int)$item['product_id'], SQLITE3_INTEGER);
                $is->bindValue(':sid', (int)$item['sku_id'], SQLITE3_INTEGER);
                $is->bindValue(':title', (string)$item['title'], SQLITE3_TEXT);
                $is->bindValue(':sku', (string)$item['sku_name'], SQLITE3_TEXT);
                $is->bindValue(':img', (string)$item['image'], SQLITE3_TEXT);
                $is->bindValue(':up', (int)$item['unit_price_minor'], SQLITE3_INTEGER);
                $is->bindValue(':qty', (int)$item['quantity'], SQLITE3_INTEGER);
                $is->bindValue(':lt', (int)$item['line_total_minor'], SQLITE3_INTEGER);
                $is->execute();
            }

            $orderService->recordEvent($orderId, 'order.created', 'customer', $email, '订单创建成功', [
                'payment_method' => $paymentMethod,
                'inventory_reserved' => $reservedAny,
            ]);

            return $orderService->getOrderById($orderId);
        });

        $cart->clear();

        // 记录免登录查单会话权限
        $granted = (array)$this->plugin->session()->get('order_tokens', []);
        $granted[$order['order_number']] = $tokenPair['plain'];
        $this->plugin->session()->set('order_tokens', $granted);

        // 异步入队下单确认邮件与商家提醒邮件
        $orderItems = $orderService->getOrderItems((int)$order['id']);
        $mailer = new OrderMailerService($this->plugin);
        $mailer->enqueueOrderCreated($order, $orderItems, $tokenPair['plain']);
        $mailer->enqueueMerchantAlert($order, $orderItems, 'created');

        $this->plugin->events()->dispatch('order.created', [
            'order_id' => (int)$order['id'],
            'order_number' => (string)$order['order_number'],
        ]);

        $redirectUrl = null;
        if (!$isOffline) {
            $paymentResult = $coordinator->initiateOnlinePayment($order, $tokenPair['plain']);
            $redirectUrl = $paymentResult->redirectUrl;
        }

        return [
            'order' => $order,
            'access_token' => $tokenPair['plain'],
            'redirect_url' => $redirectUrl,
        ];
    }
}
