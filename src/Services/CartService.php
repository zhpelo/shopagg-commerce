<?php
declare(strict_types=1);

namespace Shopagg\Commerce\Services;

use App\Plugins\Contracts\CartManagerInterface;
use App\Plugins\DTO\Money;
use App\Plugins\PluginContext;
use Shopagg\Commerce\Domain\InventoryService;
use Shopagg\Commerce\Domain\PricingCalculator;
use Shopagg\Commerce\Domain\Support;

final class CartService implements CartManagerInterface
{
    private const COOKIE_NAME = 'shopagg_cart_token';
    private const TTL_SECONDS = 2592000; // 30 days
    private ?string $activeToken = null;

    public function __construct(private PluginContext $plugin) {}

    public function items(): array
    {
        $cart = $this->findCurrentCart(false);
        if ($cart === null) {
            return [];
        }

        $rows = $this->plugin->database()->fetchAll(
            'SELECT * FROM ' . $this->plugin->database()->table('cart_items') . ' WHERE cart_id = :cid ORDER BY id ASC',
            [':cid' => (int)$cart['id']]
        );

        $pricing = new PricingCalculator($this->plugin);
        $inventory = new InventoryService($this->plugin->database());
        $currency = Support::siteCurrency();
        $enriched = [];

        foreach ($rows as $row) {
            $productId = (int)$row['product_id'];
            $skuId = (int)$row['sku_id'];
            $product = $this->plugin->products()->getById($productId);
            if (!$product || !empty($product['deleted_at']) || ($product['status'] ?? '') !== 'active') {
                continue;
            }
            $mode = $pricing->resolveEffectiveSaleMode($productId);
            if ($mode === 'inquiry_only') {
                continue;
            }

            $skuName = '';
            if ($skuId > 0) {
                $sku = $this->plugin->products()->getSkuById($skuId);
                if (!$sku || (int)$sku['product_id'] !== $productId) {
                    continue;
                }
                $skuName = (string)($sku['sku_name'] ?? '');
            }

            $unitMinor = $pricing->resolveUnitPriceMinor($productId, $skuId);
            if ($unitMinor <= 0) {
                continue;
            }

            $qty = max(1, (int)$row['quantity']);
            $available = $inventory->availableStock($productId, $skuId);
            $lineTotalMinor = $unitMinor * $qty;

            $enriched[] = [
                'line_id' => (string)$row['line_key'],
                'product_id' => $productId,
                'sku_id' => $skuId,
                'title' => (string)$product['title'],
                'slug' => (string)$product['slug'],
                'sku_name' => $skuName,
                'image' => (string)($product['cover'] ?? ''),
                'quantity' => $qty,
                'available_stock' => $available,
                'unit_price_minor' => $unitMinor,
                'unit_price_formatted' => Support::formatMoney($unitMinor, $currency),
                'line_total_minor' => $lineTotalMinor,
                'line_total_formatted' => Support::formatMoney($lineTotalMinor, $currency),
                'currency' => $currency,
            ];
        }

        return $enriched;
    }

    public function add(string|int $productId, int $quantity = 1, array $options = []): void
    {
        $productId = (int)$productId;
        $skuId = max(0, (int)($options['sku_id'] ?? 0));
        $quantity = max(1, $quantity);

        $product = $this->plugin->products()->getById($productId);
        if (!$product || !empty($product['deleted_at']) || ($product['status'] ?? '') !== 'active') {
            throw new \InvalidArgumentException('该商品已下架或不存在');
        }

        $pricing = new PricingCalculator($this->plugin);
        if ($pricing->resolveEffectiveSaleMode($productId) === 'inquiry_only') {
            throw new \InvalidArgumentException('该商品仅支持 B2B 询盘，暂不支持直接购买');
        }

        $skus = $this->plugin->products()->getSkus($productId);
        if (!empty($skus) && $skuId <= 0) {
            $skuId = (int)$skus[0]['id'];
        }
        if ($skuId > 0) {
            $sku = $this->plugin->products()->getSkuById($skuId);
            if (!$sku || (int)$sku['product_id'] !== $productId) {
                throw new \InvalidArgumentException('所选规格无效');
            }
        }

        $unitMinor = $pricing->resolveUnitPriceMinor($productId, $skuId);
        if ($unitMinor <= 0) {
            throw new \InvalidArgumentException('该商品尚未设置有效零售单价');
        }

        $cfg = $this->plugin->database()->fetchOne(
            'SELECT min_order_qty, max_order_qty FROM ' . $this->plugin->database()->table('product_configs') . ' WHERE product_id = :pid',
            [':pid' => $productId]
        );
        $minQty = max(1, (int)($cfg['min_order_qty'] ?? 1));
        $maxQty = max(0, (int)($cfg['max_order_qty'] ?? 0));

        $cart = $this->findCurrentCart(true);
        $lineKey = $productId . ':' . $skuId;
        $table = $this->plugin->database()->table('cart_items');
        $existing = $this->plugin->database()->fetchOne(
            "SELECT id, quantity FROM {$table} WHERE cart_id = :cid AND line_key = :lk",
            [':cid' => (int)$cart['id'], ':lk' => $lineKey]
        );

        $newQty = max($minQty, ($existing ? (int)$existing['quantity'] : 0) + $quantity);
        if ($maxQty > 0 && $newQty > $maxQty) {
            throw new \InvalidArgumentException("单次限购 {$maxQty} 件");
        }

        $available = (new InventoryService($this->plugin->database()))->availableStock($productId, $skuId);
        if ($available !== null && $newQty > $available) {
            throw new \InvalidArgumentException("当前可售库存仅剩 {$available} 件");
        }

        $now = Support::nowIso();
        if ($existing) {
            $stmt = $this->plugin->database()->prepare(
                "UPDATE {$table} SET quantity = :qty, updated_at = :now WHERE id = :id"
            );
            $stmt->bindValue(':qty', $newQty, SQLITE3_INTEGER);
            $stmt->bindValue(':now', $now, SQLITE3_TEXT);
            $stmt->bindValue(':id', (int)$existing['id'], SQLITE3_INTEGER);
            $stmt->execute();
        } else {
            $stmt = $this->plugin->database()->prepare(
                "INSERT INTO {$table} (cart_id, line_key, product_id, sku_id, quantity, options_json, created_at, updated_at)
                 VALUES (:cid, :lk, :pid, :sid, :qty, :opt, :now, :now)"
            );
            $stmt->bindValue(':cid', (int)$cart['id'], SQLITE3_INTEGER);
            $stmt->bindValue(':lk', $lineKey, SQLITE3_TEXT);
            $stmt->bindValue(':pid', $productId, SQLITE3_INTEGER);
            $stmt->bindValue(':sid', $skuId, SQLITE3_INTEGER);
            $stmt->bindValue(':qty', $newQty, SQLITE3_INTEGER);
            $stmt->bindValue(':opt', json_encode($options, JSON_UNESCAPED_UNICODE), SQLITE3_TEXT);
            $stmt->bindValue(':now', $now, SQLITE3_TEXT);
            $stmt->execute();
        }
    }

    public function updateQuantity(string $lineId, int $quantity): void
    {
        if ($quantity <= 0) {
            $this->remove($lineId);
            return;
        }
        $cart = $this->findCurrentCart(false);
        if ($cart === null) {
            return;
        }

        $table = $this->plugin->database()->table('cart_items');
        $row = $this->plugin->database()->fetchOne(
            "SELECT id, product_id, sku_id FROM {$table} WHERE cart_id = :cid AND line_key = :lk",
            [':cid' => (int)$cart['id'], ':lk' => $lineId]
        );
        if ($row === null) {
            return;
        }

        $available = (new InventoryService($this->plugin->database()))->availableStock((int)$row['product_id'], (int)$row['sku_id']);
        if ($available !== null && $quantity > $available) {
            throw new \InvalidArgumentException("当前可售库存仅剩 {$available} 件");
        }

        $stmt = $this->plugin->database()->prepare(
            "UPDATE {$table} SET quantity = :qty, updated_at = :now WHERE id = :id"
        );
        $stmt->bindValue(':qty', $quantity, SQLITE3_INTEGER);
        $stmt->bindValue(':now', Support::nowIso(), SQLITE3_TEXT);
        $stmt->bindValue(':id', (int)$row['id'], SQLITE3_INTEGER);
        $stmt->execute();
    }

    public function remove(string $lineId): void
    {
        $cart = $this->findCurrentCart(false);
        if ($cart === null) {
            return;
        }
        $table = $this->plugin->database()->table('cart_items');
        $stmt = $this->plugin->database()->prepare("DELETE FROM {$table} WHERE cart_id = :cid AND line_key = :lk");
        $stmt->bindValue(':cid', (int)$cart['id'], SQLITE3_INTEGER);
        $stmt->bindValue(':lk', $lineId, SQLITE3_TEXT);
        $stmt->execute();
    }

    public function total(): Money
    {
        $sum = 0;
        foreach ($this->items() as $item) {
            $sum += (int)$item['line_total_minor'];
        }
        return Support::money($sum, Support::siteCurrency());
    }

    public function itemCount(): int
    {
        $count = 0;
        foreach ($this->items() as $item) {
            $count += (int)$item['quantity'];
        }
        return $count;
    }

    public function clear(): void
    {
        $cart = $this->findCurrentCart(false);
        if ($cart === null) {
            return;
        }
        $table = $this->plugin->database()->table('cart_items');
        $stmt = $this->plugin->database()->prepare("DELETE FROM {$table} WHERE cart_id = :cid");
        $stmt->bindValue(':cid', (int)$cart['id'], SQLITE3_INTEGER);
        $stmt->execute();
    }

    public function summary(): array
    {
        $items = $this->items();
        $pricing = new PricingCalculator($this->plugin);
        $totals = $pricing->calculateOrderTotals($items);
        $currency = $totals['currency'];

        return [
            'items' => $items,
            'count' => array_sum(array_column($items, 'quantity')),
            'currency' => $currency,
            'subtotal_minor' => $totals['subtotal_minor'],
            'subtotal_formatted' => Support::formatMoney($totals['subtotal_minor'], $currency),
            'shipping_minor' => $totals['shipping_minor'],
            'shipping_formatted' => Support::formatMoney($totals['shipping_minor'], $currency),
            'total_minor' => $totals['total_minor'],
            'total_formatted' => Support::formatMoney($totals['total_minor'], $currency),
        ];
    }

    private function findCurrentCart(bool $createIfMissing): ?array
    {
        $token = $this->resolveCartToken($createIfMissing);
        if ($token === null) {
            return null;
        }

        $table = $this->plugin->database()->table('carts');
        $cart = $this->plugin->database()->fetchOne("SELECT * FROM {$table} WHERE cart_token = :tok", [':tok' => $token]);
        if ($cart !== null || !$createIfMissing) {
            return $cart;
        }

        $now = Support::nowIso();
        $expires = gmdate('c', time() + self::TTL_SECONDS);
        $stmt = $this->plugin->database()->prepare(
            "INSERT INTO {$table} (cart_token, member_id, currency, expires_at, created_at, updated_at)
             VALUES (:tok, NULL, :cur, :exp, :now, :now)"
        );
        $stmt->bindValue(':tok', $token, SQLITE3_TEXT);
        $stmt->bindValue(':cur', Support::siteCurrency(), SQLITE3_TEXT);
        $stmt->bindValue(':exp', $expires, SQLITE3_TEXT);
        $stmt->bindValue(':now', $now, SQLITE3_TEXT);
        $stmt->execute();

        return $this->plugin->database()->fetchOne("SELECT * FROM {$table} WHERE cart_token = :tok", [':tok' => $token]);
    }

    private function resolveCartToken(bool $create): ?string
    {
        if ($this->activeToken !== null) {
            return $this->activeToken;
        }

        $cookie = trim((string)($_COOKIE[self::COOKIE_NAME] ?? ''));
        if ($cookie !== '' && preg_match('/^[a-f0-9]{32,64}$/', $cookie) === 1) {
            $this->activeToken = $cookie;
            return $cookie;
        }

        $sessionToken = (string)$this->plugin->session()->get('cart_token', '');
        if ($sessionToken !== '' && preg_match('/^[a-f0-9]{32,64}$/', $sessionToken) === 1) {
            $this->activeToken = $sessionToken;
            return $sessionToken;
        }

        if (!$create) {
            return null;
        }

        $token = bin2hex(random_bytes(24));
        $this->activeToken = $token;
        $this->plugin->session()->set('cart_token', $token);
        if (!headers_sent()) {
            setcookie(self::COOKIE_NAME, $token, [
                'expires' => time() + self::TTL_SECONDS,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
            ]);
        }
        return $token;
    }
}
