<?php
declare(strict_types=1);
$count = (int)($summary['count'] ?? 0);
?>
<div class="sc-mini-cart-root" data-sc-mini-cart data-csrf="<?= h($csrfToken) ?>"
     data-api-cart="<?= h(url('/api/shopagg-commerce/cart')) ?>"
     data-api-add="<?= h(url('/api/shopagg-commerce/cart/items')) ?>"
     data-api-update="<?= h(url('/api/shopagg-commerce/cart/items/update')) ?>"
     data-api-remove="<?= h(url('/api/shopagg-commerce/cart/items/remove')) ?>"
     data-url-cart="<?= h(url('/cart')) ?>"
     data-url-checkout="<?= h(url('/checkout')) ?>">

    <button type="button" class="sc-fab" data-sc-open-drawer aria-label="Shopping Cart">
        <span class="sc-fab__icon" aria-hidden="true">&#128722;</span>
        <span class="sc-fab__label">Cart</span>
        <span class="sc-fab__badge" data-sc-cart-count><?= $count ?></span>
    </button>

    <div class="sc-drawer-backdrop" data-sc-close-drawer hidden></div>
    <aside class="sc-drawer" data-sc-drawer hidden aria-label="Shopping Cart Drawer">
        <div class="sc-drawer__head">
            <h3>Shopping Cart (<span data-sc-cart-count><?= $count ?></span>)</h3>
            <button type="button" class="sc-drawer__close" data-sc-close-drawer aria-label="Close">&times;</button>
        </div>
        <div class="sc-drawer__body" data-sc-drawer-items>
            <?php if (empty($summary['items'])): ?>
                <p class="sc-empty">Your cart is empty.</p>
            <?php else: ?>
                <?php foreach ($summary['items'] as $item): ?>
                    <div class="sc-drawer-item" data-line-id="<?= h($item['line_id']) ?>">
                        <div class="sc-drawer-item__info">
                            <div class="sc-drawer-item__title"><?= h($item['title']) ?></div>
                            <?php if ($item['sku_name'] !== ''): ?>
                                <div class="sc-drawer-item__sku"><?= h($item['sku_name']) ?></div>
                            <?php endif; ?>
                            <div class="sc-drawer-item__price"><?= h($item['unit_price_formatted']) ?> &times; <?= (int)$item['quantity'] ?></div>
                        </div>
                        <button type="button" class="sc-link-danger" data-sc-remove-line="<?= h($item['line_id']) ?>">Remove</button>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <div class="sc-drawer__foot">
            <div class="sc-drawer__subtotal">
                <span>Subtotal</span>
                <strong data-sc-drawer-subtotal><?= h($summary['subtotal_formatted'] ?? '$0.00') ?></strong>
            </div>
            <div class="sc-drawer__actions">
                <a href="<?= h(url('/cart')) ?>" class="sc-btn sc-btn-secondary">View Cart</a>
                <a href="<?= h(url('/checkout')) ?>" class="sc-btn sc-btn-primary">Checkout</a>
            </div>
        </div>
    </aside>
</div>
