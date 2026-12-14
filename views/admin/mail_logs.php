<?php
declare(strict_types=1);
?>
<div class="page-header">
    <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
        <div>
            <h1 class="flex items-center gap-2 text-2xl font-bold text-white">
                <i class="fas fa-envelope-open-text"></i>
                订单邮件记录
            </h1>
            <p class="mt-1 text-sm text-white/80">查看下单确认、付款收据、发货通知与商家提醒邮件的投递状态</p>
        </div>
    </div>
</div>

<?php if (!empty($_GET['success'])): ?>
    <div class="mb-4 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800"><?= h((string)$_GET['success']) ?></div>
<?php endif; ?>
<?php if (!empty($_GET['error'])): ?>
    <div class="mb-4 rounded-2xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800"><?= h((string)$_GET['error']) ?></div>
<?php endif; ?>

<div class="card mb-5 p-5">
    <form method="post" action="<?= h(url('/shopagg-commerce/mail-logs/test')) ?>" class="flex flex-wrap items-center gap-3">
        <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
        <input type="email" name="test_email" required placeholder="输入测试收件邮箱（验证 SMTP 配置）" class="w-72 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm">
        <button type="submit" class="rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700">发送测试邮件</button>
    </form>
</div>

<?php if (empty($logs)): ?>
    <div class="card p-10 text-center text-slate-500">暂无订单邮件投递记录</div>
<?php else: ?>
    <div class="admin-table">
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm text-slate-700">
                <thead class="bg-slate-50">
                    <tr>
                        <th>ID</th>
                        <th>模板</th>
                        <th>收件人</th>
                        <th>主题</th>
                        <th>状态 / 尝试次数</th>
                        <th>时间</th>
                        <th>操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($logs as $row): ?>
                        <tr>
                            <td>#<?= (int)$row['id'] ?></td>
                            <td><code><?= h((string)$row['template_key']) ?></code></td>
                            <td><?= h((string)$row['recipient_email']) ?></td>
                            <td>
                                <div class="font-medium"><?= h((string)$row['subject']) ?></div>
                                <?php if (!empty($row['last_error'])): ?>
                                    <div class="text-xs text-rose-600"><?= h((string)$row['last_error']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold <?= ($row['status'] ?? '') === 'sent' ? 'bg-emerald-50 text-emerald-700' : (($row['status'] ?? '') === 'failed' ? 'bg-rose-50 text-rose-700' : 'bg-amber-50 text-amber-700') ?>">
                                    <?= h((string)$row['status']) ?> (<?= (int)$row['attempts'] ?>)
                                </span>
                            </td>
                            <td class="text-xs text-slate-500"><?= h((string)($row['sent_at'] ?: $row['created_at'])) ?></td>
                            <td>
                                <form method="post" action="<?= h(url('/shopagg-commerce/mail-logs/resend')) ?>">
                                    <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                    <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                    <button type="submit" class="rounded-lg border border-slate-200 px-3 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-50">立即重发</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>
