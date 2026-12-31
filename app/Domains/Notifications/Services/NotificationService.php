<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Services;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductVariant;
use App\Domains\Notifications\Models\Notification;
use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\OrganizationInvitation;
use App\Domains\Organizations\Models\User;
use App\Domains\Organizations\Services\ActiveOrganization;
use App\Domains\Reporting\Models\DataExport;
use App\Domains\Sales\Enums\OrderApprovalStatus;
use App\Domains\Sales\Enums\OrderStatus;
use App\Domains\Sales\Models\CustomerContact;
use App\Domains\Sales\Models\Order;
use App\Domains\Sales\Models\ReturnOrder;
use App\Domains\Stock\Models\StockAudit;
use App\Domains\Stock\Models\Warehouse;
use App\Domains\Stock\Services\WarehouseAccessService;
use App\Mail\ApprovalEmail;
use App\Mail\LowStockEmail;
use App\Mail\OrderApprovalEmail;
use App\Mail\OrderStatusEmail;
use App\Mail\OrganizationAccessEmail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Service for creating and sending notifications.
 *
 * Handles in-app notifications and email notifications for various
 * events like low stock, order status changes, and approvals.
 */
final class NotificationService
{
    /** @param 'added'|'withdrawn' $kind */
    public static function createOrganizationAccessNotification(User $member, Organization $organization, string $kind): void
    {
        $locale = $member->notification_preferences['preferences']['language'] ?? app()->getLocale();
        $data = ['organization_id' => $organization->id, 'kind' => $kind];
        $message = match ($kind) {
            'added' => __('You now have access to :organization.', ['organization' => $organization->name], $locale),
            'withdrawn' => __('Your access to :organization has been withdrawn.', ['organization' => $organization->name], $locale),
        };

        if ($member->homeOrganizationId() !== null) {
            Notification::create([
                'organization_id' => $member->homeOrganizationId(),
                'user_id' => $member->id,
                'type' => 'organization_access',
                'title' => __('Organization access', [], $locale),
                'message' => $message,
                'data' => $data,
                'action_url' => route('settings.account.index', ['tab' => 'organizations'], absolute: false),
            ]);
        }

        // Access changes are account mail, including for members without a home inbox.
        // A mail failure must not turn the saved change into an error.
        DB::afterCommit(fn () => rescue(fn () => Mail::to($member->email)->locale($locale)->queue(new OrganizationAccessEmail($data, $message))));
    }

    public static function createOrganizationInvitationNotification(User $invitee, OrganizationInvitation $invitation): void
    {
        if ($invitee->homeOrganizationId() === null) {
            return;
        }

        $locale = $invitee->notification_preferences['preferences']['language'] ?? null;
        Notification::create([
            'organization_id' => $invitee->homeOrganizationId(),
            'user_id' => $invitee->id,
            'type' => 'organization_invitation',
            'title' => __('Organization invitation', [], $locale),
            'message' => __('You are invited to join :organization.', ['organization' => $invitation->organization()->value('name')], $locale),
            'data' => ['invitation_id' => $invitation->id, 'organization_id' => $invitation->organization_id],
        ]);
    }

    /**
     * Members of the organization holding $permission there (home users and
     * members added from other organizations), each loaded into it, so
     * permissions, preferences and the mail configuration are that
     * organization's.
     *
     * @return Collection<int, User>
     */
    private static function membersWith(int $organizationId, Permission $permission): Collection
    {
        return app(ActiveOrganization::class)->membersIn($organizationId, $permission);
    }

    /**
     * Members of the organization holding $permission through a role
     * assigned to them THERE (the base role does not count), each loaded
     * into it. Stock and new order alerts go to these, as they always have.
     *
     * @return Collection<int, User>
     */
    private static function membersWithAssignedRole(int $organizationId, Permission $permission): Collection
    {
        return app(ActiveOrganization::class)->membersIn($organizationId)
            ->filter(fn (User $member) => $member->holdsPermissionThroughAssignedRole($permission))
            ->values();
    }

    /**
     * The user working in the organization, or null when they are not (or
     * no longer) a member of it.
     */
    private static function memberIn(int|string|null $userId, int|string|null $organizationId): ?User
    {
        if ($userId === null || $organizationId === null) {
            return null;
        }

        return app(ActiveOrganization::class)->userIn((int) $userId, (int) $organizationId);
    }

    /**
     * Check if user wants to receive a specific notification type.
     *
     * @param  User  $user  The user to check
     * @param  string  $notificationType  The notification type to check
     * @return bool True if user should receive this notification type
     */
    private static function shouldNotifyUser(User $user, string $notificationType): bool
    {
        $preferences = $user->notification_preferences ?? [];

        // Map notification types to preference keys
        $preferenceMap = [
            'low_stock' => 'low_stock_alerts',
            'out_of_stock' => 'low_stock_alerts',
            'order_created' => 'order_notifications',
            'order_status_updated' => 'order_notifications',
            'order_shipped' => 'order_notifications',
            'order_delivered' => 'order_notifications',
            'portal_return_requested' => 'order_notifications',
        ];

        $preferenceKey = $preferenceMap[$notificationType] ?? 'system_notifications';

        // Default to true if preference not set
        return $preferences[$preferenceKey] ?? true;
    }

    /**
     * Send email notification to user.
     *
     * Applies organization email config and respects user preferences.
     * Triggers hooks for customization.
     *
     * @param  User  $user  The user to notify
     * @param  string  $type  The notification type
     * @param  array  $data  Data to pass to the mailable
     */
    private static function sendEmailNotification(User $user, string $type, array $data): void
    {
        // Master email switch. `email_notifications` is the one key both
        // settings pages write (the legacy `email_enabled` key was migrated).
        $preferences = $user->notification_preferences ?? [];
        if (! ($preferences['email_notifications'] ?? true)) {
            return;
        }

        // Check specific email preference
        $emailPreferenceMap = [
            'low_stock' => 'email_low_stock',
            'out_of_stock' => 'email_low_stock',
            'order_created' => 'email_orders',
            'order_status_updated' => 'email_orders',
            'order_approved' => 'email_approvals',
            'order_rejected' => 'email_approvals',
            'approval_requested' => 'email_approvals',
            'approval_approved' => 'email_approvals',
            'approval_rejected' => 'email_approvals',
        ];

        $prefKey = $emailPreferenceMap[$type] ?? null;
        if ($prefKey && ! ($preferences[$prefKey] ?? true)) {
            return;
        }

        // The recipient's organization owns the mail config. Thread it into the
        // mailable data so the mailable can apply it in build() — which runs in
        // the queue WORKER at send time. Applying it here (the web/import
        // process) was doubly wrong: it mutated config in a process that never
        // sends the queued mail (so real emails silently used the default
        // mailer), and it called SettingsService without an org on the queue,
        // throwing "User must be authenticated" and failing the job.
        $data['organization_id'] = $user->organization_id;

        // HOOK: Allow plugins to modify email data
        $data = apply_filters('email_notification_data', $data, $type, $user);

        // HOOK: Allow plugins to prevent sending
        if (! apply_filters('should_send_email', true, $type, $user, $data)) {
            return;
        }

        // Validate email address before sending
        if (empty($user->email) || ! filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        try {
            // HOOK: Allow plugins to provide custom mailable
            $mailableClass = apply_filters('email_mailable_class', null, $type, $data);

            if ($mailableClass) {
                Mail::to($user->email)->queue(new $mailableClass($data));
            } else {
                // Use default email types
                switch ($type) {
                    case 'low_stock':
                    case 'out_of_stock':
                        Mail::to($user->email)->queue(new LowStockEmail($data));
                        break;
                    case 'order_status_updated':
                        Mail::to($user->email)->queue(new OrderStatusEmail($data));
                        break;
                    case 'order_approved':
                    case 'order_rejected':
                        Mail::to($user->email)->queue(new OrderApprovalEmail($data));
                        break;
                    case 'approval_requested':
                    case 'approval_approved':
                    case 'approval_rejected':
                        Mail::to($user->email)->queue(new ApprovalEmail($data));
                        break;
                    default:
                        Log::warning('No email mailable configured for notification type', [
                            'type' => $type,
                            'user_id' => $user->id,
                        ]);

                        return;
                }
            }

            // HOOK: After email sent
            do_action('email_notification_sent', $type, $user, $data);

            // Log success
            EmailLogger::logSent($type, $user, $data);

        } catch (\Exception $e) {
            // HOOK: Email failed
            do_action('email_notification_failed', $type, $user, $data, $e);

            // Log failure
            EmailLogger::logFailed($type, $user, $e);

            Log::error('Failed to send email notification', [
                'user_id' => $user->id,
                'type' => $type,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Create a low stock notification for all users with appropriate permissions.
     *
     * @param  Product  $product  The product with low stock
     */
    public static function createLowStockNotification(Product $product): void
    {
        // Suppress repeat low-stock alerts for the same product within a
        // cooldown window, so a product that stays low doesn't re-alert (and
        // re-email every stock manager) on every subsequent stock adjustment.
        $cooldownKey = "low_stock_alerted:{$product->id}";
        if (Cache::has($cooldownKey)) {
            return;
        }
        Cache::put($cooldownKey, true, now()->addMinutes(
            (int) config('notifications.low_stock_cooldown_minutes', 1440)
        ));

        // On hand: a product sold by variant counts its active variants.
        $onHand = $product->total_stock;

        // Members holding manage_stock through a role assigned there
        $users = self::membersWithAssignedRole((int) $product->organization_id, Permission::MANAGE_STOCK);

        foreach ($users as $user) {
            // Check if user wants low stock alerts
            if (! self::shouldNotifyUser($user, 'low_stock')) {
                continue;
            }

            Notification::create([
                'organization_id' => $product->organization_id,
                'user_id' => $user->id,
                'type' => 'low_stock',
                'title' => 'Low Stock Alert',
                'message' => "Product '{$product->name}' (SKU: {$product->sku}) is running low. Current stock: {$onHand}, Minimum: {$product->min_stock}",
                'data' => [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'sku' => $product->sku,
                    'current_stock' => $onHand,
                    'min_stock' => $product->min_stock,
                ],
                'action_url' => route('products.show', $product->id),
                'priority' => $onHand == 0 ? 'urgent' : 'high',
            ]);

            // Send email notification
            self::sendEmailNotification($user, 'low_stock', [
                'product' => $product,
                'notification_url' => route('products.show', $product->id),
            ]);
        }
    }

    /**
     * Notify stock managers that a variant with its own minimum has fallen to
     * or below it ('low_stock'), or run out ('out_of_stock'). Low-stock alerts
     * share the product alerts' cooldown, per variant. In-app only, like the
     * warehouse alerts: the low-stock email reports the product total.
     */
    public static function createVariantStockNotification(ProductVariant $variant, string $type): void
    {
        if ($type === 'low_stock') {
            $cooldownKey = "low_stock_alerted:variant:{$variant->id}";
            if (Cache::has($cooldownKey)) {
                return;
            }
            Cache::put($cooldownKey, true, now()->addMinutes(
                (int) config('notifications.low_stock_cooldown_minutes', 1440)
            ));
        }

        $product = $variant->product;
        if ($product === null) {
            return;
        }

        $label = "{$product->name} ({$variant->title})";
        $sku = $variant->sku ?: $product->sku;

        $users = self::membersWithAssignedRole((int) $product->organization_id, Permission::MANAGE_STOCK);

        foreach ($users as $user) {
            if (! self::shouldNotifyUser($user, $type)) {
                continue;
            }

            Notification::create([
                'organization_id' => $product->organization_id,
                'user_id' => $user->id,
                'type' => $type,
                'title' => $type === 'out_of_stock' ? 'Out of Stock Alert' : 'Low Stock Alert',
                'message' => $type === 'out_of_stock'
                    ? "Variant '{$label}' (SKU: {$sku}) is now out of stock!"
                    : "Variant '{$label}' (SKU: {$sku}) is running low. Current stock: {$variant->stock}, Minimum: {$variant->min_stock}",
                'data' => [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'variant_id' => $variant->id,
                    'variant_title' => $variant->title,
                    'sku' => $sku,
                    'current_stock' => (int) $variant->stock,
                    'min_stock' => (int) $variant->min_stock,
                ],
                'action_url' => route('products.show', $product->id),
                'priority' => $type === 'out_of_stock' || (int) $variant->stock === 0 ? 'urgent' : 'high',
            ]);
        }
    }

    /**
     * Notify stock managers that a product has fallen to or below its minimum
     * in one warehouse (per-warehouse thresholds). Only users who can access
     * that warehouse are notified; in-app only, since the low-stock email
     * reports the product total.
     */
    public static function createWarehouseLowStockNotification(Product $product, Warehouse $warehouse, int $onHand, int $minimum): void
    {
        $cooldownKey = "warehouse_low_stock_alerted:{$product->id}:{$warehouse->id}";
        if (Cache::has($cooldownKey)) {
            return;
        }
        Cache::put($cooldownKey, true, now()->addMinutes(
            (int) config('notifications.low_stock_cooldown_minutes', 1440)
        ));

        $access = app(WarehouseAccessService::class);

        $users = self::membersWithAssignedRole((int) $product->organization_id, Permission::MANAGE_STOCK);

        foreach ($users as $user) {
            if (! self::shouldNotifyUser($user, 'low_stock') || ! $access->canAccessWarehouse($user, $warehouse->id)) {
                continue;
            }

            Notification::create([
                'organization_id' => $product->organization_id,
                'user_id' => $user->id,
                'type' => 'warehouse_low_stock',
                'title' => 'Low Stock in '.$warehouse->name,
                'message' => "Product '{$product->name}' (SKU: {$product->sku}) is running low in {$warehouse->name}. On hand there: {$onHand}, Minimum: {$minimum}",
                'data' => [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'sku' => $product->sku,
                    'warehouse_id' => $warehouse->id,
                    'warehouse_name' => $warehouse->name,
                    'on_hand' => $onHand,
                    'min_stock' => $minimum,
                ],
                'action_url' => route('products.show', $product->id),
                'priority' => $onHand <= 0 ? 'urgent' : 'high',
            ]);
        }
    }

    /**
     * Create an out of stock notification.
     *
     * @param  Product  $product  The product that is out of stock
     */
    public static function createOutOfStockNotification(Product $product): void
    {
        // Members holding manage_stock through a role assigned there
        $users = self::membersWithAssignedRole((int) $product->organization_id, Permission::MANAGE_STOCK);

        foreach ($users as $user) {
            // Check if user wants low stock alerts
            if (! self::shouldNotifyUser($user, 'out_of_stock')) {
                continue;
            }

            Notification::create([
                'organization_id' => $product->organization_id,
                'user_id' => $user->id,
                'type' => 'out_of_stock',
                'title' => 'Out of Stock Alert',
                'message' => "Product '{$product->name}' (SKU: {$product->sku}) is now out of stock!",
                'data' => [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'sku' => $product->sku,
                ],
                'action_url' => route('products.show', $product->id),
                'priority' => 'urgent',
            ]);

            // Send email notification
            self::sendEmailNotification($user, 'out_of_stock', [
                'product' => $product,
                'notification_url' => route('products.show', $product->id),
            ]);
        }
    }

    /**
     * Create an order created notification.
     *
     * Notifies all users with view_orders permission except the creator.
     *
     * @param  Order  $order  The newly created order
     */
    public static function createOrderCreatedNotification(Order $order): void
    {
        // Members holding view_orders through a role assigned there, except
        // the creator, who may see the order: the alert names its customer
        // and total, so a warehouse-restricted user only hears of orders in
        // their warehouses and orders with none (the orders list's rule).
        $access = app(WarehouseAccessService::class);
        $users = self::membersWithAssignedRole((int) $order->organization_id, Permission::VIEW_ORDERS)
            ->reject(fn (User $user) => (int) $user->id === (int) $order->created_by)
            ->filter(fn (User $user) => $access->canAccessOrder($user, $order->warehouse_id));

        $creatorName = $order->creator ? $order->creator->name : 'Unknown';

        foreach ($users as $user) {
            // Check if user wants order notifications
            if (! self::shouldNotifyUser($user, 'order_created')) {
                continue;
            }

            Notification::create([
                'organization_id' => $order->organization_id,
                'user_id' => $user->id,
                'type' => 'order_created',
                'title' => 'New Order Created',
                'message' => "Order #{$order->order_number} has been created by {$creatorName}",
                'data' => [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'customer_name' => $order->customer_name,
                    'total' => $order->total,
                ],
                'action_url' => route('orders.show', $order->id),
                'priority' => 'normal',
            ]);
        }
    }

    /**
     * Create an order status updated notification.
     *
     * Notifies the order creator of status changes.
     *
     * @param  Order  $order  The order with updated status
     * @param  string  $oldStatus  The previous status
     */
    public static function createOrderStatusNotification(Order $order, OrderStatus|string $oldStatus): void
    {
        // Get the user to check preferences
        $user = self::memberIn($order->created_by, $order->organization_id);
        if (! $user || ! self::shouldNotifyUser($user, 'order_status_updated')) {
            return;
        }

        $oldStatusValue = $oldStatus instanceof OrderStatus ? $oldStatus->value : $oldStatus;
        $newStatusValue = $order->status->value;

        // Notify the order creator
        Notification::create([
            'organization_id' => $order->organization_id,
            'user_id' => $order->created_by,
            'type' => 'order_status_updated',
            'title' => 'Order Status Updated',
            'message' => "Order #{$order->order_number} status changed from {$oldStatusValue} to {$newStatusValue}",
            'data' => [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'old_status' => $oldStatusValue,
                'new_status' => $newStatusValue,
            ],
            'action_url' => route('orders.show', $order->id),
            'priority' => $order->status === OrderStatus::CANCELLED ? 'high' : 'normal',
        ]);

        // Send email notification
        self::sendEmailNotification($user, 'order_status_updated', [
            'order' => $order,
            'old_status' => $oldStatus,
            'notification_url' => route('orders.show', $order->id),
        ]);
    }

    /**
     * Create an order shipped notification.
     *
     * @param  Order  $order  The shipped order
     */
    public static function createOrderShippedNotification(Order $order): void
    {
        // Get the user to check preferences
        $user = self::memberIn($order->created_by, $order->organization_id);
        if (! $user || ! self::shouldNotifyUser($user, 'order_shipped')) {
            return;
        }

        // Notify the order creator
        Notification::create([
            'organization_id' => $order->organization_id,
            'user_id' => $order->created_by,
            'type' => 'order_shipped',
            'title' => 'Order Shipped',
            'message' => "Order #{$order->order_number} has been shipped to {$order->customer_name}",
            'data' => [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'customer_name' => $order->customer_name,
            ],
            'action_url' => route('orders.show', $order->id),
            'priority' => 'normal',
        ]);
    }

    /**
     * Create an order delivered notification.
     *
     * @param  Order  $order  The delivered order
     */
    public static function createOrderDeliveredNotification(Order $order): void
    {
        // Get the user to check preferences
        $user = self::memberIn($order->created_by, $order->organization_id);
        if (! $user || ! self::shouldNotifyUser($user, 'order_delivered')) {
            return;
        }

        // Notify the order creator
        Notification::create([
            'organization_id' => $order->organization_id,
            'user_id' => $order->created_by,
            'type' => 'order_delivered',
            'title' => 'Order Delivered',
            'message' => "Order #{$order->order_number} has been delivered successfully",
            'data' => [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
            ],
            'action_url' => route('orders.show', $order->id),
            'priority' => 'normal',
        ]);
    }

    /**
     * Create an order approval notification.
     *
     * Notifies the order creator when order is approved or rejected.
     *
     * @param  Order  $order  The order with updated approval status
     */
    public static function createOrderApprovalNotification(Order $order): void
    {
        // Get the user to check preferences
        $user = self::memberIn($order->created_by, $order->organization_id);
        if (! $user) {
            return;
        }

        $status = $order->approval_status instanceof OrderApprovalStatus
            ? $order->approval_status->value
            : $order->approval_status;
        $approverName = $order->approver ? $order->approver->name : 'Unknown';

        // Notify the order creator
        Notification::create([
            'organization_id' => $order->organization_id,
            'user_id' => $order->created_by,
            'type' => 'order_'.$status,
            'title' => 'Order '.ucfirst($status),
            'message' => "Order #{$order->order_number} has been {$status} by {$approverName}",
            'data' => [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $status,
                'notes' => $order->approval_notes,
                'approver' => $approverName,
            ],
            'action_url' => route('orders.show', $order->id),
            'priority' => $status === 'rejected' ? 'high' : 'normal',
        ]);

        // Send email notification
        self::sendEmailNotification($user, 'order_'.$status, [
            'order' => $order,
            'notification_url' => route('orders.show', $order->id),
        ]);
    }

    /**
     * Tell each approver that a request is waiting for their decision.
     *
     * @param  array<string, mixed>  $item  a request description from ApprovalService::describe()
     * @param  Collection<int, User>  $approvers
     */
    public static function createApprovalRequestedNotifications(array $item, Collection $approvers, ?User $requester): void
    {
        $url = route('approvals.index');
        // No requester: an automated change (see ApprovalService::requestOrderReapproval()).
        $requesterName = $requester?->name ?? 'The system';
        // A scan station move booked at once (review-after mode) is reviewed,
        // not approved.
        $review = ($item['kind'] ?? 'approval') === 'review';

        foreach ($approvers as $user) {
            if (! self::shouldNotifyUser($user, 'approval_requested')) {
                continue;
            }

            Notification::create([
                'organization_id' => $user->organization_id,
                'user_id' => $user->id,
                'type' => 'approval_requested',
                'title' => $review ? 'Review Needed' : 'Approval Needed',
                'message' => $review
                    ? "{$requesterName} booked {$item['title']} at the scan station. Review it."
                    : "{$requesterName} asked for approval of {$item['title']}.",
                'data' => [
                    'approval_type' => $item['type'],
                    'approval_id' => $item['id'],
                    'reference' => $item['reference'],
                    'requested_by' => $requesterName,
                    'kind' => $item['kind'] ?? 'approval',
                ],
                'action_url' => $url,
                'priority' => 'high',
            ]);

            self::sendEmailNotification($user, 'approval_requested', [
                'kind' => 'requested',
                'item' => $item,
                'actor' => $requesterName,
                'notes' => null,
                'notification_url' => $url,
            ]);
        }
    }

    /**
     * Tell the requester their request was approved or rejected.
     *
     * @param  array<string, mixed>  $item  a request description from ApprovalService::describe()
     * @param  bool  $completed  the approval also completed it (a scan station move)
     */
    public static function createApprovalDecisionNotification(array $item, User $requester, User $approver, string $status, ?string $notes, bool $completed = false): void
    {
        if (! self::shouldNotifyUser($requester, 'approval_'.$status)) {
            return;
        }

        $url = $item['url'] ?? route('approvals.index');
        // A reviewed scan station move: approving it acknowledged it, and
        // rejecting it moved the goods back with a second transfer.
        $review = ($item['kind'] ?? 'approval') === 'review';
        $reversal = $item['reversal_transfer'] ?? null;

        Notification::create([
            'organization_id' => $requester->organization_id,
            'user_id' => $requester->id,
            'type' => 'approval_'.$status,
            'title' => match (true) {
                $review && $status === 'approved' => 'Review Acknowledged',
                $review => 'Review Rejected and Reversed',
                default => 'Request '.ucfirst($status),
            },
            'message' => match (true) {
                $review && $status === 'approved' => ucfirst($item['title'])." was acknowledged by {$approver->name}",
                $review && $reversal !== null => ucfirst($item['title'])." was rejected by {$approver->name} and reversed by transfer {$reversal}",
                default => ucfirst($item['title'])." was {$status}".($completed ? ' and completed' : '')." by {$approver->name}",
            }.($notes ? ": {$notes}" : '.'),
            'data' => [
                'approval_type' => $item['type'],
                'approval_id' => $item['id'],
                'reference' => $item['reference'],
                'status' => $status,
                'completed' => $completed,
                'notes' => $notes,
                'approver' => $approver->name,
                'kind' => $item['kind'] ?? 'approval',
                'reversal_transfer' => $reversal,
            ],
            'action_url' => $url,
            'priority' => $status === 'rejected' ? 'high' : 'normal',
        ]);

        self::sendEmailNotification($requester, 'approval_'.$status, [
            'kind' => $status,
            'completed' => $completed,
            'item' => $item,
            'actor' => $approver->name,
            'notes' => $notes,
            'notification_url' => $url,
        ]);
    }

    /**
     * Tell the assignee a scheduled cycle count is ready to be counted.
     */
    public static function createCycleCountAssignedNotification(StockAudit $audit, User $assignee): void
    {
        if (! self::shouldNotifyUser($assignee, 'cycle_count_assigned')) {
            return;
        }

        $count = $audit->items()->count();

        Notification::create([
            'organization_id' => $audit->organization_id,
            'user_id' => $assignee->id,
            'type' => 'cycle_count_assigned',
            'title' => 'Cycle Count Assigned',
            'message' => "Cycle count {$audit->audit_number} ({$count} product(s)) is ready for you to count.",
            'data' => [
                'stock_audit_id' => $audit->id,
                'audit_number' => $audit->audit_number,
                'items' => $count,
            ],
            'action_url' => route('stock-audits.show', $audit->id),
            'priority' => 'normal',
        ]);
    }

    /**
     * Notify staff who handle returns that a customer requested one in the
     * customer portal.
     *
     * Recipients are the organization's members with manage_returns there
     * (admins included), which is who can act on the pending return.
     */
    public static function createPortalReturnRequestedNotification(ReturnOrder $returnOrder, Order $order, CustomerContact $contact): void
    {
        $users = self::membersWith((int) $returnOrder->organization_id, Permission::MANAGE_RETURNS);

        foreach ($users as $user) {
            if (! self::shouldNotifyUser($user, 'portal_return_requested')) {
                continue;
            }

            Notification::create([
                'organization_id' => $returnOrder->organization_id,
                'user_id' => $user->id,
                'type' => 'portal_return_requested',
                'title' => 'Return Requested',
                'message' => "{$contact->name} requested return {$returnOrder->return_number} for order #{$order->order_number} in the customer portal",
                'data' => [
                    'return_order_id' => $returnOrder->id,
                    'return_number' => $returnOrder->return_number,
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'customer_id' => $contact->customer_id,
                    'contact_name' => $contact->name,
                ],
                'action_url' => route('returns.show', $returnOrder->id),
                'priority' => 'normal',
            ]);
        }
    }

    /**
     * Notify the requesting user that a queued export is ready to download.
     *
     * @param  DataExport  $export  The completed export record
     */
    public static function createExportReadyNotification(DataExport $export): void
    {
        $user = self::memberIn($export->user_id, $export->organization_id);
        if (! $user || ! self::shouldNotifyUser($user, 'export_ready')) {
            return;
        }

        $rows = $export->row_count !== null ? " ({$export->row_count} rows)" : '';

        Notification::create([
            'organization_id' => $export->organization_id,
            'user_id' => $export->user_id,
            'type' => 'export_ready',
            'title' => 'Export Ready',
            'message' => "Your {$export->type} export{$rows} is ready to download.",
            'data' => [
                'export_id' => $export->id,
                'type' => $export->type,
                'filename' => $export->filename,
                'row_count' => $export->row_count,
            ],
            'action_url' => route('import-export.index'),
            'priority' => 'normal',
        ]);
    }

    /**
     * Notify the requesting user that a queued export failed to generate.
     *
     * @param  DataExport  $export  The failed export record
     */
    public static function createExportFailedNotification(DataExport $export): void
    {
        $user = self::memberIn($export->user_id, $export->organization_id);
        if (! $user || ! self::shouldNotifyUser($user, 'export_failed')) {
            return;
        }

        Notification::create([
            'organization_id' => $export->organization_id,
            'user_id' => $export->user_id,
            'type' => 'export_failed',
            'title' => 'Export Failed',
            'message' => "Your {$export->type} export could not be generated. Please try again.",
            'data' => [
                'export_id' => $export->id,
                'type' => $export->type,
                'filename' => $export->filename,
            ],
            'action_url' => route('import-export.index'),
            'priority' => 'high',
        ]);
    }

    /**
     * Notify the requesting user that a queued import has finished.
     *
     * Row errors and warnings are counted in the message and the first few of
     * each are kept on the notification, so a queued import's warnings (e.g.
     * duplicate-SKU skips) are not lost just because nobody was on the page.
     *
     * @param  array{imported?: int, updated?: int, skipped?: int, errors?: array<int, mixed>, warnings?: array<int, mixed>}  $stats
     * @param  string  $subject  What was imported, e.g. "product" or "order".
     */
    public static function createImportCompleteNotification(int $organizationId, int $userId, array $stats, string $subject = 'product'): void
    {
        $user = self::memberIn($userId, $organizationId);
        if (! $user || ! self::shouldNotifyUser($user, 'import_complete')) {
            return;
        }

        $imported = $stats['imported'] ?? 0;
        $errorCount = count($stats['errors'] ?? []);
        $warningCount = count($stats['warnings'] ?? []);

        $parts = ["{$imported} created"];
        if (array_key_exists('updated', $stats)) {
            $parts[] = "{$stats['updated']} updated";
        }
        if (array_key_exists('skipped', $stats)) {
            $parts[] = "{$stats['skipped']} skipped";
        }
        if ($errorCount > 0) {
            $parts[] = "{$errorCount} error(s)";
        }
        if ($warningCount > 0) {
            $parts[] = "{$warningCount} warning(s)";
        }

        Notification::create([
            'organization_id' => $organizationId,
            'user_id' => $userId,
            'type' => 'import_complete',
            'title' => 'Import Complete',
            'message' => "Your {$subject} import finished: ".implode(', ', $parts).'.',
            'data' => [
                'subject' => $subject,
                'imported' => $imported,
                'updated' => $stats['updated'] ?? null,
                'skipped' => $stats['skipped'] ?? null,
                'error_count' => $errorCount,
                'warning_count' => $warningCount,
                'errors' => array_slice($stats['errors'] ?? [], 0, 50),
                'warnings' => array_slice($stats['warnings'] ?? [], 0, 50),
            ],
            'action_url' => route('import-export.index'),
            'priority' => $errorCount > 0 ? 'high' : 'normal',
        ]);
    }

    /**
     * Notify the requesting user that a queued import failed.
     */
    public static function createImportFailedNotification(int $organizationId, int $userId, string $subject = 'product'): void
    {
        $user = self::memberIn($userId, $organizationId);
        if (! $user || ! self::shouldNotifyUser($user, 'import_failed')) {
            return;
        }

        Notification::create([
            'organization_id' => $organizationId,
            'user_id' => $userId,
            'type' => 'import_failed',
            'title' => 'Import Failed',
            'message' => "Your {$subject} import could not be processed. Please check the file and try again.",
            'data' => [],
            'action_url' => route('import-export.index'),
            'priority' => 'high',
        ]);
    }
}
