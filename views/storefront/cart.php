<?php
declare(strict_types=1);
$items = $summary['items'] ?? [];
?>
<section class="sc-page">
    <h1>Shopping Cart</h1>

    <?php if (!empty($error)): ?>
        <div class="sc-alert sc-alert-error"><?= h($error) ?></div>
    <?php endif; ?>

    <?php if (empty($items)): ?>
        <div class="sc-card">
            <p class="sc-empty">Your shopping cart is currently empty.</p>
            <p style="text-align:center;"><a href="<?= h(url('/products')) ?>" class="sc-btn sc-btn-primary">Browse Products</a></p>
        </div>
    <?php else: ?>
        <div class="sc-grid-2">
            <div class="sc-card">
                <table class="sc-table">
                    <thead>
                        <tr>
                            <th>Product</th>
                            <th>Price</th>
                            <th>Quantity</th>
                            <th>Total</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($items as $item): ?>
                            <tr>
                                <td>
                                    <strong><?= h($item['title']) ?></strong>
                                    <?php if ($item['sku_name'] !== ''): ?>
                                        <div style="font-size:12px;color:#64748b;"><?= h($item['sku_name']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><?= h($item['unit_price_formatted']) ?></td>
                                <td>
                                    <form method="post" action="<?= h(url('/commerce/cart/update')) ?>" style="display:flex;gap:6px;align-items:center;">
                                        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                        <input type="hidden" name="line_id" value="<?= h($item['line_id']) ?>">
                                        <input type="number" name="quantity" min="1" value="<?= (int)$item['quantity'] ?>" class="sc-qty-input" style="width:72px;">
                                        <button type="submit" class="sc-btn sc-btn-secondary" style="padding:7px 12px;">Update</button>
                                    </form>
                                </td>
                                <td><strong><?= h($item['line_total_formatted']) ?></strong></td>
                                <td>
                                    <form method="post" action="<?= h(url('/commerce/cart/remove')) ?>">
                                        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                        <input type="hidden" name="line_id" value="<?= h($item['line_id']) ?>">
                                        <button type="submit" class="sc-link-danger">Remove</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="sc-card">
                <h2 style="margin-top:0;font-size:18px;">Order Summary</h2>
                <div class="sc-summary-row"><span>Subtotal</span><span><?= h($summary['subtotal_formatted']) ?></span></div>
                <div class="sc-summary-row"><span>Estimated Shipping</span><span><?= h($summary['shipping_formatted']) ?></span></div>
                <div class="sc-summary-row sc-summary-total"><span>Total</span><span><?= h($summary['total_formatted']) ?></span></div>
                <div style="margin-top:20px;">
                    <a href="<?= h(url('/checkout')) ?>" class="sc-btn sc-btn-primary" style="width:100%;box-sizing:border-box;">Proceed to Checkout</a>
                </div>
            </div>
        </div>
    <?php endif; ?>
</section>
