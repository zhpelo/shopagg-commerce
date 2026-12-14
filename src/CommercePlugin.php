<?php
declare(strict_types=1);

namespace Shopagg\Commerce;

use App\Plugins\Contracts\PluginInterface;
use App\Plugins\PluginContext;

final class CommercePlugin implements PluginInterface
{
    public function activate(PluginContext $context): void
    {
        if ((string)$context->settings()->get('order_prefix', '') === '') {
            $context->settings()->set('order_prefix', 'SO', true);
        }
        if ((string)$context->settings()->get('default_sale_mode', '') === '') {
            $context->settings()->set('default_sale_mode', 'inquiry_only', true);
        }
    }

    public function deactivate(PluginContext $context): void
    {
        // 停用时保留全部订单、库存与邮件记录，待执行任务由核心自动暂停。
    }

    public function uninstall(PluginContext $context): void
    {
        // 核心卸载逻辑仅在后台显式「永久清除」时清理插件表与配置。
    }
}
