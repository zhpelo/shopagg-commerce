<?php
declare(strict_types=1);

namespace Shopagg\Commerce\Http;

use App\Plugins\Http\Request;
use App\Plugins\Http\Response;
use App\Plugins\PluginContext;
use Shopagg\Commerce\Services\CartService;

final class CartApiController
{
    public function show(Request $request, PluginContext $plugin): Response
    {
        return Response::json([
            'ok' => true,
            'cart' => (new CartService($plugin))->summary(),
        ]);
    }

    public function add(Request $request, PluginContext $plugin): Response
    {
        $payload = $request->json();
        $productId = (int)($payload['product_id'] ?? $request->input('product_id', 0));
        $skuId = (int)($payload['sku_id'] ?? $request->input('sku_id', 0));
        $quantity = max(1, (int)($payload['quantity'] ?? $request->input('quantity', 1)));

        try {
            $cart = new CartService($plugin);
            $cart->add($productId, $quantity, ['sku_id' => $skuId]);
            return Response::json([
                'ok' => true,
                'message' => 'Added to cart',
                'cart' => $cart->summary(),
            ]);
        } catch (\Throwable $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function update(Request $request, PluginContext $plugin): Response
    {
        $payload = $request->json();
        $lineId = trim((string)($payload['line_id'] ?? $request->input('line_id', '')));
        $quantity = (int)($payload['quantity'] ?? $request->input('quantity', 0));

        try {
            $cart = new CartService($plugin);
            $cart->updateQuantity($lineId, $quantity);
            return Response::json(['ok' => true, 'cart' => $cart->summary()]);
        } catch (\Throwable $e) {
            return Response::json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function remove(Request $request, PluginContext $plugin): Response
    {
        $payload = $request->json();
        $lineId = trim((string)($payload['line_id'] ?? $request->input('line_id', '')));
        $cart = new CartService($plugin);
        $cart->remove($lineId);
        return Response::json(['ok' => true, 'cart' => $cart->summary()]);
    }
}
