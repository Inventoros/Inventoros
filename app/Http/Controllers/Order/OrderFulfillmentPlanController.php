<?php

declare(strict_types=1);

namespace App\Http\Controllers\Order;

use App\Domains\Sales\Services\OrderFulfillmentPlanner;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Read-only warehouse comparison for an order that has not been saved (web and REST). */
class OrderFulfillmentPlanController extends Controller
{
    public function __invoke(Request $request, OrderFulfillmentPlanner $planner): JsonResponse
    {
        $data = $request->validate(OrderFulfillmentPlanner::rules());

        return response()->json($planner->plan($request->user(), $data['items']));
    }
}
