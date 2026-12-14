<?php
declare(strict_types=1);

use App\Plugins\Contracts\NotificationChannelInterface;
use App\Plugins\DTO\NotificationMessage;
use Shopagg\Commerce\Domain\InventoryService;
use Shopagg\Commerce\Domain\OrderAccessToken;
use Shopagg\Commerce\Domain\OrderStateMachine;
use Shopagg\Commerce\Domain\PricingCalculator;
use Shopagg\Commerce\Domain\Support;
use Shopagg\Commerce\Services\CartService;
use Shopagg\Commerce\Services\CheckoutService;
use Shopagg\Commerce\Services\OrderMailerService;
use Shopagg\Commerce\Services\OrderService;

/** @var \App\Plugins\PluginContext $plugin */

$assert = static function (bool $cond, string $msg): void {
    if (!$cond) {
        throw new \RuntimeException('ASSERT FAILED: ' . $msg);
    }
};

// 1. Verify all 10 plugin tables exist
$expectedTables = [
    'product_configs', 'sku_inventory', 'carts', 'cart_items',
    'orders', 'order_items', 'payment_attempts', 'order_shipments',
    'order_events', 'mail_outbox',
];
foreach ($expectedTables as $t) {
    $assert($plugin->schema()->exists($t), "Missing table: {$t}");
}

// 2. Verify state machine & access token
$assert(OrderStateMachine::canTransition('pending_payment', 'paid'), 'pending_payment -> paid');
$assert(OrderStateMachine::canTransition('awaiting_transfer', 'paid'), 'awaiting_transfer -> paid');
$assert(!OrderStateMachine::canTransition('cancelled', 'paid'), 'cancelled cannot transition to paid');
$tok = OrderAccessToken::generate();
$assert(OrderAccessToken::verify($tok['plain'], $tok['hash']), 'Access token verify');
$assert(!OrderAccessToken::verify('wrong', $tok['hash']), 'Invalid token must fail');

// 3. Create a test product and configure hybrid mode + inventory
$productId = $plugin->products()->create([
    'title' => 'Sample CNC Valve',
    'slug' => 'sample-cnc-valve-' . bin2hex(random_bytes(3)),
    'summary' => 'Precision valve',
    'content' => '<p>CNC valve</p>',
    'category_id' => 0,
    'status' => 'active',
    'price_mode' => 'tier',
    'images_json' => '[]',
]);

$cfgTable = $plugin->database()->table('product_configs');
$stmt = $plugin->database()->prepare(
    "INSERT INTO {$cfgTable} (product_id, sale_mode, unit_price_minor, min_order_qty, max_order_qty, track_inventory, stock_qty, reserved_qty, updated_at)
     VALUES (:pid, 'hybrid', 4950, 1, 10, 1, 5, 0, :now)"
);
$stmt->bindValue(':pid', $productId, SQLITE3_INTEGER);
$stmt->bindValue(':now', Support::nowIso(), SQLITE3_TEXT);
$stmt->execute();

$pricing = new PricingCalculator($plugin);
$assert($pricing->resolveEffectiveSaleMode($productId) === 'hybrid', 'Sale mode should be hybrid');
$assert($pricing->resolveUnitPriceMinor($productId, 0) === 4950, 'Unit price should be 4950 minor');

// 4. Cart + Checkout + Atomic Inventory Reservation + Oversell Protection
$plugin->settings()->set('merchant_notify_emails', 'boss@example.com');
$plugin->settings()->set('bank_transfer_enabled', true);

$cart = new CartService($plugin);
$cart->add($productId, 3);
$assert($cart->itemCount() === 3, 'Cart should have 3 items');
$assert($cart->total()->minorAmount === 14850, 'Cart total should be 14850');

// Oversell guard on cart
$oversellCaught = false;
try {
    $cart->add($productId, 4); // 3 + 4 = 7 > stock 5
} catch (\InvalidArgumentException) {
    $oversellCaught = true;
}
$assert($oversellCaught, 'Cart must block adding beyond available stock');

$checkout = new CheckoutService($plugin);
$res = $checkout->placeOrder([
    'customer_name' => 'Alex Buyer',
    'customer_email' => 'alex@buyer.example',
    'customer_phone' => '+1-555-0100',
    'country' => 'United States',
    'city' => 'Austin',
    'postal_code' => '78701',
    'address' => '100 Congress Ave',
    'payment_method' => 'bank_transfer',
]);

$order = $res['order'];
$orderId = (int)$order['id'];
$assert($order['status'] === OrderStateMachine::STATUS_AWAITING_TRANSFER, 'Offline order should await bank transfer');
$assert((int)$order['total_minor'] === 14850, 'Order total mismatch');
$assert($cart->itemCount() === 0, 'Cart must be cleared after checkout');

$inv = new InventoryService($plugin->database());
$assert($inv->availableStock($productId, 0) === 2, 'Available stock must drop from 5 to 2 after reservation');

// 5. Confirm payment -> commits stock + queues payment receipt & merchant alert
$orderService = new OrderService($plugin);
$paidOrder = $orderService->markPaid($orderId, 'admin', 'tester', 'Bank wire received');
$assert($paidOrder['status'] === OrderStateMachine::STATUS_PAID, 'Order should be paid');
$assert($inv->availableStock($productId, 0) === 2, 'Available stock stays 2 after commit');

// 6. Ship order -> records shipment + queues shipment notice
$shippedOrder = $orderService->shipOrder($orderId, 'DHL', 'DHL99887766', 'https://dhl.example/track/DHL99887766', 'Express', 'tester');
$assert($shippedOrder['status'] === OrderStateMachine::STATUS_SHIPPED, 'Order should be shipped');
$assert(count($orderService->getOrderShipments($orderId)) === 1, 'Shipment record must exist');

// 7. Verify Mail Outbox records queued for created + paid + shipped + merchant alerts
$mailer = new OrderMailerService($plugin);
$logs = $mailer->listLogs($orderId, 20);
$assert(count($logs) >= 5, 'Expected >= 5 queued order emails, got ' . count($logs));

// Without SMTP configured, delivery attempt must gracefully record error and schedule retry
$delivered = $mailer->deliverOutboxRecord((int)$logs[0]['id']);
$assert($delivered === false, 'Delivery without SMTP must fail gracefully');
$afterFail = $mailer->listLogs($orderId, 20);
$assert((int)$afterFail[0]['attempts'] === 1 && $afterFail[0]['status'] === 'pending' && !empty($afterFail[0]['last_error']), 'Failed mail must increment attempts and schedule retry');

// 8. Verify ExpireOrdersJob closes overdue order and releases reserved inventory
$cart->add($productId, 2); // uses remaining 2 stock
$res2 = $checkout->placeOrder([
    'customer_name' => 'Timeout Buyer',
    'customer_email' => 'timeout@buyer.example',
    'country' => 'Germany',
    'address' => 'Alexanderplatz 1',
    'payment_method' => 'bank_transfer',
]);
$assert($inv->availableStock($productId, 0) === 0, 'Remaining 2 stock must now be reserved');
$overdueId = (int)$res2['order']['id'];
$ordersTable = $plugin->database()->table('orders');
$plugin->database()->exec("UPDATE {$ordersTable} SET expires_at = '2020-01-01T00:00:00+00:00' WHERE id = {$overdueId}");

$jobRes = (new \Shopagg\Commerce\Jobs\ExpireOrdersJob())->handle(
    new \App\Plugins\Jobs\JobContext(1, [], $plugin),
    null
);
$expiredOrder = $orderService->getOrderById($overdueId);
$assert($expiredOrder['status'] === OrderStateMachine::STATUS_EXPIRED, 'Overdue order must be expired');
$assert($inv->availableStock($productId, 0) === 2, 'Reserved stock must be released on expiry');

echo "PASS shopagg-commerce integration suite (all 8 scenarios)\n";
