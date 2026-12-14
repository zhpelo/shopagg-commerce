<?php
declare(strict_types=1);

namespace Shopagg\Commerce\Http;

use App\Plugins\Http\Request;
use App\Plugins\Http\Response;
use App\Plugins\PluginContext;
use Shopagg\Commerce\Domain\OrderAccessToken;
use Shopagg\Commerce\Domain\OrderStateMachine;
use Shopagg\Commerce\Domain\Support;
use Shopagg\Commerce\Services\CartService;
use Shopagg\Commerce\Services\CheckoutService;
use Shopagg\Commerce\Services\OrderService;
use Shopagg\Commerce\Services\PaymentCoordinator;

final class StorefrontController
{
    public function cart(Request $request, PluginContext $plugin): string
    {
        $cart = new CartService($plugin);
        $error = (string)$plugin->session()->get('flash_error', '');
        $plugin->session()->set('flash_error', '');

        return $plugin->views()->render('storefront/cart.php', [
            'summary' => $cart->summary(),
            'error' => $error,
            'csrfToken' => csrf_token(),
        ]);
    }

    public function addToCart(Request $request, PluginContext $plugin): Response
    {
        $productId = (int)$request->input('product_id', 0);
        $skuId = (int)$request->input('sku_id', 0);
        $quantity = max(1, (int)$request->input('quantity', 1));
        $buyNow = ((string)$request->input('buy_now', '0')) === '1';

        try {
            (new CartService($plugin))->add($productId, $quantity, ['sku_id' => $skuId]);
            return Response::redirect(url($buyNow ? '/checkout' : '/cart'), 303);
        } catch (\Throwable $e) {
            $plugin->session()->set('flash_error', $e->getMessage());
            return Response::redirect(url('/cart'), 303);
        }
    }

    public function updateCart(Request $request, PluginContext $plugin): Response
    {
        $lineId = trim((string)$request->input('line_id', ''));
        $quantity = (int)$request->input('quantity', 0);
        try {
            (new CartService($plugin))->updateQuantity($lineId, $quantity);
        } catch (\Throwable $e) {
            $plugin->session()->set('flash_error', $e->getMessage());
        }
        return Response::redirect(url('/cart'), 303);
    }

    public function removeCart(Request $request, PluginContext $plugin): Response
    {
        $lineId = trim((string)$request->input('line_id', ''));
        (new CartService($plugin))->remove($lineId);
        return Response::redirect(url('/cart'), 303);
    }

    public function checkoutForm(Request $request, PluginContext $plugin): string
    {
        $cart = new CartService($plugin);
        $summary = $cart->summary();
        $coordinator = new PaymentCoordinator($plugin);
        $error = (string)$plugin->session()->get('flash_error', '');
        $plugin->session()->set('flash_error', '');

        return $plugin->views()->render('storefront/checkout.php', [
            'summary' => $summary,
            'paymentMethods' => $coordinator->availablePaymentMethods(),
            'bankInstructions' => (string)$plugin->settings()->get('bank_transfer_instructions', ''),
            'error' => $error,
            'csrfToken' => csrf_token(),
        ]);
    }

    public function placeOrder(Request $request, PluginContext $plugin): Response
    {
        try {
            $result = (new CheckoutService($plugin))->placeOrder($request->form);
            if (!empty($result['redirect_url'])) {
                return Response::redirect((string)$result['redirect_url'], 303);
            }
            $orderNumber = (string)$result['order']['order_number'];
            $token = (string)$result['access_token'];
            return Response::redirect(url('/orders/' . rawurlencode($orderNumber) . '?token=' . rawurlencode($token)), 303);
        } catch (\Throwable $e) {
            $plugin->session()->set('flash_error', $e->getMessage());
            return Response::redirect(url('/checkout'), 303);
        }
    }

    public function orderLookup(Request $request, PluginContext $plugin): string
    {
        $error = (string)$plugin->session()->get('flash_error', '');
        $plugin->session()->set('flash_error', '');
        return $plugin->views()->render('storefront/order_lookup.php', [
            'error' => $error,
            'csrfToken' => csrf_token(),
        ]);
    }

    public function orderLookupSubmit(Request $request, PluginContext $plugin): Response
    {
        $number = trim((string)$request->input('order_number', ''));
        $email = strtolower(trim((string)$request->input('email', '')));
        $orderService = new OrderService($plugin);
        $order = $orderService->getOrderByNumber($number);

        if ($order === null || strtolower((string)$order['customer_email']) !== $email) {
            $plugin->session()->set('flash_error', 'Order not found. Please check your order number and email.');
            return Response::redirect(url('/order-lookup'), 303);
        }

        $verified = (array)$plugin->session()->get('verified_orders', []);
        $verified[$order['order_number']] = true;
        $plugin->session()->set('verified_orders', $verified);
        return Response::redirect(url('/orders/' . rawurlencode((string)$order['order_number'])), 303);
    }

    public function orderDetail(Request $request, PluginContext $plugin, string $number): string
    {
        $orderService = new OrderService($plugin);
        $order = $orderService->getOrderByNumber($number);
        if ($order === null) {
            return '<section class="sc-page"><div class="sc-card"><h1>Order Not Found</h1><p>We could not locate this order.</p></div></section>';
        }

        $token = trim((string)$request->input('token', ''));
        $grantedTokens = (array)$plugin->session()->get('order_tokens', []);
        $verifiedOrders = (array)$plugin->session()->get('verified_orders', []);
        $isAdmin = $plugin->currentAdmin() !== null;

        $authorized = $isAdmin
            || !empty($verifiedOrders[$order['order_number']])
            || ($token !== '' && OrderAccessToken::verify($token, (string)$order['access_token_hash']))
            || (isset($grantedTokens[$order['order_number']]) && OrderAccessToken::verify((string)$grantedTokens[$order['order_number']], (string)$order['access_token_hash']));

        if (!$authorized) {
            return $plugin->views()->render('storefront/order_lookup.php', [
                'error' => 'Please enter your order number and email to view this order.',
                'prefillNumber' => $number,
                'csrfToken' => csrf_token(),
            ]);
        }

        return $plugin->views()->render('storefront/order_detail.php', [
            'order' => $order,
            'items' => $orderService->getOrderItems((int)$order['id']),
            'shipments' => $orderService->getOrderShipments((int)$order['id']),
            'address' => json_decode((string)$order['shipping_address_json'], true) ?: [],
            'statusLabel' => OrderStateMachine::englishLabel((string)$order['status']),
            'bankInstructions' => (string)$plugin->settings()->get('bank_transfer_instructions', ''),
            'formatMoney' => static fn(int $minor): string => Support::formatMoney($minor, (string)$order['currency']),
        ]);
    }
}
