<?php
declare(strict_types=1);

$saleMode = (string)($config['sale_mode'] ?? 'inherit');
$unitPrice = ((int)($config['unit_price_minor'] ?? 0)) > 0
    ? number_format(((int)$config['unit_price_minor']) / 100, 2, '.', '')
    : '';
$minOrderQty = max(1, (int)($config['min_order_qty'] ?? 1));
$maxOrderQty = max(0, (int)($config['max_order_qty'] ?? 0));
$trackInventory = (int)($config['track_inventory'] ?? 0) === 1;
$stockQty = max(0, (int)($config['stock_qty'] ?? 0));
$reservedQty = max(0, (int)($config['reserved_qty'] ?? 0));
$globalLabels = [
    'inquiry_only' => '仅 B2B 询盘',
    'hybrid' => '询盘 + 零售直购共存',
    'retail_only' => '仅零售直购',
];
?>
<div class="card mb-5 p-6">
    <input type="hidden" name="sc_config_present" value="1">
    <div class="section-title">
        <span class="icon-box primary"><i class="fas fa-shopping-bag"></i></span>
        零售电商设置
    </div>
    <div class="space-y-4 text-sm">
        <label class="block space-y-1.5">
            <span class="font-medium text-slate-700">销售模式</span>
            <select name="sc_sale_mode" class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2.5">
                <option value="inherit" <?= $saleMode === 'inherit' ? 'selected' : '' ?>>
                    跟随全局默认（<?= h($globalLabels[$globalDefaultMode] ?? $globalDefaultMode) ?>）
                </option>
                <option value="inquiry_only" <?= $saleMode === 'inquiry_only' ? 'selected' : '' ?>>仅 B2B 询盘（不显示购买按钮）</option>
                <option value="hybrid" <?= $saleMode === 'hybrid' ? 'selected' : '' ?>>询盘 + 样品/小单直购共存</option>
                <option value="retail_only" <?= $saleMode === 'retail_only' ? 'selected' : '' ?>>仅零售直购（隐藏询盘表单）</option>
            </select>
        </label>

        <label class="block space-y-1.5">
            <span class="font-medium text-slate-700">默认零售/样品单价（<?= h($currency) ?>）</span>
            <input type="number" step="0.01" min="0" name="sc_unit_price" value="<?= h($unitPrice) ?>" placeholder="如商品已配置 SKU 价则优先使用 SKU 价" class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2">
        </label>

        <div class="grid grid-cols-2 gap-3">
            <label class="block space-y-1.5">
                <span class="font-medium text-slate-700">起订量</span>
                <input type="number" min="1" name="sc_min_order_qty" value="<?= $minOrderQty ?>" class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2">
            </label>
            <label class="block space-y-1.5">
                <span class="font-medium text-slate-700">单次限购（0 不限）</span>
                <input type="number" min="0" name="sc_max_order_qty" value="<?= $maxOrderQty ?>" class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2">
            </label>
        </div>

        <label class="flex items-center gap-2 pt-1 cursor-pointer">
            <input type="checkbox" name="sc_track_inventory" value="1" <?= $trackInventory ? 'checked' : '' ?> class="h-4 w-4 rounded border-slate-300 text-indigo-600">
            <span class="font-medium text-slate-700">启用零售库存预扣（防超卖）</span>
        </label>

        <?php if (empty($skus)): ?>
            <label class="block space-y-1.5">
                <span class="font-medium text-slate-700">可售总库存（已预扣 <?= $reservedQty ?>）</span>
                <input type="number" min="0" name="sc_stock_qty" value="<?= $stockQty ?>" class="w-full rounded-xl border border-slate-200 bg-white px-3 py-2">
            </label>
        <?php else: ?>
            <div class="space-y-2 rounded-xl border border-slate-200 bg-slate-50 p-3">
                <div class="text-xs font-semibold text-slate-600">SKU 分规格库存</div>
                <?php foreach ($skus as $sku): ?>
                    <?php
                    $sid = (int)$sku['id'];
                    $inv = $skuInventoryMap[$sid] ?? ['stock_qty' => 0, 'reserved_qty' => 0];
                    ?>
                    <div class="flex items-center justify-between gap-2">
                        <span class="truncate text-xs text-slate-700" title="<?= h((string)$sku['sku_name']) ?>">
                            <?= h((string)$sku['sku_name']) ?>
                            <span class="text-slate-400">(预扣 <?= (int)$inv['reserved_qty'] ?>)</span>
                        </span>
                        <input type="number" min="0" name="sc_sku_stock[<?= $sid ?>]" value="<?= (int)$inv['stock_qty'] ?>" class="w-24 rounded-lg border border-slate-200 bg-white px-2 py-1 text-right text-xs">
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
