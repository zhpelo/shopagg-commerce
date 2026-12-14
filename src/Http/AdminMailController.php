<?php
declare(strict_types=1);

namespace Shopagg\Commerce\Http;

use App\Plugins\Http\Request;
use App\Plugins\Http\Response;
use App\Plugins\PluginContext;
use Shopagg\Commerce\Services\OrderMailerService;

final class AdminMailController
{
    public function index(Request $request, PluginContext $plugin): string
    {
        $logs = (new OrderMailerService($plugin))->listLogs(null, 80);
        return $plugin->views()->render('admin/mail_logs.php', [
            'logs' => $logs,
            'csrfToken' => csrf_token(),
        ]);
    }

    public function resend(Request $request, PluginContext $plugin): Response
    {
        $id = (int)$request->input('id', 0);
        $returnTo = trim((string)$request->input('return_to', '/shopagg-commerce/mail-logs'));
        if (!str_starts_with($returnTo, '/')) {
            $returnTo = '/shopagg-commerce/mail-logs';
        }

        if ($id > 0) {
            $ok = (new OrderMailerService($plugin))->deliverOutboxRecord($id);
            $param = $ok ? 'success=' . rawurlencode('邮件已重新发送') : 'error=' . rawurlencode('邮件发送失败，请查看错误详情');
            return Response::redirect(url($returnTo) . '?' . $param, 303);
        }
        return Response::redirect(url($returnTo), 303);
    }

    public function sendTest(Request $request, PluginContext $plugin): Response
    {
        $to = trim((string)$request->input('test_email', ''));
        try {
            (new OrderMailerService($plugin))->sendTestEmail($to);
            return Response::redirect(url('/shopagg-commerce/mail-logs') . '?success=' . rawurlencode('测试邮件已发送至 ' . $to), 303);
        } catch (\Throwable $e) {
            return Response::redirect(url('/shopagg-commerce/mail-logs') . '?error=' . rawurlencode($e->getMessage()), 303);
        }
    }
}
