<?php

namespace App\Http\Middleware;

use App\Models\Order;
use App\Models\OrderItem;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class DenyPosOrderMutation
{
    public function handle(Request $request, Closure $next): Response
    {
        $routeValue = $request->route('order') ?? $request->route('orderId') ?? $request->route('id');
        $isPosOrder = $routeValue instanceof Order
            ? $routeValue->sales_channel === 'pos'
            : (is_numeric($routeValue) && DB::table('orders')->where('id', (int) $routeValue)->value('sales_channel') === 'pos');

        if ($isPosOrder) {
            $orderItem = $request->route('orderItem');
            $isAuthorizedServiceExecution = $orderItem instanceof OrderItem
                && $routeValue instanceof Order
                && (int) $orderItem->order_id === (int) $routeValue->id
                && $orderItem->isServiceLine()
                && in_array($request->route()?->getActionMethod(), ['startService', 'completeService'], true);

            if ($isAuthorizedServiceExecution) {
                return $next($request);
            }

            return response()->json(['message' => 'Las ventas POS cobradas son inmutables y no admiten esta operación.'], 409);
        }

        return $next($request);
    }
}
