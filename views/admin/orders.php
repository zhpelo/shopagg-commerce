<?php
declare(strict_types=1);
use Shopagg\Commerce\Domain\OrderStateMachine;
use Shopagg\Commerce\Domain\Support;
?>
<div class="page-header">
    <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
        <div>
            <h1 class="flex items-center gap-2 text-2xl font-bold text-white">
                <i class="fas fa-cart-shopping"></i>
                零售订单
            </h1>
            <p class="mt-1 text-sm text-white/80">共 <?= (int)$total ?> 笔零售订单</p>
        </div>
        <div class="header-actions flex items-center gap-3">
            <a href="<?= h(url('/shopagg-commerce/orders/export?status=' . rawurlencode($currentStatus) . '&q=' . rawurlencode($query))) ?>" class="inline-flex items-center gap-2 rounded-xl bg-white px-4 py-2.5 text-sm font-semibold text-indigo-600 shadow-sm transition hover:bg-slate-50">
                <i class="fas fa-download"></i>
                <span>导出 CSV</span>
            </a>
        </div>
    </div>
</div>

<div class="card mb-5 p-4">
    <form method="get" action="<?= h(url('/shopagg-commerce/orders')) ?>" class="flex flex-wrap items-center gap-3">
        <select name="status" class="rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm">
            <option value="">全部状态</option>
            <?php foreach ($statuses as $k => $label): ?>
                <option value="<?= h($k) ?>" <?= $currentStatus === $k ? 'selected' : '' ?>><?= h($label) ?></option>
            <?php endforeach; ?>
        </select>
        <input type="text" name="q" value="<?= h($query) ?>" placeholder="搜索订单号 / 客户姓名 / 邮箱" class="w-64 rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm">
        <button type="submit" class="rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700">筛选</button>
    </form>
</div>

<?php if (empty($orders)): ?>
    <div class="card p-10 text-center text-slate-500">暂无零售订单记录</div>
<?php else: ?>
    <div class="admin-table">
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm text-slate-700">
                <thead class="bg-slate-50">
                    <tr>
                        <th>订单号</th>
                        <th>客户</th>
                        <th>支付方式</th>
                        <th>金额</th>
                        <th>状态</th>
                        <th>下单时间</th>
                        <th>操作</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($orders as $o): ?>
                        <tr>
                            <td><strong class="font-mono"><?= h((string)$o['order_number']) ?></strong></td>
                            <td>
                                <div class="font-medium"><?= h((string)$o['customer_name']) ?></div>
                                <div class="text-xs text-slate-500"><?= h((string)$o['customer_email']) ?></div>
                            </td>
                            <td><?= h((string)$o['payment_method']) ?></td>
                            <td><strong><?= h(Support::formatMoney((int)$o['total_minor'], (string)$o['currency'])) ?></strong></td>
                            <td>
                                <span class="inline-flex rounded-full bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-700">
                                    <?= h(OrderStateMachine::label((string)$o['status'])) ?>
                                </span>
                            </td>
                            <td class="text-xs text-slate-500"><?= h((string)$o['created_at']) ?></td>
                            <td>
                                <a href="<?= h(url('/shopagg-commerce/orders/' . rawurlencode((string)$o['order_number']))) ?>" class="inline-flex items-center gap-1 rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">
                                    管理订单
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>
