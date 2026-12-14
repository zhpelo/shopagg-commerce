<?php
declare(strict_types=1);

namespace Shopagg\Commerce\Jobs;

use App\Plugins\Contracts\ChunkedJobInterface;
use App\Plugins\Jobs\JobContext;
use App\Plugins\Jobs\JobResult;
use Shopagg\Commerce\Domain\OrderStateMachine;
use Shopagg\Commerce\Domain\Support;
use Shopagg\Commerce\Services\OrderService;

final class ExpireOrdersJob implements ChunkedJobInterface
{
    public function handle(JobContext $job, mixed $cursor): JobResult
    {
        $plugin = $job->plugin;
        $table = $plugin->database()->table('orders');
        $now = Support::nowIso();
        $lastId = max(0, (int)$cursor);

        $rows = $plugin->database()->fetchAll(
            "SELECT id FROM {$table}
             WHERE id > :last
               AND status IN ('pending_payment', 'awaiting_transfer')
               AND expires_at IS NOT NULL
               AND expires_at <= :now
             ORDER BY id ASC
             LIMIT 30",
            [':last' => $lastId, ':now' => $now]
        );

        if (empty($rows)) {
            return JobResult::complete('无超时订单');
        }

        $orderService = new OrderService($plugin);
        $processed = 0;
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $lastId = $id;
            $orderService->cancelOrExpire($id, OrderStateMachine::STATUS_EXPIRED, 'job', 'expire_orders', '订单超时未付款自动关闭并释放库存');
            $processed++;
            if ($job->shouldYield()) {
                return JobResult::continue($lastId, 50, "已关闭 {$processed} 笔超时订单");
            }
        }

        if (count($rows) < 30) {
            return JobResult::complete("共关闭 {$processed} 笔超时订单");
        }
        return JobResult::continue($lastId, 70, "已关闭 {$processed} 笔超时订单");
    }
}
