<?php
declare(strict_types=1);
use Shopagg\Commerce\Domain\OrderStateMachine;
use Shopagg\Commerce\Domain\Support;

$status = (string)$order['status'];
$currency = (string)$order['currency'];
$actionUrl = url('/shopagg-commerce/orders/' . rawurlencode((string)$order['order_number']) . '/action');
?>
<div class="page-header">
    <div class="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-white">订单 <?= h((string)$order['order_number']) ?></h1>
            <p class="mt-1 text-sm text-white/80">
                状态：<?= h(OrderStateMachine::label($status)) ?> · 总额：<?= h(Support::formatMoney((int)$order['total_minor'], $currency)) ?>
            </p>
        </div>
        <a href="<?= h(url('/shopagg-commerce/orders')) ?>" class="inline-flex items-center gap-2 rounded-xl bg-white px-4 py-2.5 text-sm font-semibold text-indigo-600 shadow-sm hover:bg-slate-50">
            <i class="fas fa-arrow-left"></i> 返回列表
        </a>
    </div>
</div>

<?php if (!empty($_GET['success'])): ?>
    <div class="mb-4 rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800"><?= h((string)$_GET['success']) ?></div>
<?php endif; ?>
<?php if (!empty($_GET['error'])): ?>
    <div class="mb-4 rounded-2xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800"><?= h((string)$_GET['error']) ?></div>
<?php endif; ?>

<div class="grid gap-6 xl:grid-cols-12">
    <div class="xl:col-span-8 space-y-5">
        <div class="card p-6">
            <h2 class="mb-4 text-base font-bold text-slate-900">商品快照</h2>
            <table class="min-w-full text-sm">
                <thead>
                    <tr class="border-b border-slate-200 text-left text-xs text-slate-500">
                        <th class="py-2">商品</th><th class="py-2">单价</th><th class="py-2">数量</th><th class="py-2">小计</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($items as $it): ?>
                        <tr class="border-b border-slate-100">
                            <td class="py-3">
                                <strong><?= h((string)$it['title_snapshot']) ?></strong>
                                <?php if (!empty($it['sku_name_snapshot'])): ?>
                                    <div class="text-xs text-slate-500"><?= h((string)$it['sku_name_snapshot']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="py-3"><?= h(Support::formatMoney((int)$it['unit_price_minor'], $currency)) ?></td>
                            <td class="py-3"><?= (int)$it['quantity'] ?></td>
                            <td class="py-3 font-semibold"><?= h(Support::formatMoney((int)$it['line_total_minor'], $currency)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="card p-6">
            <h2 class="mb-4 text-base font-bold text-slate-900">操作审计日志</h2>
            <ul class="space-y-2 text-sm">
                <?php foreach ($events as $ev): ?>
                    <li class="flex items-start justify-between border-b border-slate-100 pb-2">
                        <div>
                            <span class="font-medium text-slate-800"><?= h((string)$ev['message']) ?></span>
                            <span class="ml-2 text-xs text-slate-400"><?= h((string)$ev['actor_type']) ?> <?= h((string)$ev['actor_id']) ?></span>
                        </div>
                        <span class="text-xs text-slate-400"><?= h((string)$ev['created_at']) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>

        <div class="card p-6">
            <h2 class="mb-4 text-base font-bold text-slate-900">订单邮件投递记录</h2>
            <?php if (empty($mailLogs)): ?>
                <p class="text-sm text-slate-500">暂无邮件记录。</p>
            <?php else: ?>
                <div class="space-y-2 text-sm">
                    <?php foreach ($mailLogs as $ml): ?>
                        <div class="flex items-center justify-between rounded-xl border border-slate-200 px-3 py-2">
                            <div>
                                <div class="font-medium"><?= h((string)$ml['subject']) ?></div>
                                <div class="text-xs text-slate-500">收件人：<?= h((string)$ml['recipient_email']) ?> · 状态：<?= h((string)$ml['status']) ?></div>
                                <?php if (!empty($ml['last_error'])): ?>
                                    <div class="text-xs text-rose-600"><?= h((string)$ml['last_error']) ?></div>
                                <?php endif; ?>
                            </div>
                            <form method="post" action="<?= h(url('/shopagg-commerce/mail-logs/resend')) ?>">
                                <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                                <input type="hidden" name="id" value="<?= (int)$ml['id'] ?>">
                                <input type="hidden" name="return_to" value="<?= h('/shopagg-commerce/orders/' . rawurlencode((string)$order['order_number'])) ?>">
                                <button type="submit" class="rounded-lg border border-slate-200 px-2.5 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-50">重发</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="xl:col-span-4 space-y-5">
        <div class="card p-6 text-sm">
            <h2 class="mb-3 text-base font-bold text-slate-900">客户与收货地址</h2>
            <p class="font-semibold"><?= h((string)$order['customer_name']) ?></p>
            <p class="text-slate-600"><?= h((string)$order['customer_email']) ?></p>
            <?php if (!empty($order['customer_phone'])): ?><p class="text-slate-600"><?= h((string)$order['customer_phone']) ?></p><?php endif; ?>
            <p class="mt-2 text-slate-600">
                <?= h((string)($address['country'] ?? '')) ?> <?= h((string)($address['city'] ?? '')) ?> <?= h((string)($address['postal_code'] ?? '')) ?><br>
                <?= h((string)($address['address'] ?? '')) ?>
            </p>
        </div>

        <div class="card p-6 space-y-4 text-sm">
            <h2 class="text-base font-bold text-slate-900">订单操作</h2>

            <?php if (in_array($status, [OrderStateMachine::STATUS_AWAITING_TRANSFER, OrderStateMachine::STATUS_PENDING_PAYMENT], true)): ?>
                <form method="post" action="<?= h($actionUrl) ?>" class="space-y-2">
                    <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="confirm_payment">
                    <button type="submit" class="w-full rounded-xl bg-emerald-600 px-4 py-2.5 font-semibold text-white hover:bg-emerald-700">确认收款（标记已付）</button>
                </form>
                <form method="post" action="<?= h($actionUrl) ?>">
                    <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="cancel">
                    <button type="submit" class="w-full rounded-xl border border-rose-200 bg-rose-50 px-4 py-2 font-semibold text-rose-700 hover:bg-rose-100">取消订单并释放库存</button>
                </form>
            <?php endif; ?>

            <?php if ($status === OrderStateMachine::STATUS_PAID): ?>
                <form method="post" action="<?= h($actionUrl) ?>" class="space-y-2 border-t border-slate-100 pt-3">
                    <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="ship">
                    <input type="text" name="carrier" required placeholder="承运商（如 DHL / FedEx）" class="w-full rounded-xl border border-slate-200 px-3 py-2">
                    <input type="text" name="tracking_number" required placeholder="运单号" class="w-full rounded-xl border border-slate-200 px-3 py-2">
                    <input type="url" name="tracking_url" placeholder="物流追踪链接（可选）" class="w-full rounded-xl border border-slate-200 px-3 py-2">
                    <button type="submit" class="w-full rounded-xl bg-indigo-600 px-4 py-2.5 font-semibold text-white hover:bg-indigo-700">确认发货并邮件通知买家</button>
                </form>
            <?php endif; ?>

            <?php if ($status === OrderStateMachine::STATUS_SHIPPED): ?>
                <form method="post" action="<?= h($actionUrl) ?>">
                    <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="complete">
                    <button type="submit" class="w-full rounded-xl bg-emerald-600 px-4 py-2.5 font-semibold text-white hover:bg-emerald-700">标记已完成</button>
                </form>
            <?php endif; ?>

            <?php if (in_array($status, [OrderStateMachine::STATUS_PAID, OrderStateMachine::STATUS_SHIPPED, OrderStateMachine::STATUS_COMPLETED], true)): ?>
                <form method="post" action="<?= h($actionUrl) ?>" class="space-y-2 border-t border-slate-100 pt-3">
                    <input type="hidden" name="csrf" value="<?= h($csrfToken) ?>">
                    <input type="hidden" name="action" value="refund">
                    <input type="text" name="reason" placeholder="退款原因" class="w-full rounded-xl border border-slate-200 px-3 py-2">
                    <?php if ($status === OrderStateMachine::STATUS_PAID): ?>
                        <label class="flex items-center gap-2 text-xs text-slate-600">
                            <input type="checkbox" name="restock" value="1" checked> 未发货退款同时回补库存
                        </label>
                    <?php endif; ?>
                    <button type="submit" class="w-full rounded-xl border border-rose-200 bg-rose-50 px-4 py-2 font-semibold text-rose-700 hover:bg-rose-100">执行退款</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>
