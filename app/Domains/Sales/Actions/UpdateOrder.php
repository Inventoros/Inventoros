<?php

declare(strict_types=1);

namespace App\Domains\Sales\Actions;

use App\Domains\Organizations\Models\User;
use App\Domains\Platform\Exceptions\BusinessRuleException;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Sales\Enums\OrderStatus;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Services\OrderService;
use App\Domains\Stock\Services\WarehouseAccessService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Change an order's details, status or order-level discount, without touching
 * its lines. REST and GraphQL both do it through here.
 */
final class UpdateOrder
{
    public function __construct(private readonly OrderService $orders) {}

    /**
     * Only the keys present are changed; a null status means "no change". A
     * discount is replaced when either of its keys is present.
     *
     * One transaction: a refused cancel or status change must not leave the
     * discount or other field changes from the same request saved.
     *
     * @param  array<string, mixed>  $changes
     *
     * @throws InvalidStateException When the order may not move to that status
     * @throws BusinessRuleException When it cannot be cancelled
     * @throws ValidationException When the discount is not valid
     * @throws AuthorizationException When the order's warehouse is not the actor's
     */
    public function handle(Order $order, array $changes): Order
    {
        // The order's warehouse first, as reading it (WarehouseAccessService
        // ::canAccessOrder): a header-only update of an order the actor may
        // not open is refused before anything changes or is returned.
        $actor = auth()->user();
        if ($actor instanceof User) {
            app(WarehouseAccessService::class)->authorizeOrder($actor, $order->warehouse_id);
        }

        $discountChanged = array_key_exists('discount_type', $changes) || array_key_exists('discount_value', $changes);
        $discountType = $changes['discount_type'] ?? null;
        $discountValue = $changes['discount_value'] ?? null;
        unset($changes['discount_type'], $changes['discount_value']);

        if (($changes['status'] ?? null) === null) {
            unset($changes['status']);
        }

        return DB::transaction(function () use ($order, $changes, $discountChanged, $discountType, $discountValue): Order {
            // Lock and re-read the order, so a concurrent cancel or ship
            // cannot be acted on against the copy loaded before the
            // transaction (and undone by it).
            $order = Order::whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            $cancelling = ($changes['status'] ?? null) === OrderStatus::CANCELLED->value
                && $order->status !== OrderStatus::CANCELLED;

            if ($cancelling) {
                $this->assertNotShipped($order);
                // Last, through the one locked path that gives stock back.
                unset($changes['status']);
            } elseif (isset($changes['status'])) {
                $this->assertMayBecome($order, $changes['status']);
                $changes += $this->timestampsFor($order, $changes['status']);
            }

            if ($discountChanged) {
                $order = $this->orders->changeOrderDiscount($order, $discountType, $discountValue);
            }

            if ($changes !== []) {
                // The model refuses backorder and preorder holds.
                $order->update($changes);
            }

            return $cancelling ? $this->orders->cancel($order) : $order;
        });
    }

    /**
     * Status only moves forward (see Order::statusTransitionError()): a
     * cancelled order's stock was already restored, and a shipped or
     * delivered order's goods have left, so neither can be moved back.
     */
    private function assertMayBecome(Order $order, string $status): void
    {
        $error = $order->transitionErrorTo($status);

        if ($error !== null) {
            throw new InvalidStateException($error, 'invalid_state_transition');
        }

        // An order waiting for approval cannot ship or be delivered yet.
        if ($order->approvalBlocks($status)) {
            throw new InvalidStateException(Order::APPROVAL_PENDING_MESSAGE, 'approval_pending');
        }
    }

    /**
     * Restocking goods that already left would lie about what is on hand.
     */
    private function assertNotShipped(Order $order): void
    {
        if (in_array($order->status, [OrderStatus::SHIPPED, OrderStatus::DELIVERED], true)) {
            throw new InvalidStateException(
                "Cannot cancel an order that has already been {$order->status->value}.",
                'invalid_state_transition',
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function timestampsFor(Order $order, string $status): array
    {
        return match (true) {
            $status === OrderStatus::SHIPPED->value && ! $order->shipped_at => ['shipped_at' => now()],
            $status === OrderStatus::DELIVERED->value && ! $order->delivered_at => ['delivered_at' => now()],
            default => [],
        };
    }
}
