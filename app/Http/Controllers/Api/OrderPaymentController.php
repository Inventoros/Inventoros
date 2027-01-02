<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Models\OrderPayment;
use App\Domains\Sales\Services\OrderPaymentService;
use App\Domains\Sales\Support\PaymentVisibility;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Order\RecordOrderPaymentRequest;
use App\Http\Resources\OrderPaymentResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Payments and refunds against an order. Reads need view_payments, writes
 * record_payments. Balance rules are enforced by OrderPaymentService under
 * the order's row lock and surface as 422 validation errors. A write
 * returns the order's payment position, and a void the voided row, only to
 * a caller whose user and token also hold view_payments.
 *
 * @tags Order Payments
 */
class OrderPaymentController extends Controller
{
    public function __construct(private readonly OrderPaymentService $payments) {}

    /**
     * List an order's payments and refunds, voided ones included.
     */
    public function index(Request $request, Order $order): AnonymousResourceCollection
    {
        $this->ensureOrganization($request, $order);
        app(WarehouseAccessService::class)->authorizeOrder($request->user(), $order->warehouse_id);

        return OrderPaymentResource::collection(
            $order->payments()->with(['user', 'voider'])->orderBy('paid_at')->orderBy('id')->get()
        );
    }

    /**
     * Record a payment. A payment above the balance due is rejected unless
     * `allow_overpayment` is true.
     */
    public function store(RecordOrderPaymentRequest $request, Order $order): JsonResponse
    {
        $this->ensureOrganization($request, $order);

        $payment = $this->payments->record($order, $request->user(), $request->paymentData());

        return $this->created($request, $payment, __('Payment recorded'));
    }

    /**
     * Record a refund. A refund cannot exceed what is currently paid.
     */
    public function refund(RecordOrderPaymentRequest $request, Order $order): JsonResponse
    {
        $this->ensureOrganization($request, $order);

        $refund = $this->payments->refund($order, $request->user(), $request->paymentData());

        return $this->created($request, $refund, __('Refund recorded'));
    }

    /**
     * Void a payment or refund.
     *
     * Voiding a refund that would leave the order paid more than its total
     * fails with 422 unless `allow_overpayment` is true.
     */
    public function void(Request $request, Order $order, OrderPayment $payment): JsonResponse
    {
        $this->ensureOrganization($request, $order);

        if ($payment->order_id !== $order->id) {
            abort(404, __('Payment not found'));
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
            // Void a refund even if the order ends up overpaid.
            'allow_overpayment' => ['sometimes', 'boolean'],
        ]);

        $voided = $this->payments->void($payment, $request->user(), $validated['reason'] ?? null, $request->boolean('allow_overpayment'));

        return response()->json([
            'message' => __('Payment voided'),
            'data' => PaymentVisibility::allows($request->user())
                ? new OrderPaymentResource($voided)
                : ['id' => $voided->id, 'voided_at' => $voided->voided_at?->toIso8601String()],
            'order' => $this->orderSummary($order, $request),
        ]);
    }

    private function created(Request $request, OrderPayment $payment, string $message): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'data' => new OrderPaymentResource($payment),
            'order' => $this->orderSummary($payment->order, $request),
        ], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function orderSummary(Order $order, Request $request): array
    {
        $order = $order->fresh();

        if (! PaymentVisibility::allows($request->user())) {
            return ['id' => $order->id, 'total' => $order->total];
        }

        return [
            'id' => $order->id,
            'total' => $order->total,
            'amount_paid' => $order->amount_paid,
            'balance_due' => $order->balanceDue(),
            'payment_status' => $order->payment_status,
        ];
    }

    private function ensureOrganization(Request $request, Order $order): void
    {
        if ($order->organization_id !== $request->user()->organization_id) {
            abort(404, __('Order not found'));
        }
    }
}
