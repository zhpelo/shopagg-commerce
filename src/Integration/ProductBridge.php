<?php
declare(strict_types=1);

namespace Shopagg\Commerce\Integration;

use App\Plugins\PluginContext;
use Shopagg\Commerce\Domain\InventoryService;
use Shopagg\Commerce\Domain\PricingCalculator;
use Shopagg\Commerce\Domain\Support;
use Shopagg\Commerce\Services\CartService;

/**
 * 负责与核心商品表单、产品复制事件、前台主题 HTML 的零侵入融合。
 */
final class ProductBridge
{
    public function renderProductSidebar(array $context, PluginContext $plugin): string
    {
        $product = is_array($context['product'] ?? null) ? $context['product'] : [];
        $productId = (int)($product['id'] ?? 0);
        $config = [
            'sale_mode' => 'inherit',
            'unit_price_minor' => 0,
            'min_order_qty' => 1,
            'max_order_qty' => 0,
            'track_inventory' => 0,
            'stock_qty' => 0,
            'reserved_qty' => 0,
        ];
        $skuInventoryMap = [];

        if ($productId > 0) {
            $row = $plugin->database()->fetchOne(
                'SELECT * FROM ' . $plugin->database()->table('product_configs') . ' WHERE product_id = :pid',
                [':pid' => $productId]
            );
            if ($row !== null) {
                $config = array_merge($config, $row);
            }
            $skuRows = $plugin->database()->fetchAll(
                'SELECT * FROM ' . $plugin->database()->table('sku_inventory') . ' WHERE product_id = :pid',
                [':pid' => $productId]
            );
            foreach ($skuRows as $sr) {
                $skuInventoryMap[(int)$sr['sku_id']] = $sr;
            }
        }

        $skus = $productId > 0 ? $plugin->products()->getSkus($productId) : [];

        return $plugin->views()->render('admin/product_sidebar.php', [
            'config' => $config,
            'skus' => $skus,
            'skuInventoryMap' => $skuInventoryMap,
            'globalDefaultMode' => (string)$plugin->settings()->get('default_sale_mode', 'inquiry_only'),
            'currency' => Support::siteCurrency(),
        ]);
    }

    public function onProductSaved(array $event, PluginContext $plugin): void
    {
        $productId = (int)($event['id'] ?? 0);
        if ($productId <= 0 || !isset($_POST['sc_config_present'])) {
            return;
        }

        $saleMode = (string)($_POST['sc_sale_mode'] ?? 'inherit');
        if (!in_array($saleMode, ['inherit', 'inquiry_only', 'hybrid', 'retail_only'], true)) {
            $saleMode = 'inherit';
        }
        $unitPriceMinor = Support::parseMinorAmount($_POST['sc_unit_price'] ?? 0);
        $minOrderQty = max(1, (int)($_POST['sc_min_order_qty'] ?? 1));
        $maxOrderQty = max(0, (int)($_POST['sc_max_order_qty'] ?? 0));
        $trackInventory = !empty($_POST['sc_track_inventory']) ? 1 : 0;
        $stockQty = max(0, (int)($_POST['sc_stock_qty'] ?? 0));
        $now = Support::nowIso();

        $cfgTable = $plugin->database()->table('product_configs');
        $existing = $plugin->database()->fetchOne("SELECT id FROM {$cfgTable} WHERE product_id = :pid", [':pid' => $productId]);
        if ($existing) {
            $stmt = $plugin->database()->prepare(
                "UPDATE {$cfgTable}
                 SET sale_mode = :mode, unit_price_minor = :price, min_order_qty = :minq,
                     max_order_qty = :maxq, track_inventory = :track, stock_qty = :stock, updated_at = :now
                 WHERE product_id = :pid"
            );
        } else {
            $stmt = $plugin->database()->prepare(
                "INSERT INTO {$cfgTable} (product_id, sale_mode, unit_price_minor, min_order_qty, max_order_qty, track_inventory, stock_qty, reserved_qty, updated_at)
                 VALUES (:pid, :mode, :price, :minq, :maxq, :track, :stock, 0, :now)"
            );
        }
        $stmt->bindValue(':pid', $productId, SQLITE3_INTEGER);
        $stmt->bindValue(':mode', $saleMode, SQLITE3_TEXT);
        $stmt->bindValue(':price', $unitPriceMinor, SQLITE3_INTEGER);
        $stmt->bindValue(':minq', $minOrderQty, SQLITE3_INTEGER);
        $stmt->bindValue(':maxq', $maxOrderQty, SQLITE3_INTEGER);
        $stmt->bindValue(':track', $trackInventory, SQLITE3_INTEGER);
        $stmt->bindValue(':stock', $stockQty, SQLITE3_INTEGER);
        $stmt->bindValue(':now', $now, SQLITE3_TEXT);
        $stmt->execute();

        $skuStocks = $_POST['sc_sku_stock'] ?? [];
        if (is_array($skuStocks)) {
            $skuTable = $plugin->database()->table('sku_inventory');
            foreach ($skuStocks as $rawSkuId => $rawStock) {
                $skuId = (int)$rawSkuId;
                if ($skuId <= 0) {
                    continue;
                }
                $qty = max(0, (int)$rawStock);
                $row = $plugin->database()->fetchOne("SELECT id FROM {$skuTable} WHERE sku_id = :sid", [':sid' => $skuId]);
                if ($row) {
                    $s = $plugin->database()->prepare(
                        "UPDATE {$skuTable} SET stock_qty = :qty, updated_at = :now WHERE sku_id = :sid"
                    );
                } else {
                    $s = $plugin->database()->prepare(
                        "INSERT INTO {$skuTable} (sku_id, product_id, stock_qty, reserved_qty, allow_backorder, updated_at)
                         VALUES (:sid, :pid, :qty, 0, 0, :now)"
                    );
                    $s->bindValue(':pid', $productId, SQLITE3_INTEGER);
                }
                $s->bindValue(':sid', $skuId, SQLITE3_INTEGER);
                $s->bindValue(':qty', $qty, SQLITE3_INTEGER);
                $s->bindValue(':now', $now, SQLITE3_TEXT);
                $s->execute();
            }
        }
    }

    /**
     * 监听 v1.3.8 新增的产品复制事件，自动继承原商品的零售销售模式与零售价。
     */
    public function onProductCreated(array $event, PluginContext $plugin): void
    {
        if (empty($event['duplicated'])) {
            return;
        }
        $sourceId = (int)($event['source_id'] ?? 0);
        $newId = (int)($event['id'] ?? 0);
        if ($sourceId <= 0 || $newId <= 0) {
            return;
        }

        $cfgTable = $plugin->database()->table('product_configs');
        $src = $plugin->database()->fetchOne("SELECT * FROM {$cfgTable} WHERE product_id = :pid", [':pid' => $sourceId]);
        if ($src === null) {
            return;
        }

        $stmt = $plugin->database()->prepare(
            "INSERT OR IGNORE INTO {$cfgTable} (product_id, sale_mode, unit_price_minor, min_order_qty, max_order_qty, track_inventory, stock_qty, reserved_qty, updated_at)
             VALUES (:pid, :mode, :price, :minq, :maxq, :track, :stock, 0, :now)"
        );
        $stmt->bindValue(':pid', $newId, SQLITE3_INTEGER);
        $stmt->bindValue(':mode', (string)$src['sale_mode'], SQLITE3_TEXT);
        $stmt->bindValue(':price', (int)$src['unit_price_minor'], SQLITE3_INTEGER);
        $stmt->bindValue(':minq', (int)$src['min_order_qty'], SQLITE3_INTEGER);
        $stmt->bindValue(':maxq', (int)$src['max_order_qty'], SQLITE3_INTEGER);
        $stmt->bindValue(':track', (int)$src['track_inventory'], SQLITE3_INTEGER);
        $stmt->bindValue(':stock', (int)$src['stock_qty'], SQLITE3_INTEGER);
        $stmt->bindValue(':now', Support::nowIso(), SQLITE3_TEXT);
        $stmt->execute();
    }

    /**
     * 向主题暴露当前商品的电商元数据（模式、价格、库存与已启用支付徽章），
     * 让主题在 DOM 层面原生适配 inquiry_only / hybrid / retail_only，彻底告别 CSS 隐藏补丁。
     */
    public function provideCommerceMeta(array $meta, array $context, PluginContext $plugin): array
    {
        $product = is_array($context['product'] ?? null) ? $context['product'] : null;
        if ($product === null || empty($product['id'])) {
            return $meta;
        }

        $productId = (int)$product['id'];
        $pricing = new PricingCalculator($plugin);
        $mode = $pricing->resolveEffectiveSaleMode($productId);
        $currency = Support::siteCurrency();

        $skus = $plugin->products()->getSkus($productId);
        $inventory = new InventoryService($plugin->database());
        $defaultSkuId = !empty($skus) ? (int)$skus[0]['id'] : 0;
        $priceMinor = $pricing->resolveUnitPriceMinor($productId, $defaultSkuId);
        $stock = $inventory->availableStock($productId, $defaultSkuId);
        $hasBuyBox = $mode !== 'inquiry_only' && $priceMinor > 0;

        $paymentMethods = (new \Shopagg\Commerce\Services\PaymentCoordinator($plugin))->availablePaymentMethods();

        return array_merge($meta, [
            'enabled' => true,
            'mode' => $hasBuyBox ? $mode : 'inquiry_only',
            'has_buy_box' => $hasBuyBox,
            'price_minor' => $priceMinor,
            'price_formatted' => $priceMinor > 0 ? Support::formatMoney($priceMinor, $currency) : '',
            'stock' => $stock,
            'in_stock' => $stock === null || $stock > 0,
            'payment_badges' => array_keys($paymentMethods),
        ]);
    }

    /**
     * 通过官方标准主题插槽 site.product.buy_box 直接渲染无外框内嵌购买面板（零正则、无整页 HTML 扫描）。
     * 主题开发者在商品详情页指定位置放置：<?= plugin_slot('site.product.buy_box', ['product' => $item]) ?>
     */
    public function renderProductBuyBox(array $context, PluginContext $plugin): string
    {
        $product = is_array($context['product'] ?? null) ? $context['product'] : null;
        if ($product === null || empty($product['id'])) {
            return '';
        }

        $productId = (int)$product['id'];
        $pricing = new PricingCalculator($plugin);
        $mode = $pricing->resolveEffectiveSaleMode($productId);
        if ($mode === 'inquiry_only') {
            return '';
        }

        $skus = $plugin->products()->getSkus($productId);
        $inventory = new InventoryService($plugin->database());
        $currency = Support::siteCurrency();
        $skuOptions = [];

        foreach ($skus as $sku) {
            $sid = (int)$sku['id'];
            $priceMinor = $pricing->resolveUnitPriceMinor($productId, $sid);
            if ($priceMinor <= 0) {
                continue;
            }
            $skuOptions[] = [
                'id' => $sid,
                'name' => (string)$sku['sku_name'],
                'min_qty' => max(1, (int)($sku['min_qty'] ?? 1)),
                'price_minor' => $priceMinor,
                'price_formatted' => Support::formatMoney($priceMinor, $currency),
                'stock' => $inventory->availableStock($productId, $sid),
            ];
        }

        $defaultPriceMinor = !empty($skuOptions)
            ? $skuOptions[0]['price_minor']
            : $pricing->resolveUnitPriceMinor($productId, 0);
        if ($defaultPriceMinor <= 0) {
            return '';
        }

        $cfg = $plugin->database()->fetchOne(
            'SELECT min_order_qty, max_order_qty FROM ' . $plugin->database()->table('product_configs') . ' WHERE product_id = :pid',
            [':pid' => $productId]
        );
        $defaultStock = !empty($skuOptions)
            ? $skuOptions[0]['stock']
            : $inventory->availableStock($productId, 0);

        return $plugin->views()->render('storefront/buy_box.php', [
            'product' => $product,
            'mode' => $mode,
            'skuOptions' => $skuOptions,
            'defaultPriceFormatted' => Support::formatMoney($defaultPriceMinor, $currency),
            'defaultStock' => $defaultStock,
            'minOrderQty' => max(1, (int)($cfg['min_order_qty'] ?? 1)),
            'maxOrderQty' => max(0, (int)($cfg['max_order_qty'] ?? 0)),
            'csrfToken' => csrf_token(),
        ]);
    }

    public function renderMiniCartDrawer(array $context, PluginContext $plugin): string
    {
        $cart = new CartService($plugin);
        return $plugin->views()->render('storefront/mini_cart.php', [
            'summary' => $cart->summary(),
            'csrfToken' => csrf_token(),
        ]);
    }
}
