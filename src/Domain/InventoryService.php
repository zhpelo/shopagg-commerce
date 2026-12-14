<?php
declare(strict_types=1);

namespace Shopagg\Commerce\Domain;

use App\Plugins\PluginDatabase;

/**
 * 基于 SQLite 条件更新的原子库存预扣、确认扣减、释放与回补服务。
 */
final class InventoryService
{
    public function __construct(private PluginDatabase $db) {}

    /**
     * 读取商品或 SKU 当前可售库存（未开启库存跟踪返回 null 表示不限量）。
     */
    public function availableStock(int $productId, int $skuId = 0): ?int
    {
        $config = $this->db->fetchOne(
            'SELECT track_inventory, stock_qty, reserved_qty FROM ' . $this->db->table('product_configs') . ' WHERE product_id = :pid',
            [':pid' => $productId]
        );
        if ($config === null || (int)($config['track_inventory'] ?? 0) !== 1) {
            return null;
        }

        if ($skuId > 0) {
            $sku = $this->db->fetchOne(
                'SELECT stock_qty, reserved_qty, allow_backorder FROM ' . $this->db->table('sku_inventory') . ' WHERE sku_id = :sid',
                [':sid' => $skuId]
            );
            if ($sku === null) {
                return null;
            }
            if ((int)($sku['allow_backorder'] ?? 0) === 1) {
                return null;
            }
            return max(0, (int)$sku['stock_qty'] - (int)$sku['reserved_qty']);
        }

        return max(0, (int)$config['stock_qty'] - (int)$config['reserved_qty']);
    }

    /**
     * 下单事务内原子预扣库存；任一项不足直接抛出异常触发回滚。
     *
     * @param array<int,array{product_id:int,sku_id:int,quantity:int,title:string}> $items
     */
    public function reserveItems(array $items): bool
    {
        $reservedAny = false;
        $now = Support::nowIso();
        $cfgTable = $this->db->table('product_configs');
        $skuTable = $this->db->table('sku_inventory');

        foreach ($items as $item) {
            $productId = (int)$item['product_id'];
            $skuId = (int)($item['sku_id'] ?? 0);
            $qty = max(1, (int)$item['quantity']);

            $config = $this->db->fetchOne(
                "SELECT track_inventory FROM {$cfgTable} WHERE product_id = :pid",
                [':pid' => $productId]
            );
            if ($config === null || (int)($config['track_inventory'] ?? 0) !== 1) {
                continue;
            }

            if ($skuId > 0) {
                $skuRow = $this->db->fetchOne(
                    "SELECT id, allow_backorder FROM {$skuTable} WHERE sku_id = :sid",
                    [':sid' => $skuId]
                );
                if ($skuRow === null || (int)($skuRow['allow_backorder'] ?? 0) === 1) {
                    continue;
                }
                $stmt = $this->db->prepare(
                    "UPDATE {$skuTable} SET reserved_qty = reserved_qty + :qty, updated_at = :now
                     WHERE sku_id = :sid AND (stock_qty - reserved_qty) >= :qty"
                );
                if ($stmt === false) {
                    throw new \RuntimeException('库存预扣语句准备失败');
                }
                $stmt->bindValue(':qty', $qty, SQLITE3_INTEGER);
                $stmt->bindValue(':now', $now, SQLITE3_TEXT);
                $stmt->bindValue(':sid', $skuId, SQLITE3_INTEGER);
                $stmt->execute();
                if ($this->db->changes() !== 1) {
                    throw new \RuntimeException('商品库存不足：' . ($item['title'] ?? '#' . $productId));
                }
                $reservedAny = true;
                continue;
            }

            $stmt = $this->db->prepare(
                "UPDATE {$cfgTable} SET reserved_qty = reserved_qty + :qty, updated_at = :now
                 WHERE product_id = :pid AND track_inventory = 1 AND (stock_qty - reserved_qty) >= :qty"
            );
            if ($stmt === false) {
                throw new \RuntimeException('库存预扣语句准备失败');
            }
            $stmt->bindValue(':qty', $qty, SQLITE3_INTEGER);
            $stmt->bindValue(':now', $now, SQLITE3_TEXT);
            $stmt->bindValue(':pid', $productId, SQLITE3_INTEGER);
            $stmt->execute();
            if ($this->db->changes() !== 1) {
                throw new \RuntimeException('商品库存不足：' . ($item['title'] ?? '#' . $productId));
            }
            $reservedAny = true;
        }

        return $reservedAny;
    }

    /**
     * 付款成功后将预扣库存转为正式扣减。
     */
    public function commitItems(array $items): void
    {
        $now = Support::nowIso();
        $cfgTable = $this->db->table('product_configs');
        $skuTable = $this->db->table('sku_inventory');

        foreach ($items as $item) {
            $productId = (int)$item['product_id'];
            $skuId = (int)($item['sku_id'] ?? 0);
            $qty = max(1, (int)$item['quantity']);

            if ($skuId > 0) {
                $stmt = $this->db->prepare(
                    "UPDATE {$skuTable}
                     SET stock_qty = CASE WHEN stock_qty >= :qty THEN stock_qty - :qty ELSE 0 END,
                         reserved_qty = CASE WHEN reserved_qty >= :qty THEN reserved_qty - :qty ELSE 0 END,
                         updated_at = :now
                     WHERE sku_id = :sid"
                );
                if ($stmt !== false) {
                    $stmt->bindValue(':qty', $qty, SQLITE3_INTEGER);
                    $stmt->bindValue(':now', $now, SQLITE3_TEXT);
                    $stmt->bindValue(':sid', $skuId, SQLITE3_INTEGER);
                    $stmt->execute();
                }
                continue;
            }

            $stmt = $this->db->prepare(
                "UPDATE {$cfgTable}
                 SET stock_qty = CASE WHEN stock_qty >= :qty THEN stock_qty - :qty ELSE 0 END,
                     reserved_qty = CASE WHEN reserved_qty >= :qty THEN reserved_qty - :qty ELSE 0 END,
                     updated_at = :now
                 WHERE product_id = :pid AND track_inventory = 1"
            );
            if ($stmt !== false) {
                $stmt->bindValue(':qty', $qty, SQLITE3_INTEGER);
                $stmt->bindValue(':now', $now, SQLITE3_TEXT);
                $stmt->bindValue(':pid', $productId, SQLITE3_INTEGER);
                $stmt->execute();
            }
        }
    }

    /**
     * 取消或超时关闭订单时释放预扣库存。
     */
    public function releaseItems(array $items): void
    {
        $now = Support::nowIso();
        $cfgTable = $this->db->table('product_configs');
        $skuTable = $this->db->table('sku_inventory');

        foreach ($items as $item) {
            $productId = (int)$item['product_id'];
            $skuId = (int)($item['sku_id'] ?? 0);
            $qty = max(1, (int)$item['quantity']);

            if ($skuId > 0) {
                $stmt = $this->db->prepare(
                    "UPDATE {$skuTable}
                     SET reserved_qty = CASE WHEN reserved_qty >= :qty THEN reserved_qty - :qty ELSE 0 END,
                         updated_at = :now
                     WHERE sku_id = :sid"
                );
                if ($stmt !== false) {
                    $stmt->bindValue(':qty', $qty, SQLITE3_INTEGER);
                    $stmt->bindValue(':now', $now, SQLITE3_TEXT);
                    $stmt->bindValue(':sid', $skuId, SQLITE3_INTEGER);
                    $stmt->execute();
                }
                continue;
            }

            $stmt = $this->db->prepare(
                "UPDATE {$cfgTable}
                 SET reserved_qty = CASE WHEN reserved_qty >= :qty THEN reserved_qty - :qty ELSE 0 END,
                     updated_at = :now
                 WHERE product_id = :pid AND track_inventory = 1"
            );
            if ($stmt !== false) {
                $stmt->bindValue(':qty', $qty, SQLITE3_INTEGER);
                $stmt->bindValue(':now', $now, SQLITE3_TEXT);
                $stmt->bindValue(':pid', $productId, SQLITE3_INTEGER);
                $stmt->execute();
            }
        }
    }

    /**
     * 未发货退款时可选回补已扣减库存。
     */
    public function restockItems(array $items): void
    {
        $now = Support::nowIso();
        $cfgTable = $this->db->table('product_configs');
        $skuTable = $this->db->table('sku_inventory');

        foreach ($items as $item) {
            $productId = (int)$item['product_id'];
            $skuId = (int)($item['sku_id'] ?? 0);
            $qty = max(1, (int)$item['quantity']);

            if ($skuId > 0) {
                $stmt = $this->db->prepare(
                    "UPDATE {$skuTable} SET stock_qty = stock_qty + :qty, updated_at = :now WHERE sku_id = :sid"
                );
                if ($stmt !== false) {
                    $stmt->bindValue(':qty', $qty, SQLITE3_INTEGER);
                    $stmt->bindValue(':now', $now, SQLITE3_TEXT);
                    $stmt->bindValue(':sid', $skuId, SQLITE3_INTEGER);
                    $stmt->execute();
                }
                continue;
            }

            $stmt = $this->db->prepare(
                "UPDATE {$cfgTable} SET stock_qty = stock_qty + :qty, updated_at = :now WHERE product_id = :pid AND track_inventory = 1"
            );
            if ($stmt !== false) {
                $stmt->bindValue(':qty', $qty, SQLITE3_INTEGER);
                $stmt->bindValue(':now', $now, SQLITE3_TEXT);
                $stmt->bindValue(':pid', $productId, SQLITE3_INTEGER);
                $stmt->execute();
            }
        }
    }
}
