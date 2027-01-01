<?php

declare(strict_types=1);

namespace App\Domains\Sales\Models;

use App\Domains\Approvals\Services\ApprovalService;
use App\Domains\Approvals\Support\ApprovalSettings;
use App\Domains\Catalog\Models\Product;
use App\Domains\Currency\Support\LineTax;
use App\Domains\Currency\Support\Money;
use App\Domains\Organizations\Models\Concerns\BelongsToOrganization;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Support\OrganizationCalendar;
use App\Domains\Platform\Concerns\LogsActivity;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Platform\Support\SequenceNumber;
use App\Domains\Sales\Enums\DiscountType;
use App\Domains\Sales\Enums\OrderApprovalStatus;
use App\Domains\Sales\Enums\OrderStatus;
use App\Domains\Sales\Enums\PaymentStatus;
use App\Domains\Sales\Models\Customer;
use App\Domains\Stock\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Represents an order in the system.
 *
 * @property int $id
 * @property int $organization_id
 * @property int|null $created_by
 * @property string $order_number
 * @property string|null $invoice_number
 * @property \Illuminate\Support\Carbon|null $invoice_issued_at
 * @property \Illuminate\Support\Carbon|null $invoice_sent_at
 * @property \Illuminate\Support\Carbon|null $invoice_queued_at
 * @property string|null $invoice_sent_to
 * @property string|null $source
 * @property string|null $external_id
 * @property string|null $external_reference
 * @property string|null $customer_name
 * @property string|null $customer_email
 * @property string|null $customer_address
 * @property string $status
 * @property string $approval_status
 * @property int|null $approval_requested_by Who sent the order back for approval by changing its terms
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property string|null $approval_notes
 * @property bool $stock_committed Whether creating the order took its lines out of stock (false for historical imports)
 * @property string $subtotal
 * @property DiscountType|null $discount_type
 * @property string|null $discount_value
 * @property string $discount_amount Total discount: line discounts + order-level discount
 * @property string $tax
 * @property string $shipping
 * @property string $total
 * @property string $amount_paid Net of non-voided payments minus refunds
 * @property PaymentStatus $payment_status
 * @property string|null $currency
 * @property Carbon|null $order_date
 * @property Carbon|null $shipped_at
 * @property Carbon|null $delivered_at
 * @property Carbon|null $backordered_at
 * @property string|null $notes
 * @property array|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Organization $organization
 * @property-read User|null $creator
 * @property-read User|null $approver
 * @property-read Collection|OrderItem[] $items
 */
class Order extends Model
{
    /** A channel's human-readable reference, separate from core/dedup IDs. */
    public function getChannelOrderNumberAttribute(): ?string
    {
        $value = $this->metadata['channel_order_number'] ?? $this->metadata['shopify']['name'] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    use BelongsToOrganization, HasFactory, LogsActivity, SoftDeletes;

    public const APPROVAL_STATUS_PENDING = 'pending';

    public const APPROVAL_STATUS_APPROVED = 'approved';

    public const APPROVAL_STATUS_REJECTED = 'rejected';

    private const ORDER_NUMBER_PREFIX = 'ORD-';

    private const ORDER_NUMBER_PAD_LENGTH = 4;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'organization_id',
        'warehouse_id',
        'customer_id',
        'created_by',
        'order_number',
        'invoice_number',
        'invoice_issued_at',
        'invoice_sent_at',
        'invoice_sent_to',
        'invoice_queued_at',
        'source',
        'external_id',
        'external_reference',
        'customer_name',
        'customer_email',
        'customer_address',
        'status',
        'approval_status',
        'approval_requested_by',
        'approved_by',
        'approved_at',
        'approval_notes',
        'subtotal',
        'discount_type',
        'discount_value',
        'discount_amount',
        'tax',
        'shipping',
        'total',
        'amount_paid',
        'payment_status',
        'currency',
        'order_date',
        'shipped_at',
        'delivered_at',
        'backordered_at',
        'notes',
        'metadata',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'approval_status' => OrderApprovalStatus::class,
            'stock_committed' => 'boolean',
            'subtotal' => 'decimal:2',
            'discount_type' => DiscountType::class,
            'discount_value' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'tax' => 'decimal:2',
            'shipping' => 'decimal:2',
            'total' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'payment_status' => PaymentStatus::class,
            'order_date' => 'datetime',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'backordered_at' => 'datetime',
            'approved_at' => 'datetime',
            'invoice_issued_at' => 'datetime',
            'invoice_sent_at' => 'datetime',
            'invoice_queued_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    /**
     * Get the organization that owns the order.
     *
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * Get the user who created the order.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Get the user who approved/rejected the order.
     *
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * Get the user who sent the order back for approval.
     *
     * @return BelongsTo<User, $this>
     */
    public function approvalRequester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approval_requested_by');
    }

    /**
     * Get the items for the order.
     *
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        // By id on every surface that lists lines: without an ORDER BY the
        // database may return them in any order.
        return $this->hasMany(OrderItem::class)->orderBy('order_items.id');
    }

    /**
     * Payments and refunds recorded against the order, voided ones included.
     *
     * @return HasMany<OrderPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(OrderPayment::class);
    }

    /**
     * Recompute amount_paid and payment_status from the non-voided payment
     * rows (without saving). Summed in PHP with Money rather than SQL SUM,
     * which returns a float on some drivers and would drift.
     *
     * Callers that write must hold the order's row lock, so a concurrent
     * payment cannot slip in between the sum and the save.
     */
    public function syncPaymentState(): void
    {
        // An order from before payment tracking stays untracked until the
        // first payment row (voided or not) is recorded against it.
        if ($this->payment_status === PaymentStatus::UNTRACKED
            && ! $this->payments()->withoutGlobalScopes()->exists()) {
            $this->amount_paid = '0.00';

            return;
        }

        $paid = '0.00';
        $refunded = '0.00';

        foreach ($this->payments()->withoutGlobalScopes()->active()->get(['type', 'amount']) as $payment) {
            if ($payment->isRefund()) {
                $refunded = Money::add($refunded, $payment->amount);
            } else {
                $paid = Money::add($paid, $payment->amount);
            }
        }

        $this->amount_paid = Money::subtract($paid, $refunded);
        $this->payment_status = PaymentStatus::derive(Money::of($this->total), $this->amount_paid, $refunded);
    }

    /**
     * What the customer still owes: total minus what has been paid, never
     * below zero (an overpaid order owes nothing; its status says overpaid).
     * An untracked order (from before payment tracking) owes nothing either:
     * nothing is known about its payment, so it is never reported as owed.
     */
    public function balanceDue(): string
    {
        if (! $this->isPaymentTracked()) {
            return '0.00';
        }

        return $this->unpaidAmount();
    }

    /**
     * Total minus what has been paid, never below zero, whether or not the
     * order's payments are tracked. What a first payment is checked against.
     */
    public function unpaidAmount(): string
    {
        return Money::max(Money::subtract($this->total, $this->amount_paid ?? '0'), 0);
    }

    /**
     * False for an order that predates payment tracking and has had no
     * payment recorded since.
     */
    public function isPaymentTracked(): bool
    {
        return $this->payment_status !== PaymentStatus::UNTRACKED;
    }

    /**
     * The sum of the line discounts. The order-level discount is the rest of
     * discount_amount.
     */
    public function lineDiscountTotal(): string
    {
        return Money::add(...$this->items->pluck('discount_amount')->all());
    }

    /**
     * The order-level discount alone (discount_amount minus the line
     * discounts).
     */
    public function orderDiscountAmount(): string
    {
        return Money::subtract($this->discount_amount, $this->lineDiscountTotal());
    }

    /**
     * Whether any line was taxed by rate (rather than by an entered amount).
     */
    public function hasLineTaxRates(): bool
    {
        return $this->items->contains(fn (OrderItem $item) => $item->tax_rate !== null);
    }

    /**
     * The order's tax per rate: taxable amount and tax for each rate its
     * lines were taxed at (highest first), then one entry with a null rate
     * for any tax entered as an amount (on lines, or for the whole order).
     * Empty when the order has no tax.
     *
     * @return array<int, array{rate: string|null, taxable: string, tax: string}>
     */
    public function taxBreakdown(): array
    {
        $lines = $this->items->sortBy('id')->mapWithKeys(fn (OrderItem $item) => [$item->id => [
            'net' => Money::subtract($item->subtotal, $item->discount_amount),
            'tax_rate' => $item->tax_rate,
            'tax' => $item->tax,
        ]])->all();

        $computed = LineTax::compute($lines, $this->orderDiscountAmount());
        // Report the stored line taxes: they are what the order charged.
        foreach ($this->items as $item) {
            $computed[$item->id]['tax'] = Money::of($item->tax);
        }

        $summary = LineTax::summarize($computed);
        $ratedTaxable = Money::add(...array_column($summary, 'taxable'));
        $otherTax = Money::max(Money::subtract($this->tax, Money::add(...array_column($summary, 'tax'))), 0);

        if (! Money::isZero($otherTax)) {
            $summary[] = [
                'rate' => null,
                'taxable' => Money::max(Money::subtract($this->subtotal, $this->discount_amount, $ratedTaxable), 0),
                'tax' => $otherTax,
            ];
        }

        return $summary;
    }

    /**
     * Get the return orders for this order.
     *
     * @return HasMany<ReturnOrder, $this>
     */
    public function returnOrders(): HasMany
    {
        return $this->hasMany(ReturnOrder::class);
    }

    /**
     * Get the shipments sent for this order.
     *
     * @return HasMany<\App\Domains\Fulfillment\Models\Shipment, $this>
     */
    public function shipments(): HasMany
    {
        return $this->hasMany(\App\Domains\Fulfillment\Models\Shipment::class);
    }

    /**
     * Scope a query to only include orders from a specific organization.
     *
     * @param  Builder<static>  $query
     * @param  int  $organizationId
     * @return Builder<static>
     */
    public function scopeForOrganization($query, $organizationId)
    {
        return $query->where('organization_id', $organizationId);
    }

    /**
     * Scope a query to filter by status.
     *
     * @param  Builder<static>  $query
     * @param  string  $status
     * @return Builder<static>
     */
    public function scopeByStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    /**
     * Scope a query to filter by source.
     *
     * @param  Builder<static>  $query
     * @param  string  $source
     * @return Builder<static>
     */
    public function scopeBySource($query, $source)
    {
        return $query->where('source', $source);
    }

    /**
     * Backstop for every surface (web, REST, GraphQL, MCP, imports, plugins):
     * an order waiting for approval never saves as shipped or delivered.
     * Surfaces check approvalBlocks() first to return their own error shape.
     */
    protected static function booted(): void
    {
        static::saving(function (Order $order) {
            if ($order->exists && $order->isDirty('status')) {
                $from = OrderStatus::tryFrom((string) $order->getRawOriginal('status'));
                // The one sanctioned step back: OrderService::revertMistakenShipment().
                $error = $order->mistakenShipmentRevertPermitted && $from === OrderStatus::SHIPPED && $order->status === OrderStatus::PROCESSING
                    ? null
                    : self::statusTransitionError($from, $order->status);

                if ($error !== null) {
                    throw new InvalidStateException($error, 'invalid_state_transition');
                }
            }

            // Before the approval check below, so terms changed in the same
            // save as a ship/deliver are held for approval too.
            if ($order->exists && $order->isDirty(self::APPROVED_TERMS)) {
                $order->requireReapprovalIfDecided();
            }

            if ($order->isDirty('status') && $order->approvalBlocks($order->status)) {
                throw new InvalidStateException(self::APPROVAL_PENDING_MESSAGE, 'approval_pending');
            }

            // Ship-together: an order with outstanding backorders never saves
            // as shipped or delivered, whichever surface moves it (the web and
            // REST order edits set the status directly, not through
            // OrderService::transitionStatus()).
            if ($order->isDirty('status') && $order->backordered_at !== null
                && in_array($order->status, [OrderStatus::SHIPPED, OrderStatus::DELIVERED], true)) {
                throw new InvalidStateException(self::BACKORDER_HOLD_MESSAGE, 'invalid_state_transition');
            }

            // Street date: an order holding a preorder product never saves as
            // shipped or delivered before that product's release date.
            if ($order->exists && $order->isDirty('status')
                && in_array($order->status, [OrderStatus::SHIPPED, OrderStatus::DELIVERED], true)
                && $order->awaitingReleaseUntil() !== null) {
                throw new InvalidStateException(self::PREORDER_HOLD_MESSAGE, 'invalid_state_transition');
            }
        });

        static::updated(function (Order $order) {
            if (! $order->reapprovalRequested) {
                return;
            }

            $order->reapprovalRequested = false;
            $editor = $order->approval_requested_by !== null
                ? User::query()->find($order->approval_requested_by)
                : null;

            DB::afterCommit(fn () => app(ApprovalService::class)->requestOrderReapproval($order, $editor));
        });

        static::saved(function (Order $order) {
            $order->mistakenShipmentRevertPermitted = false;
        });
    }

    /**
     * Fields that change what an approval decision covered: who the order is
     * for and what it costs. Line changes are caught by
     * OrderService::replaceItems(), which also calls
     * requireReapprovalIfDecided().
     *
     * @var array<int, string>
     */
    public const APPROVED_TERMS = [
        'customer_id', 'customer_name', 'customer_email', 'customer_address',
        'subtotal', 'discount_type', 'discount_value', 'discount_amount',
        'tax', 'shipping', 'total', 'currency',
    ];

    /** Set when this save sent a decided order back for approval. */
    private bool $reapprovalRequested = false;

    /**
     * Send an approved (or rejected) order back to pending approval because
     * its terms are changing, the way an approved purchase order goes back
     * for approval. Sets the attributes without saving; the caller's save
     * persists them and notifies the approvers once committed.
     *
     * Only while approval is required by the organization and the order is
     * still open with no shipment under way: a cancelled order cannot ship,
     * and once a shipment exists (pending, label bought, or partly sent) or
     * its goods have left, holding the order would make the next carrier
     * update fail when it moves the order to shipped or delivered.
     *
     * $editor (default: the signed-in user) is recorded as the requester of
     * the new decision, so they cannot approve or reject it themselves (see
     * OrderApprovalGate).
     */
    public function requireReapprovalIfDecided(?User $editor = null): bool
    {
        if (! $this->exists || $this->isDirty('approval_status')) {
            return false;
        }

        $decision = OrderApprovalStatus::tryFrom((string) $this->getRawOriginal('approval_status'));
        if (! in_array($decision, [OrderApprovalStatus::APPROVED, OrderApprovalStatus::REJECTED], true)) {
            return false;
        }

        $status = OrderStatus::tryFrom((string) $this->getRawOriginal('status'));
        if (! in_array($status, [OrderStatus::PENDING, OrderStatus::PROCESSING], true)
            || $this->getRawOriginal('shipped_at') !== null) {
            return false;
        }

        $hasShipment = \App\Domains\Fulfillment\Models\Shipment::withoutGlobalScopes()
            ->where('order_id', $this->getKey())
            ->active()
            ->exists();
        if ($hasShipment) {
            return false;
        }

        if (! ApprovalSettings::forOrganization((int) $this->organization_id)->ordersEnabled) {
            return false;
        }

        $editor ??= auth()->user() instanceof User ? auth()->user() : null;

        $this->approval_status = OrderApprovalStatus::PENDING;
        $this->approval_requested_by = $editor?->id;
        $this->approved_by = null;
        $this->approved_at = null;
        $this->approval_notes = null;
        $this->reapprovalRequested = true;

        return true;
    }

    /**
     * Why an order may not move from $from to $to, or null when it may.
     *
     * Status only moves forward. A cancelled order already gave its stock
     * back, so reviving it would oversell. Goods of a shipped order have left
     * the warehouse: it can only be delivered, and a delivered order is
     * final (goods coming back go through a return). Moving either back to
     * pending/processing would let cancel, delete or a line edit restock
     * goods that are no longer here. Enforced for every surface by the
     * saving hook above; surfaces check it first for their own error shape.
     */
    public static function statusTransitionError(OrderStatus|string|null $from, OrderStatus|string|null $to): ?string
    {
        $from = $from instanceof OrderStatus ? $from : OrderStatus::tryFrom((string) $from);
        $to = $to instanceof OrderStatus ? $to : OrderStatus::tryFrom((string) $to);

        if ($from === null || $to === null || $from === $to) {
            return null;
        }

        return match ($from) {
            OrderStatus::CANCELLED => 'A cancelled order cannot be reactivated. Create a new order instead.',
            OrderStatus::DELIVERED => 'A delivered order\'s status cannot be changed. Record a return for goods that come back.',
            OrderStatus::SHIPPED => $to === OrderStatus::DELIVERED
                ? null
                : 'A shipped order can only be marked delivered. Record a return for goods that come back.',
            default => null,
        };
    }

    /** Set by OrderService::revertMistakenShipment() for its one save. */
    private bool $mistakenShipmentRevertPermitted = false;

    /**
     * Let this instance's next save move it from shipped back to processing.
     * Only OrderService::revertMistakenShipment() calls this, after checking
     * the actor is an admin and nothing actually left or came back.
     *
     * @internal
     */
    public function permitMistakenShipmentRevert(): void
    {
        $this->mistakenShipmentRevertPermitted = true;
    }

    /**
     * Why this order may not move to $status, or null when it may.
     */
    public function transitionErrorTo(OrderStatus|string|null $status): ?string
    {
        return self::statusTransitionError($this->status, $status);
    }

    /**
     * Whether any of this order's goods are recorded as having left the
     * warehouse: shipped or delivered, or stamped shipped_at (a row moved
     * back to pending/processing before transitions were enforced).
     */
    public function hasShippedGoods(): bool
    {
        return $this->shipped_at !== null
            || in_array($this->status, [OrderStatus::SHIPPED, OrderStatus::DELIVERED], true);
    }

    /**
     * The latest release date among this order's preorder products (those
     * whose release date is still in the future), or null when nothing in the
     * order is a preorder. The order cannot ship before this date. Uses the
     * loaded items and products when present, else a query.
     */
    public function awaitingReleaseUntil(): ?Carbon
    {
        if ($this->relationLoaded('items')
            && $this->items->every(fn (OrderItem $item) => $item->relationLoaded('product'))) {
            $date = $this->items
                ->map(fn (OrderItem $item) => $item->product)
                ->filter(fn (?Product $product) => $product?->isPreorder())
                ->map(fn (Product $product) => $product->release_date)
                ->max();

            return $date !== null ? Carbon::parse($date)->startOfDay() : null;
        }

        // Deleted products are skipped, matching the loaded-relation path.
        $date = Product::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('id', OrderItem::withoutGlobalScopes()->where('order_id', $this->getKey())->select('product_id'))
            ->whereDate('release_date', '>', OrganizationCalendar::today($this->organization)->toDateString())
            ->max('release_date');

        return $date !== null ? Carbon::parse($date)->startOfDay() : null;
    }

    /**
     * Whether any line still has units on backorder. This is the authoritative
     * test; the backordered_at timestamp is a denormalisation the order service
     * keeps in step with it. Uses the loaded items when present, else a query.
     */
    public function hasOutstandingBackorder(): bool
    {
        if ($this->relationLoaded('items')) {
            return $this->items->contains(fn (OrderItem $item) => (int) $item->quantity_backordered > 0);
        }

        return $this->items()->where('quantity_backordered', '>', 0)->exists();
    }

    /**
     * Scope a query to filter by approval status.
     *
     * @param  Builder<static>  $query
     * @param  string  $status
     * @return Builder<static>
     */
    public function scopeByApprovalStatus($query, $status)
    {
        return $query->where('approval_status', $status);
    }

    /**
     * Scope a query to only include orders pending approval.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeNeedsApproval($query)
    {
        return $query->where('approval_status', 'pending')
            ->where('status', '!=', OrderStatus::CANCELLED->value);
    }

    /**
     * Whether the latest invoice email is still waiting in the queue: queued
     * and not delivered since (invoice_sent_at is stamped on delivery).
     */
    public function invoiceEmailIsQueued(): bool
    {
        return $this->invoice_queued_at !== null
            && ($this->invoice_sent_at === null || $this->invoice_sent_at->lessThan($this->invoice_queued_at));
    }

    /**
     * Check if the order is waiting for an approval decision. A cancelled
     * order is not: cancelling already released its stock, so approving or
     * rejecting it afterwards has nothing left to decide (and a reject would
     * restock it a second time).
     */
    public function isPendingApproval(): bool
    {
        return $this->approval_status === OrderApprovalStatus::PENDING
            && $this->status !== OrderStatus::CANCELLED;
    }

    /**
     * Statuses an order cannot reach while it waits for approval: the goods
     * would leave before anyone approved the sale. Processing is allowed.
     */
    public const STATUSES_BLOCKED_BY_APPROVAL = [OrderStatus::SHIPPED, OrderStatus::DELIVERED];

    public const APPROVAL_PENDING_MESSAGE = 'This order is waiting for approval. Approve it before shipping or delivering it.';

    public const BACKORDER_HOLD_MESSAGE = 'This order has items on backorder and cannot ship until all stock arrives.';

    public const PREORDER_HOLD_MESSAGE = 'This order has preorder items and cannot ship before their release date.';

    /**
     * Whether moving this order to $status is blocked because it is still
     * waiting for an approval decision.
     */
    public function approvalBlocks(OrderStatus|string|null $status): bool
    {
        if ($status === null || ! $this->isPendingApproval()) {
            return false;
        }

        $status = $status instanceof OrderStatus ? $status : OrderStatus::tryFrom($status);

        return in_array($status, self::STATUSES_BLOCKED_BY_APPROVAL, true);
    }

    /**
     * Check if the order is approved.
     */
    public function isApproved(): bool
    {
        return $this->approval_status === OrderApprovalStatus::APPROVED;
    }

    /**
     * Check if the order is rejected.
     */
    public function isRejected(): bool
    {
        return $this->approval_status === OrderApprovalStatus::REJECTED;
    }

    /**
     * Generate a unique order number scoped by organization.
     */
    public static function generateOrderNumber(?int $organizationId = null): string
    {
        // The organization's day, the one its order_date defaults to.
        $day = OrganizationCalendar::today($organizationId !== null ? Organization::query()->withoutGlobalScopes()->find($organizationId) : null);

        return SequenceNumber::next(static::class, 'order_number', 'ORD-'.$day->format('Ymd').'-', $organizationId);
    }
}
