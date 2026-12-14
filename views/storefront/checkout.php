<?php
declare(strict_types=1);
$items = $summary['items'] ?? [];
?>
<section class="sc-page">
    <h1>Checkout</h1>

    <?php if (!empty($error)): ?>
        <div class="sc-alert sc-alert-error"><?= h($error) ?></div>
    <?php endif; ?>

    <?php if (empty($items)): ?>
        <div class="sc-card">
            <p class="sc-empty">Your cart is empty. Add products before checking out.</p>
            <p style="text-align:center;"><a href="<?= h(url('/products')) ?>" class="sc-btn sc-btn-primary">Browse Products</a></p>
        </div>
    <?php else: ?>
        <form method="post" action="<?= h(url('/checkout')) ?>" class="sc-grid-2">
            <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">

            <div class="sc-card">
                <h2 style="margin-top:0;font-size:18px;">Shipping & Contact</h2>
                <div class="sc-field">
                    <label class="sc-label">Full Name *</label>
                    <input type="text" name="customer_name" required class="sc-input">
                </div>
                <div class="sc-field">
                    <label class="sc-label">Email Address * (Order confirmation & tracking will be sent here)</label>
                    <input type="email" name="customer_email" required class="sc-input">
                </div>
                <div class="sc-field">
                    <label class="sc-label">Phone / WhatsApp</label>
                    <input type="text" name="customer_phone" class="sc-input">
                </div>
                <div class="sc-field">
                    <label class="sc-label">Country / Region *</label>
                    <input type="text" name="country" required placeholder="e.g. United States, Germany" class="sc-input">
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;">
                    <div class="sc-field">
                        <label class="sc-label">City</label>
                        <input type="text" name="city" class="sc-input">
                    </div>
                    <div class="sc-field">
                        <label class="sc-label">Postal Code</label>
                        <input type="text" name="postal_code" class="sc-input">
                    </div>
                </div>
                <div class="sc-field">
                    <label class="sc-label">Street Address *</label>
                    <input type="text" name="address" required class="sc-input">
                </div>
                <div class="sc-field">
                    <label class="sc-label">Order Note</label>
                    <textarea name="customer_note" rows="3" class="sc-input"></textarea>
                </div>

                <h2 style="font-size:18px;margin-top:24px;">Payment Method</h2>
                <?php if (empty($paymentMethods)): ?>
                    <div class="sc-alert sc-alert-error">No payment method is currently enabled.</div>
                <?php else: ?>
                    <?php $first = true; foreach ($paymentMethods as $pm): ?>
                        <label style="display:flex;align-items:center;gap:10px;padding:12px;border:1px solid #cbd5e1;border-radius:10px;margin-bottom:10px;cursor:pointer;">
                            <input type="radio" name="payment_method" value="<?= h($pm['id']) ?>" <?= $first ? 'checked' : '' ?>>
                            <strong><?= h($pm['label']) ?></strong>
                        </label>
                        <?php $first = false; endforeach; ?>
                <?php endif; ?>
            </div>

            <div class="sc-card">
                <h2 style="margin-top:0;font-size:18px;">Order Summary</h2>
                <?php foreach ($items as $item): ?>
                    <div class="sc-summary-row">
                        <span><?= h($item['title']) ?><?= $item['sku_name'] !== '' ? ' (' . h($item['sku_name']) . ')' : '' ?> &times; <?= (int)$item['quantity'] ?></span>
                        <strong><?= h($item['line_total_formatted']) ?></strong>
                    </div>
                <?php endforeach; ?>
                <div class="sc-summary-row" style="border-top:1px solid #f1f5f9;margin-top:10px;padding-top:10px;">
                    <span>Subtotal</span><span><?= h($summary['subtotal_formatted']) ?></span>
                </div>
                <div class="sc-summary-row"><span>Shipping</span><span><?= h($summary['shipping_formatted']) ?></span></div>
                <div class="sc-summary-row sc-summary-total"><span>Total</span><span><?= h($summary['total_formatted']) ?></span></div>
                <div style="margin-top:20px;">
                    <button type="submit" class="sc-btn sc-btn-primary" style="width:100%;" <?= empty($paymentMethods) ? 'disabled' : '' ?>>Place Order</button>
                </div>
            </div>
        </form>
    <?php endif; ?>
</section>
