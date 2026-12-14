<?php
declare(strict_types=1);

namespace Shopagg\Commerce\Domain;

use App\Plugins\PluginContext;

/**
 * 零售计价与运费计算（预留 Filter 供未来运费模板/优惠券生态插件扩展）。
 */
final class PricingCalculator
{
    public function __construct(private PluginContext $plugin) {}

    public function resolveEffectiveSaleMode(int $productId): string
    {
        $globalDefault = (string)$this->plugin->settings()->get('default_sale_mode', 'inquiry_only');
        if (!in_array($globalDefault, ['inquiry_only', 'hybrid', 'retail_only'], true)) {
            $globalDefault = 'inquiry_only';
        }

        $row = $this->plugin->database()->fetchOne(
            'SELECT sale_mode FROM ' . $this->plugin->database()->table('product_configs') . ' WHERE product_id = :pid',
            [':pid' => $productId]
        );
        $mode = (string)($row['sale_mode'] ?? 'inherit');
        if (in_array($mode, ['inquiry_only', 'hybrid', 'retail_only'], true)) {
            return $mode;
        }
        return $globalDefault;
    }

    /**
     * 解析商品/SKU 零售单价（最小货币单位整型）。
     */
    public function resolveUnitPriceMinor(int $productId, int $skuId = 0): int
    {
        $product = $this->plugin->products()->getById($productId);
        if (!$product) {
            return 0;
        }

        $unitMinor = 0;
        if ($skuId > 0) {
            $sku = $this->plugin->products()->getSkuById($skuId);
            if ($sku && (int)$sku['product_id'] === $productId) {
                $unitMinor = Support::parseMinorAmount($sku['price'] ?? 0);
            }
        }

        if ($unitMinor <= 0) {
            $cfg = $this->plugin->database()->fetchOne(
                'SELECT unit_price_minor FROM ' . $this->plugin->database()->table('product_configs') . ' WHERE product_id = :pid',
                [':pid' => $productId]
            );
            $unitMinor = (int)($cfg['unit_price_minor'] ?? 0);
        }

        if ($unitMinor <= 0 && !empty($product['price_range_min'])) {
            $unitMinor = Support::parseMinorAmount($product['price_range_min']);
        }

        if ($unitMinor <= 0) {
            $tiers = $this->plugin->products()->getPrices($productId);
            if (!empty($tiers)) {
                $unitMinor = Support::parseMinorAmount($tiers[0]['price'] ?? 0);
            }
        }

        $filtered = $this->plugin->filters()->apply('shopagg_commerce.unit_price_minor', $unitMinor, [
            'product_id' => $productId,
            'sku_id' => $skuId,
        ]);
        return max(0, (int)$filtered);
    }

    /**
     * 计算整单小计、运费、折扣与应付总额（全部为 minor_amount 整型）。
     *
     * @param array<int,array{unit_price_minor:int,quantity:int}> $items
     * @return array{subtotal_minor:int,shipping_minor:int,discount_minor:int,total_minor:int,currency:string}
     */
    public function calculateOrderTotals(array $items, array $address = [], array $extra = []): array
    {
        $currency = Support::siteCurrency();
        $subtotal = 0;
        foreach ($items as $item) {
            $subtotal += max(0, (int)$item['unit_price_minor']) * max(1, (int)$item['quantity']);
        }

        $flatShipping = Support::parseMinorAmount($this->plugin->settings()->get('flat_shipping_fee', '0.00'));
        $freeThreshold = Support::parseMinorAmount($this->plugin->settings()->get('free_shipping_threshold', '0.00'));
        $shipping = $flatShipping;
        if ($freeThreshold > 0 && $subtotal >= $freeThreshold) {
            $shipping = 0;
        }

        $shipping = max(0, (int)$this->plugin->filters()->apply('shopagg_commerce.shipping_minor', $shipping, [
            'subtotal_minor' => $subtotal,
            'items' => $items,
            'address' => $address,
            'currency' => $currency,
        ]));

        $discount = max(0, (int)$this->plugin->filters()->apply('shopagg_commerce.discount_minor', 0, [
            'subtotal_minor' => $subtotal,
            'shipping_minor' => $shipping,
            'items' => $items,
            'extra' => $extra,
            'currency' => $currency,
        ]));

        $total = max(0, $subtotal + $shipping - $discount);

        return [
            'subtotal_minor' => $subtotal,
            'shipping_minor' => $shipping,
            'discount_minor' => $discount,
            'total_minor' => $total,
            'currency' => $currency,
        ];
    }
}
