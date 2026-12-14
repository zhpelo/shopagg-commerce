<?php
declare(strict_types=1);

namespace Shopagg\Commerce\Jobs;

use App\Plugins\Contracts\ChunkedJobInterface;
use App\Plugins\Jobs\JobContext;
use App\Plugins\Jobs\JobResult;
use Shopagg\Commerce\Domain\Support;
use Shopagg\Commerce\Services\OrderMailerService;

final class DispatchMailOutboxJob implements ChunkedJobInterface
{
    public function handle(JobContext $job, mixed $cursor): JobResult
    {
        $plugin = $job->plugin;
        $table = $plugin->database()->table('mail_outbox');
        $now = Support::nowIso();
        $lastId = max(0, (int)$cursor);

        $rows = $plugin->database()->fetchAll(
            "SELECT id FROM {$table}
             WHERE id > :last
               AND status = 'pending'
               AND (next_retry_at IS NULL OR next_retry_at <= :now)
             ORDER BY id ASC
             LIMIT 20",
            [':last' => $lastId, ':now' => $now]
        );

        if (empty($rows)) {
            return JobResult::complete('邮件投递队列已清空');
        }

        $mailer = new OrderMailerService($plugin);
        $sent = 0;
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $lastId = $id;
            if ($mailer->deliverOutboxRecord($id)) {
                $sent++;
            }
            if ($job->shouldYield()) {
                return JobResult::continue($lastId, 50, "已投递 {$sent} 封订单邮件");
            }
        }

        return count($rows) < 20
            ? JobResult::complete("本批共投递 {$sent} 封订单邮件")
            : JobResult::continue($lastId, 75, "已投递 {$sent} 封订单邮件");
    }
}
