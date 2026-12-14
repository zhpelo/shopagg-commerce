<?php
declare(strict_types=1);

namespace Shopagg\Commerce\Http;

use App\Plugins\Http\Request;
use App\Plugins\Http\Response;
use App\Plugins\PluginContext;
use Shopagg\Commerce\Domain\OrderStateMachine;
use Shopagg\Commerce\Domain\Support;
use Shopagg\Commerce\Services\OrderMailerService;
use Shopagg\Commerce\Services\OrderService;
use Shopagg\Commerce\Services\PaymentCoordinator;

final class AdminOrderController
{
    public function index(Request $request, PluginContext $plugin): string
    {
        $status = trim((string)$request->input('status', ''));
        $query = trim((string)$request->input('q', ''));
        $page = max(1, (int)$request->input('page', 1));
        $perPage = 20;

        $service = new OrderService($plugin);
        $list = $service->listOrders($status, $query, $perPage, ($page - 1) * $perPage);

        return $plugin->views()->render('admin/orders.php', [
            'orders' => $list['items'],
            'total' => $list['total'],
            'page' => $page,
            'perPage' => $perPage,
            'currentStatus' => $status,
            'query' => $query,
            'statuses' => OrderStateMachine::allStatuses(),
        ]);
    }

    public function show(Request $request, PluginContext $plugin, string $number): string
    {
        $service = new OrderService($plugin);
        $order = $service->getOrderByNumber($number);
        if ($order === null) {
            return '<div class="card p-6 text-slate-600">订单不存在。</div>';
        }

        $orderId = (int)$order['id'];
        return $plugin->views()->render('admin/order_detail.php', [
            'order' => $order,
            'items' => $service->getOrderItems($orderId),
            'shipments' => $service->getOrderShipments($orderId),
            'events' => $service->getOrderEvents($orderId),
            'attempts' => $service->getOrderPaymentAttempts($orderId),
            'mailLogs' => (new OrderMailerService($plugin))->listLogs($orderId, 20),
            'address' => json_decode((string)$order['shipping_address_json'], true) ?: [],
            'csrfToken' => csrf_token(),
        ]);
    }

    public function action(Request $request, PluginContext $plugin, string $number): Response
    {
        $service = new OrderService($plugin);
        $order = $service->getOrderByNumber($number);
        if ($order === null) {
            return Response::redirect(url('/shopagg-commerce/orders'), 303);
        }

        $action = trim((string)$request->input('action', ''));
        $admin = $plugin->currentAdmin();
        $actorId = (string)($admin['username'] ?? 'admin');
        $orderId = (int)$order['id'];
        $detailUrl = url('/shopagg-commerce/orders/' . rawurlencode($number));

        try {
            match ($action) {
                'confirm_payment' => $service->markPaid($orderId, 'admin', $actorId, trim((string)$request->input('note', '管理员确认线下收款'))),
                'reconcile' => (new PaymentCoordinator($plugin))->reconcileOrder($order),
                'ship' => $service->shipOrder(
                    $orderId,
                    (string)$request->input('carrier', ''),
                    (string)$request->input('tracking_number', ''),
                    (string)$request->input('tracking_url', ''),
                    (string)$request->input('note', ''),
                    $actorId
                ),
                'complete' => $service->transition($orderId, OrderStateMachine::STATUS_COMPLETED, 'admin', $actorId, '管理员标记订单完成'),
                'cancel' => $service->cancelOrExpire($orderId, OrderStateMachine::STATUS_CANCELLED, 'admin', $actorId, trim((string)$request->input('reason', '管理员取消订单'))),
                'refund' => $service->refundOrder(
                    $orderId,
                    trim((string)$request->input('reason', '')),
                    !empty($request->input('restock')),
                    $actorId
                ),
                default => throw new \InvalidArgumentException('未知订单操作'),
            };
            return Response::redirect($detailUrl . '?success=' . rawurlencode('操作已执行'), 303);
        } catch (\Throwable $e) {
            return Response::redirect($detailUrl . '?error=' . rawurlencode($e->getMessage()), 303);
        }
    }

    public function exportCsv(Request $request, PluginContext $plugin): Response
    {
        $status = trim((string)$request->input('status', ''));
        $query = trim((string)$request->input('q', ''));
        $orders = (new OrderService($plugin))->listOrders($status, $query, 2000, 0)['items'];

        return Response::stream(static function () use ($orders): void {
            header('Content-Disposition: attachment; filename="shopagg_orders_' . date('Ymd') . '.csv"');
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fprintf($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Order Number', 'Status', 'Payment Method', 'Currency', 'Total', 'Customer', 'Email', 'Phone', 'Created At'], ',', '"', '\\');
            foreach ($orders as $o) {
                fputcsv($out, [
                    Support::escapeCsvCell($o['order_number']),
                    Support::escapeCsvCell($o['status']),
                    Support::escapeCsvCell($o['payment_method']),
                    Support::escapeCsvCell($o['currency']),
                    number_format(((int)$o['total_minor']) / 100, 2, '.', ''),
                    Support::escapeCsvCell($o['customer_name']),
                    Support::escapeCsvCell($o['customer_email']),
                    Support::escapeCsvCell($o['customer_phone']),
                    Support::escapeCsvCell($o['created_at']),
                ], ',', '"', '\\');
            }
            fclose($out);
        }, 'text/csv; charset=utf-8');
    }
}
