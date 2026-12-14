<?php
declare(strict_types=1);

namespace Shopagg\Commerce\Http;

use App\Plugins\Http\Request;
use App\Plugins\Http\Response;
use App\Plugins\PluginContext;
use Shopagg\Commerce\Services\OrderService;
use Shopagg\Commerce\Services\PaymentCoordinator;

final class PaymentController
{
    public function handleReturn(Request $request, PluginContext $plugin, string $gateway): Response
    {
        $orderNumber = trim((string)$request->input('order', ''));
        $token = trim((string)$request->input('token', ''));

        if ($orderNumber !== '') {
            $order = (new OrderService($plugin))->getOrderByNumber($orderNumber);
            if ($order !== null) {
                try {
                    (new PaymentCoordinator($plugin))->reconcileOrder($order);
                } catch (\Throwable $e) {
                    $plugin->logger()->error('支付返回主动对账异常', ['gateway' => $gateway, 'error' => $e->getMessage()]);
                }
                return Response::redirect(url('/orders/' . rawurlencode($orderNumber) . ($token !== '' ? ('?token=' . rawurlencode($token)) : '')), 303);
            }
        }

        return Response::redirect(url('/order-lookup'), 303);
    }

    public function handleCancel(Request $request, PluginContext $plugin, string $gateway): Response
    {
        $orderNumber = trim((string)$request->input('order', ''));
        $token = trim((string)$request->input('token', ''));
        if ($orderNumber !== '') {
            return Response::redirect(url('/orders/' . rawurlencode($orderNumber) . ($token !== '' ? ('?token=' . rawurlencode($token)) : '')), 303);
        }
        return Response::redirect(url('/cart'), 303);
    }

    public function handleWebhook(Request $request, PluginContext $plugin, string $gateway): Response
    {
        try {
            $result = (new PaymentCoordinator($plugin))->handleWebhook($gateway, $request->rawBody, $request->headers);
            return Response::json(['ok' => true, 'status' => $result->status]);
        } catch (\Throwable $e) {
            $plugin->logger()->error('支付 Webhook 处理失败', ['gateway' => $gateway, 'error' => $e->getMessage()]);
            return Response::json(['ok' => false, 'error' => $e->getMessage()], 400);
        }
    }
}
