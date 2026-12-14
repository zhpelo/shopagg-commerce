<?php
declare(strict_types=1);
$productId = (int)($product['id'] ?? 0);
$mode = (string)($mode ?? 'hybrid');
$outOfStock = ($defaultStock !== null && $defaultStock <= 0);
$lowStock = ($defaultStock !== null && $defaultStock > 0 && $defaultStock <= 10);
$stockStateClass = $outOfStock ? 'is-out' : ($lowStock ? 'is-low' : 'is-in');
$stockText = $outOfStock
    ? 'Out of Stock'
    : ($lowStock ? ('Only ' . (int)$defaultStock . ' left') : 'In Stock');
?>
<div class="sc-buy-box" data-sc-buy-box data-product-id="<?= $productId ?>" data-mode="<?= h($mode) ?>" data-csrf="<?= h($csrfToken) ?>">
    <div class="sc-price-row">
        <div class="sc-price" data-sc-price><?= h($defaultPriceFormatted) ?></div>
        <div class="sc-stock-pill <?= $stockStateClass ?>" data-sc-stock>
            <span class="sc-stock-dot" aria-hidden="true"></span>
            <span data-sc-stock-text><?= h($stockText) ?></span>
        </div>
    </div>

    <form method="post" action="<?= h(url('/commerce/cart/add')) ?>" class="sc-buy-form" data-sc-add-form>
        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
        <input type="hidden" name="product_id" value="<?= $productId ?>">
        <input type="hidden" name="buy_now" value="0" data-sc-buy-now-input>

        <?php if (!empty($skuOptions)): ?>
            <div class="sc-field">
                <div class="sc-label-row">
                    <span class="sc-label">Specification / SKU</span>
                    <span class="sc-selected-sku" data-sc-selected-sku><?= h($skuOptions[0]['name']) ?></span>
                </div>
                <div class="sc-sku-grid <?= count($skuOptions) > 8 ? 'is-scrollable' : '' ?>" role="radiogroup" aria-label="Product specifications">
                    <?php foreach ($skuOptions as $idx => $opt): ?>
                        <?php $skuOut = ($opt['stock'] !== null && (int)$opt['stock'] <= 0); ?>
                        <label class="sc-sku-chip <?= $idx === 0 ? 'is-selected' : '' ?> <?= $skuOut ? 'is-disabled' : '' ?>">
                            <input type="radio" name="sku_id" value="<?= (int)$opt['id'] ?>"
                                <?= $idx === 0 ? 'checked' : '' ?>
                                <?= $skuOut ? 'disabled aria-disabled="true"' : '' ?>
                                data-sku-name="<?= h($opt['name']) ?>"
                                data-price="<?= h($opt['price_formatted']) ?>"
                                data-stock="<?= $opt['stock'] === null ? '' : (int)$opt['stock'] ?>"
                                data-min-qty="<?= (int)$opt['min_qty'] ?>">
                            <span class="sc-sku-chip__name"><?= h($opt['name']) ?></span>
                            <span class="sc-sku-chip__price"><?= h($opt['price_formatted']) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php else: ?>
            <input type="hidden" name="sku_id" value="0">
        <?php endif; ?>

        <div class="sc-field">
            <div class="sc-label-row">
                <label class="sc-label" for="sc-qty-<?= $productId ?>">Quantity</label>
                <span class="sc-qty-hint" data-sc-qty-hint>
                    <?php if ($minOrderQty > 1): ?>Min. <?= (int)$minOrderQty ?> pcs<?php endif; ?>
                    <?php if ($maxOrderQty > 0): ?><?= $minOrderQty > 1 ? ' · ' : '' ?>Max <?= (int)$maxOrderQty ?> pcs<?php endif; ?>
                </span>
            </div>
            <div class="sc-stepper" data-sc-stepper>
                <button type="button" class="sc-stepper__btn" data-sc-step="-1" aria-label="Decrease quantity">&minus;</button>
                <input id="sc-qty-<?= $productId ?>" type="number" inputmode="numeric" name="quantity"
                    min="<?= (int)$minOrderQty ?>"
                    <?= $maxOrderQty > 0 ? 'max="' . (int)$maxOrderQty . '"' : '' ?>
                    value="<?= (int)$minOrderQty ?>"
                    class="sc-stepper__input" data-sc-qty-input>
                <button type="button" class="sc-stepper__btn" data-sc-step="1" aria-label="Increase quantity">+</button>
            </div>
        </div>

        <div class="sc-feedback" data-sc-feedback role="alert" aria-live="polite" hidden></div>

        <div class="sc-action-grid" data-sc-primary-cta>
            <button type="button" class="sc-btn sc-btn-primary" data-sc-add-btn <?= $outOfStock ? 'disabled' : '' ?>>
                <span data-sc-btn-label>Add to Cart</span>
            </button>
            <button type="submit" class="sc-btn sc-btn-dark" data-sc-buy-now-btn <?= $outOfStock ? 'disabled' : '' ?>>
                <span data-sc-btn-label>Buy Now</span>
            </button>
        </div>
    </form>
</div>
