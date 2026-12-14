<?php
declare(strict_types=1);
?>
<section class="sc-page" style="max-width:540px;">
    <h1>Track Your Order</h1>

    <?php if (!empty($error)): ?>
        <div class="sc-alert sc-alert-error"><?= h($error) ?></div>
    <?php endif; ?>

    <form method="post" action="<?= h(url('/order-lookup')) ?>" class="sc-card">
        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
        <div class="sc-field">
            <label class="sc-label">Order Number</label>
            <input type="text" name="order_number" required value="<?= h((string)($prefillNumber ?? '')) ?>" placeholder="e.g. SO20261214XXXXXX" class="sc-input">
        </div>
        <div class="sc-field">
            <label class="sc-label">Email Address</label>
            <input type="email" name="email" required placeholder="you@company.com" class="sc-input">
        </div>
        <button type="submit" class="sc-btn sc-btn-primary" style="width:100%;">Look Up Order</button>
    </form>
</section>
