<?php
declare(strict_types=1);
?>
<section class="sc-page">
    <h1>Order #<?= h((string)$order['order_number']) ?></h1>

    <div class="sc-card">
        <div class="sc-summary-row">
            <span>Status</span>
            <strong class="sc-badge"><?= h($statusLabel) ?></strong>
        </div>
        <div class="sc-summary-row">
            <span>Placed At</span>
            <span><?= h((string)$order['created_at']) ?></span>
        </div>
        <div class="sc-summary-row">
            <span>Payment Method</span>
            <span><?= h((string)$order['payment_method']) ?></span>
        </div>
        <?php if (($order['status'] ?? '') === 'awaiting_transfer' && !empty($bankInstructions)): ?>
            <div class="sc-alert sc-alert-success" style="margin-top:14px;">
                <strong>Bank Transfer Instructions:</strong><br>
                <?= nl2br(h($bankInstructions)) ?>
            </div>
        <?php endif; ?>
    </div>

    <?php if (!empty($shipments)): ?>
        <div class="sc-card">
            <h2 style="margin-top:0;font-size:18px;">Shipment Tracking</h2>
            <?php foreach ($shipments as $s): ?>
                <div style="padding:8px 0;border-bottom:1px solid #f1f5f9;">
                    <strong><?= h((string)$s['carrier']) ?></strong> — <code><?= h((string)$s['tracking_number']) ?></code>
                    <?php if (!empty($s['tracking_url'])): ?>
                        · <a href="<?= h((string)$s['tracking_url']) ?>" target="_blank" rel="noopener">Track Package</a>
                    <?php endif; ?>
                    <div style="font-size:12px;color:#64748b;">Shipped: <?= h((string)$s['shipped_at']) ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <div class="sc-grid-2">
        <div class="sc-card">
            <h2 style="margin-top:0;font-size:18px;">Items</h2>
            <table class="sc-table">
                <thead>
                    <tr><th>Item</th><th>Qty</th><th>Total</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($items as $it): ?>
                        <tr>
                            <td>
                                <strong><?= h((string)$it['title_snapshot']) ?></strong>
                                <?php if (!empty($it['sku_name_snapshot'])): ?>
                                    <div style="font-size:12px;color:#64748b;"><?= h((string)$it['sku_name_snapshot']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><?= (int)$it['quantity'] ?></td>
                            <td><?= h($formatMoney((int)$it['line_total_minor'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="sc-card">
            <h2 style="margin-top:0;font-size:18px;">Totals & Shipping</h2>
            <div class="sc-summary-row"><span>Subtotal</span><span><?= h($formatMoney((int)$order['subtotal_minor'])) ?></span></div>
            <div class="sc-summary-row"><span>Shipping</span><span><?= h($formatMoney((int)$order['shipping_minor'])) ?></span></div>
            <div class="sc-summary-row sc-summary-total"><span>Total</span><span><?= h($formatMoney((int)$order['total_minor'])) ?></span></div>
            <div style="margin-top:16px;font-size:13px;color:#475569;line-height:1.6;">
                <strong><?= h((string)$order['customer_name']) ?></strong><br>
                <?= h((string)$order['customer_email']) ?><br>
                <?= h((string)($address['address'] ?? '')) ?>, <?= h((string)($address['city'] ?? '')) ?> <?= h((string)($address['postal_code'] ?? '')) ?><br>
                <?= h((string)($address['country'] ?? '')) ?>
            </div>
        </div>
    </div>
</section>
