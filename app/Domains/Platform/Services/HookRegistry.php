<?php

declare(strict_types=1);

namespace App\Domains\Platform\Services;

/**
 * Central registry of every action and filter the application fires.
 *
 * This is the source of truth plugin authors (and docs/PLUGIN_DEVELOPMENT.md)
 * rely on. Tests\Feature\PluginHookDocumentationTest keeps it honest: every
 * hook listed here must be fired somewhere under app/, every hook fired under
 * app/ must be listed here, and every hook the plugin guides mention must be
 * listed here.
 */
final class HookRegistry
{
    /**
     * Get all available action hooks.
     *
     * @return array<string, array{description: string, parameters: array<int, string>, example: string}> Action hooks keyed by hook name
     */
    public static function getActions(): array
    {
        return [
            // ========================================
            // PLUGIN LIFECYCLE
            // ========================================
            'plugin_loaded' => [
                'description' => 'Fired after a plugin\'s main file is loaded (at boot for every active plugin, and on activation)',
                'parameters' => ['$slug', '$manifest'],
                'example' => "add_action('plugin_loaded', function (\$slug, \$manifest) { /* ... */ });",
            ],
            'plugin_activated' => [
                'description' => 'Fired when any plugin is activated, after its hooks/activate.php ran',
                'parameters' => ['$slug'],
                'example' => "add_action('plugin_activated', function (\$slug) { /* ... */ });",
            ],
            'plugin_activated_{slug}' => [
                'description' => 'Fired when a specific plugin is activated (replace {slug} with the plugin folder name)',
                'parameters' => [],
                'example' => "add_action('plugin_activated_my-plugin', function () { /* ... */ });",
            ],
            'plugin_deactivated' => [
                'description' => 'Fired when any plugin is deactivated, before its hooks/deactivate.php runs',
                'parameters' => ['$slug'],
                'example' => "add_action('plugin_deactivated', function (\$slug) { /* ... */ });",
            ],
            'plugin_deactivated_{slug}' => [
                'description' => 'Fired when a specific plugin is deactivated',
                'parameters' => [],
                'example' => "add_action('plugin_deactivated_my-plugin', function () { /* ... */ });",
            ],
            'plugin_uninstalling' => [
                'description' => 'Fired before any plugin is deleted, before its hooks/uninstall.php runs',
                'parameters' => ['$slug'],
                'example' => "add_action('plugin_uninstalling', function (\$slug) { /* ... */ });",
            ],
            'plugin_uninstalling_{slug}' => [
                'description' => 'Fired before a specific plugin is deleted',
                'parameters' => [],
                'example' => "add_action('plugin_uninstalling_my-plugin', function () { /* ... */ });",
            ],

            // ========================================
            // PRODUCT HOOKS
            // ========================================
            'product_created' => [
                'description' => 'Fired once after a product is created and committed, on any surface (web, REST, GraphQL, MCP, import)',
                'parameters' => ['$product', '$user'],
                'example' => "add_action('product_created', function (\$product, \$user) { /* ... */ });",
            ],
            'product_before_create' => [
                'description' => 'Fired before a product is created from the web form',
                'parameters' => ['$validated_data', '$request'],
                'example' => "add_action('product_before_create', function (\$validated_data, \$request) { /* ... */ });",
            ],
            'product_after_create' => [
                'description' => 'Fired after a product is created from the web form',
                'parameters' => ['$product', '$request'],
                'example' => "add_action('product_after_create', function (\$product, \$request) { /* ... */ });",
            ],
            'product_before_update' => [
                'description' => 'Fired before a product is updated from the web form; the product still holds its old values',
                'parameters' => ['$product', '$validated_data', '$request'],
                'example' => "add_action('product_before_update', function (\$product, \$validated_data, \$request) { /* ... */ });",
            ],
            'product_updated' => [
                'description' => 'Fired once per transaction after a product is edited and committed, on any surface (web, bulk edit, REST, GraphQL, import). Stock moves alone fire stock_changed instead',
                'parameters' => ['$product', '$user'],
                'example' => "add_action('product_updated', function (\$product, \$user) { /* ... */ });",
            ],
            'product_after_update' => [
                'description' => 'Fired after a product is updated from the web form',
                'parameters' => ['$product', '$request'],
                'example' => "add_action('product_after_update', function (\$product, \$request) { /* ... */ });",
            ],
            'product_before_delete' => [
                'description' => 'Fired before a product is deleted from the web UI',
                'parameters' => ['$product', '$request'],
                'example' => "add_action('product_before_delete', function (\$product, \$request) { /* ... */ });",
            ],
            'product_deleted' => [
                'description' => 'Fired after a product is deleted and committed, on any surface (web, bulk delete, REST, GraphQL)',
                'parameters' => ['$product', '$user'],
                'example' => "add_action('product_deleted', function (\$product, \$user) { /* ... */ });",
            ],
            'product_after_delete' => [
                'description' => 'Fired after a product is deleted from the web UI',
                'parameters' => ['$product', '$request'],
                'example' => "add_action('product_after_delete', function (\$product, \$request) { /* ... */ });",
            ],
            'product_viewed' => [
                'description' => 'Fired when a product detail page is viewed',
                'parameters' => ['$product', '$user'],
                'example' => "add_action('product_viewed', function (\$product, \$user) { /* ... */ });",
            ],
            'product_list_viewed' => [
                'description' => 'Fired when the product list page is viewed',
                'parameters' => ['$products', '$user'],
                'example' => "add_action('product_list_viewed', function (\$products, \$user) { /* ... */ });",
            ],

            // ========================================
            // VARIANT HOOKS
            // ========================================
            'variant_created' => [
                'description' => 'Fired once after a product variant is created and committed, on any surface',
                'parameters' => ['$variant', '$user'],
                'example' => "add_action('variant_created', function (\$variant, \$user) { /* ... */ });",
            ],
            'variant_updated' => [
                'description' => 'Fired once per transaction after a product variant is edited and committed, on any surface. Stock moves alone fire stock_changed instead',
                'parameters' => ['$variant', '$user'],
                'example' => "add_action('variant_updated', function (\$variant, \$user) { /* ... */ });",
            ],
            'variant_deleted' => [
                'description' => 'Fired after a product variant is deleted and committed, on any surface',
                'parameters' => ['$variant', '$user'],
                'example' => "add_action('variant_deleted', function (\$variant, \$user) { /* ... */ });",
            ],

            // ========================================
            // STOCK HOOKS
            // ========================================
            'stock_changed' => [
                'description' => 'Fired once per product (or variant) per transaction after its on-hand stock, a location bin or its reserved stock changed, on any surface (adjustments, orders, receipts, transfers, returns, audits, imports, commands, stock reservations). $change is [before, after, locations => [location_id => [before, after]]], plus reserved => [before, after] when stock reservations changed',
                'parameters' => ['$product', '$variant', '$change'],
                'example' => "add_action('stock_changed', function (\$product, \$variant, \$change) { /* ... */ });",
            ],
            'stock_adjusted' => [
                'description' => 'Fired after a stock adjustment is committed ($product is null for a variant adjustment)',
                'parameters' => ['$stock_adjustment', '$product'],
                'example' => "add_action('stock_adjusted', function (\$stock_adjustment, \$product) { /* ... */ });",
            ],
            'stock_reserved' => [
                'description' => 'Fired after a stock reservation (hold) is placed through StockReservationService::reserve() and committed. Not fired for an idempotent retry that returned the existing hold',
                'parameters' => ['$reservation'],
                'example' => "add_action('stock_reserved', function (\$reservation) { /* ... */ });",
            ],
            'stock_reservation_released' => [
                'description' => 'Fired after a stock reservation is released and committed: by its owner, by an admin, on expiry (reservations:release-expired) or because its plugin was uninstalled. $reservation->release_reason says which (released, admin, expired, uninstalled)',
                'parameters' => ['$reservation'],
                'example' => "add_action('stock_reservation_released', function (\$reservation) { /* ... */ });",
            ],
            'stock_reservation_consumed' => [
                'description' => 'Fired after a stock reservation is consumed and committed: an order carrying it was created, or its owner called StockReservationService::consume(). $by is what consumed it (the order), or null',
                'parameters' => ['$reservation', '$by'],
                'example' => "add_action('stock_reservation_consumed', function (\$reservation, \$by) { /* ... */ });",
            ],
            'reservation_shortfall' => [
                'description' => 'Fired after commit when a physical correction (a recount, a damage or loss write-off) left fewer units on hand than active stock reservations hold, for the product total, a variant or one location bin. $shortfall is [location_id, on_hand, reserved, short, reservations]',
                'parameters' => ['$product', '$variant', '$shortfall'],
                'example' => "add_action('reservation_shortfall', function (\$product, \$variant, \$shortfall) { /* ... */ });",
            ],
            'low_stock_alert' => [
                'description' => 'Fired when product stock drops to or below its minimum (for a product sold by variant, the sum of its active variants)',
                'parameters' => ['$product'],
                'example' => "add_action('low_stock_alert', function (\$product) { /* ... */ });",
            ],
            'out_of_stock_alert' => [
                'description' => 'Fired when product stock reaches zero',
                'parameters' => ['$product'],
                'example' => "add_action('out_of_stock_alert', function (\$product) { /* ... */ });",
            ],
            'variant_low_stock_alert' => [
                'description' => 'Fired when a variant with its own minimum stock drops to or below it (variants without one count toward the product low_stock_alert)',
                'parameters' => ['$variant'],
                'example' => "add_action('variant_low_stock_alert', function (\$variant) { /* ... */ });",
            ],
            'warehouse_low_stock_alert' => [
                'description' => 'Fired when a product\'s on-hand quantity in one warehouse drops to or below its minimum stock level for that warehouse',
                'parameters' => ['$product', '$warehouse', '$on_hand'],
                'example' => "add_action('warehouse_low_stock_alert', function (\$product, \$warehouse, \$on_hand) { /* ... */ });",
            ],

            // ========================================
            // ORDER HOOKS
            // ========================================
            'order_created' => [
                'description' => 'Fired after an order and all its items are created',
                'parameters' => ['$order', '$user'],
                'example' => "add_action('order_created', function (\$order, \$user) { /* ... */ });",
            ],
            'order_updated' => [
                'description' => 'Fired once per transaction after an existing order is saved, on any surface (not while it is being created)',
                'parameters' => ['$order', '$user'],
                'example' => "add_action('order_updated', function (\$order, \$user) { /* ... */ });",
            ],
            'order_deleted' => [
                'description' => 'Fired after an order is deleted and committed, on any surface',
                'parameters' => ['$order', '$user'],
                'example' => "add_action('order_deleted', function (\$order, \$user) { /* ... */ });",
            ],
            'order_status_changed' => [
                'description' => 'Fired when an order status changes',
                'parameters' => ['$order', '$old_status', '$new_status', '$user'],
                'example' => "add_action('order_status_changed', function (\$order, \$old_status, \$new_status, \$user) { /* ... */ });",
            ],
            'order_approved' => [
                'description' => 'Fired when an order is approved',
                'parameters' => ['$order', '$user'],
                'example' => "add_action('order_approved', function (\$order, \$user) { /* ... */ });",
            ],
            'order_rejected' => [
                'description' => 'Fired when an order is rejected',
                'parameters' => ['$order', '$user'],
                'example' => "add_action('order_rejected', function (\$order, \$user) { /* ... */ });",
            ],
            'payment_recorded' => [
                'description' => 'Fired after a payment or refund is recorded against an order (after commit)',
                'parameters' => ['$payment', '$order', '$user'],
                'example' => "add_action('payment_recorded', function (\$payment, \$order, \$user) { /* ... */ });",
            ],
            'payment_voided' => [
                'description' => 'Fired after a payment or refund is voided (after commit)',
                'parameters' => ['$payment', '$order', '$user'],
                'example' => "add_action('payment_voided', function (\$payment, \$order, \$user) { /* ... */ });",
            ],
            'shipment_created' => [
                'description' => 'Fired after a shipment is created for an order (after commit)',
                'parameters' => ['$shipment', '$user'],
                'example' => "add_action('shipment_created', function (\$shipment, \$user) { /* ... */ });",
            ],
            'shipment_shipped' => [
                'description' => 'Fired once when a shipment first leaves the warehouse (after commit): marked shipped on any surface, or a carrier tracking update that reports it in transit or delivered',
                'parameters' => ['$shipment'],
                'example' => "add_action('shipment_shipped', function (\$shipment) { /* ... */ });",
            ],
            'shipment_delivered' => [
                'description' => 'Fired after the carrier (or a user) reports a shipment delivered (after commit)',
                'parameters' => ['$shipment'],
                'example' => "add_action('shipment_delivered', function (\$shipment) { /* ... */ });",
            ],
            'shipment_cancelled' => [
                'description' => 'Fired after a shipment is cancelled (after commit), on its own (its label voided) or because its order was cancelled, rejected or deleted',
                'parameters' => ['$shipment'],
                'example' => "add_action('shipment_cancelled', function (\$shipment) { /* ... */ });",
            ],

            // ========================================
            // PURCHASE ORDER HOOKS
            // ========================================
            'purchase_order_created' => [
                'description' => 'Fired once after a purchase order is created and committed, on any surface (web, REST, GraphQL, MCP, reorder suggestions)',
                'parameters' => ['$purchase_order', '$user'],
                'example' => "add_action('purchase_order_created', function (\$purchase_order, \$user) { /* ... */ });",
            ],
            'purchase_order_updated' => [
                'description' => 'Fired once per transaction after a purchase order is edited, received or changes status, on any surface',
                'parameters' => ['$purchase_order', '$user'],
                'example' => "add_action('purchase_order_updated', function (\$purchase_order, \$user) { /* ... */ });",
            ],
            'purchase_order_deleted' => [
                'description' => 'Fired after a purchase order is deleted and committed, on any surface',
                'parameters' => ['$purchase_order', '$user'],
                'example' => "add_action('purchase_order_deleted', function (\$purchase_order, \$user) { /* ... */ });",
            ],
            'purchase_order_received' => [
                'description' => 'Fired when a purchase order changes status to partial or received',
                'parameters' => ['$purchase_order', '$user'],
                'example' => "add_action('purchase_order_received', function (\$purchase_order, \$user) { /* ... */ });",
            ],
            'purchase_order_receipt_recorded' => [
                'description' => 'Fired after commit for each receipt that booked stock. Each line gives item_id, quantity actually received, location_id and stock_adjustment_id',
                'parameters' => ['$purchaseOrder', '$lines', '$actor'],
                'example' => "add_action('purchase_order_receipt_recorded', function (\$purchaseOrder, \$lines, \$actor) { /* ... */ });",
            ],
            'purchase_order_cancelled' => [
                'description' => 'Fired when a purchase order is cancelled',
                'parameters' => ['$purchase_order', '$user'],
                'example' => "add_action('purchase_order_cancelled', function (\$purchase_order, \$user) { /* ... */ });",
            ],

            // ========================================
            // CUSTOMER HOOKS
            // ========================================
            'customer_created' => [
                'description' => 'Fired once after a customer is created and committed, on any surface (web, REST, GraphQL, order import)',
                'parameters' => ['$customer', '$user'],
                'example' => "add_action('customer_created', function (\$customer, \$user) { /* ... */ });",
            ],
            'customer_updated' => [
                'description' => 'Fired once per transaction after a customer is updated and committed, on any surface',
                'parameters' => ['$customer', '$user'],
                'example' => "add_action('customer_updated', function (\$customer, \$user) { /* ... */ });",
            ],
            'customer_deleted' => [
                'description' => 'Fired after a customer is deleted on any surface',
                'parameters' => ['$customer', '$user'],
                'example' => "add_action('customer_deleted', function (\$customer, \$user) { /* ... */ });",
            ],

            // ========================================
            // CATEGORY HOOKS
            // ========================================
            'category_created' => [
                'description' => 'Fired once after a product category is created and committed, on any surface (web, REST, product import)',
                'parameters' => ['$category', '$user'],
                'example' => "add_action('category_created', function (\$category, \$user) { /* ... */ });",
            ],
            'category_updated' => [
                'description' => 'Fired once per transaction after a product category is updated and committed, on any surface',
                'parameters' => ['$category', '$user'],
                'example' => "add_action('category_updated', function (\$category, \$user) { /* ... */ });",
            ],
            'category_deleted' => [
                'description' => 'Fired after a product category is deleted and committed, on any surface',
                'parameters' => ['$category', '$user'],
                'example' => "add_action('category_deleted', function (\$category, \$user) { /* ... */ });",
            ],

            // ========================================
            // LOCATION HOOKS
            // ========================================
            'location_created' => [
                'description' => 'Fired once after a location is created and committed, on any surface (web, REST, product import)',
                'parameters' => ['$location', '$user'],
                'example' => "add_action('location_created', function (\$location, \$user) { /* ... */ });",
            ],
            'location_updated' => [
                'description' => 'Fired once per transaction after a location is updated and committed, on any surface',
                'parameters' => ['$location', '$user'],
                'example' => "add_action('location_updated', function (\$location, \$user) { /* ... */ });",
            ],
            'location_deleted' => [
                'description' => 'Fired after a location is deleted and committed, on any surface',
                'parameters' => ['$location', '$user'],
                'example' => "add_action('location_deleted', function (\$location, \$user) { /* ... */ });",
            ],

            // ========================================
            // WAREHOUSE HOOKS
            // ========================================
            'warehouse_created' => [
                'description' => 'Fired once after a warehouse is created and committed, on any surface (web, REST)',
                'parameters' => ['$warehouse', '$user'],
                'example' => "add_action('warehouse_created', function (\$warehouse, \$user) { /* ... */ });",
            ],
            'warehouse_updated' => [
                'description' => 'Fired once per transaction after a warehouse is updated and committed, on any surface',
                'parameters' => ['$warehouse', '$user'],
                'example' => "add_action('warehouse_updated', function (\$warehouse, \$user) { /* ... */ });",
            ],
            'warehouse_deleted' => [
                'description' => 'Fired after a warehouse is deleted and committed, on any surface',
                'parameters' => ['$warehouse', '$user'],
                'example' => "add_action('warehouse_deleted', function (\$warehouse, \$user) { /* ... */ });",
            ],

            // ========================================
            // RETURN HOOKS
            // ========================================
            'return_created' => [
                'description' => 'Fired after a return is created',
                'parameters' => ['$return_order', '$user'],
                'example' => "add_action('return_created', function (\$return_order, \$user) { /* ... */ });",
            ],
            'return_received' => [
                'description' => 'Fired when a return is marked received',
                'parameters' => ['$return_order', '$user'],
                'example' => "add_action('return_received', function (\$return_order, \$user) { /* ... */ });",
            ],

            // ========================================
            // TRANSFER, AUDIT AND WORK ORDER HOOKS
            // ========================================
            'transfer_created' => [
                'description' => 'Fired after a stock transfer is created',
                'parameters' => ['$transfer', '$user'],
                'example' => "add_action('transfer_created', function (\$transfer, \$user) { /* ... */ });",
            ],
            'transfer_completed' => [
                'description' => 'Fired when a stock transfer is completed',
                'parameters' => ['$transfer', '$user'],
                'example' => "add_action('transfer_completed', function (\$transfer, \$user) { /* ... */ });",
            ],
            'stock_audit_completed' => [
                'description' => 'Fired when a stock audit is completed',
                'parameters' => ['$stock_audit', '$user'],
                'example' => "add_action('stock_audit_completed', function (\$stock_audit, \$user) { /* ... */ });",
            ],
            'work_order_completed' => [
                'description' => 'Fired when a work order is completed',
                'parameters' => ['$work_order', '$user'],
                'example' => "add_action('work_order_completed', function (\$work_order, \$user) { /* ... */ });",
            ],

            // ========================================
            // APPROVAL AND IMPORT HOOKS
            // ========================================
            'approval_requested' => [
                'description' => 'Fired after a purchase order, stock adjustment or stock transfer is put in front of approvers, on any surface, after commit. $approval is ApprovalService::describe() (type, id, reference, title, summary, amount, url, requester, kind, reversal_transfer). kind is approval, or review for a scan station move already booked in review-after mode. Sales orders use order_created (approval_status pending) instead',
                'parameters' => ['$approval', '$subject', '$user'],
                'example' => "add_action('approval_requested', function (\$approval, \$subject, \$user) { /* ... */ });",
            ],
            'approval_decided' => [
                'description' => 'Fired after a purchase order, stock adjustment or stock transfer request is approved or rejected, on any surface, after commit. $decision is approved or rejected. For a review ($approval kind review), approved means acknowledged and rejected means the goods were moved back by the transfer in $approval reversal_transfer. Sales orders use order_approved and order_rejected',
                'parameters' => ['$approval', '$subject', '$decision', '$user', '$notes'],
                'example' => "add_action('approval_decided', function (\$approval, \$subject, \$decision, \$user, \$notes) { /* ... */ });",
            ],
            'import_finished' => [
                'description' => 'Fired when a product, order or user import from the Import/Export page finishes, inline or queued. $result is [status => completed|failed, queued => bool, stats => the importer stats]',
                'parameters' => ['$type', '$organization_id', '$user', '$result'],
                'example' => "add_action('import_finished', function (\$type, \$organization_id, \$user, \$result) { /* ... */ });",
            ],

            // ========================================
            // SUPPLIER HOOKS
            // ========================================
            'supplier_created' => [
                'description' => 'Fired once after a supplier is created and committed, on any surface (web, REST, GraphQL)',
                'parameters' => ['$supplier', '$user'],
                'example' => "add_action('supplier_created', function (\$supplier, \$user) { /* ... */ });",
            ],
            'supplier_updated' => [
                'description' => 'Fired once per transaction after a supplier is updated and committed, on any surface',
                'parameters' => ['$supplier', '$user'],
                'example' => "add_action('supplier_updated', function (\$supplier, \$user) { /* ... */ });",
            ],
            'supplier_before_delete' => [
                'description' => 'Fired before a supplier is deleted, on any surface',
                'parameters' => ['$supplier', '$user'],
                'example' => "add_action('supplier_before_delete', function (\$supplier, \$user) { /* ... */ });",
            ],
            'supplier_deleted' => [
                'description' => 'Fired after a supplier is deleted and committed, on any surface',
                'parameters' => ['$supplier', '$user'],
                'example' => "add_action('supplier_deleted', function (\$supplier, \$user) { /* ... */ });",
            ],
            'supplier_viewed' => [
                'description' => 'Fired when a supplier detail page is viewed',
                'parameters' => ['$supplier', '$user'],
                'example' => "add_action('supplier_viewed', function (\$supplier, \$user) { /* ... */ });",
            ],
            'supplier_list_viewed' => [
                'description' => 'Fired when the supplier list page is viewed',
                'parameters' => ['$suppliers', '$user'],
                'example' => "add_action('supplier_list_viewed', function (\$suppliers, \$user) { /* ... */ });",
            ],

            // ========================================
            // DASHBOARD HOOKS
            // ========================================
            'dashboard_stats_calculated' => [
                'description' => 'Fired after the dashboard statistics are calculated (and filtered)',
                'parameters' => ['$stats', '$user'],
                'example' => "add_action('dashboard_stats_calculated', function (\$stats, \$user) { /* ... */ });",
            ],
            'dashboard_stats' => [
                'description' => 'Alias of dashboard_stats_calculated, fired right after it with the same arguments',
                'parameters' => ['$stats', '$user'],
                'example' => "add_action('dashboard_stats', function (\$stats, \$user) { /* ... */ });",
            ],
            'dashboard_viewed' => [
                'description' => 'Fired when the dashboard is viewed',
                'parameters' => ['$user'],
                'example' => "add_action('dashboard_viewed', function (\$user) { /* ... */ });",
            ],

            // ========================================
            // EMAIL HOOKS
            // ========================================
            'email_notification_sent' => [
                'description' => 'Fired after a notification email is queued',
                'parameters' => ['$type', '$user', '$data'],
                'example' => "add_action('email_notification_sent', function (\$type, \$user, \$data) { /* ... */ });",
            ],
            'email_notification_failed' => [
                'description' => 'Fired when queueing a notification email fails',
                'parameters' => ['$type', '$user', '$data', '$exception'],
                'example' => "add_action('email_notification_failed', function (\$type, \$user, \$data, \$exception) { /* ... */ });",
            ],

            // ========================================
            // OUTBOUND WEBHOOK HOOKS
            // ========================================
            'webhook_delivery_attempted' => [
                'description' => 'Fired once per outbound webhook delivery attempt (success, HTTP error, refused private destination or connection failure). $result is [successful, status, duration_ms, error, attempt, will_retry]',
                'parameters' => ['$delivery', '$webhook', '$result'],
                'example' => "add_action('webhook_delivery_attempted', function (\$delivery, \$webhook, \$result) { /* ... */ });",
            ],

            // ========================================
            // ORGANIZATION HOOKS
            // ========================================
            'organization_created' => [
                'description' => 'Fired after the organization and its administrator membership commit. Context includes the creation source (service by default)',
                'parameters' => ['$organization', '$actor', '$context'],
                'example' => "add_action('organization_created', function (\$organization, \$actor, \$context) { /* ... */ });",
            ],
            'organization_status_changed' => [
                'description' => 'Fired after commit when is_active changes or the organization is deleted. Deletion reports false',
                'parameters' => ['$organization', '$active', '$actor'],
                'example' => "add_action('organization_status_changed', function (\$organization, \$active, \$actor) { /* ... */ });",
            ],
            'organization_switched' => [
                'description' => 'Fired after a signed-in user switches their session to another organization they belong to. $user already works in $to_organization_id',
                'parameters' => ['$user', '$from_organization_id', '$to_organization_id'],
                'example' => "add_action('organization_switched', function (\$user, \$from_organization_id, \$to_organization_id) { /* ... */ });",
            ],
            'organization_member_added' => [
                'description' => 'Fired after commit when a user is given a membership of an organization other than their home one (OrganizationMembershipService::add)',
                'parameters' => ['$membership', '$actor'],
                'example' => "add_action('organization_member_added', function (\$membership, \$actor) { /* ... */ });",
            ],
            'organization_member_role_changed' => [
                'description' => 'Fired after commit when a membership changes base role. The membership carries the new role and $from is the previous role',
                'parameters' => ['$membership', '$from', '$actor'],
                'example' => "add_action('organization_member_role_changed', function (\$membership, \$from, \$actor) { /* ... */ });",
            ],
            'organization_invitation_sent' => [
                'description' => 'Fired after commit when an invitation is sent or refreshed',
                'parameters' => ['$invitation', '$actor'],
                'example' => "add_action('organization_invitation_sent', function (\$invitation, \$actor) { /* ... */ });",
            ],
            'organization_invitation_accepted' => [
                'description' => 'Fired after commit when the recipient accepts an invitation',
                'parameters' => ['$invitation', '$user'],
                'example' => "add_action('organization_invitation_accepted', function (\$invitation, \$user) { /* ... */ });",
            ],
            'organization_invitation_revoked' => [
                'description' => 'Fired after commit when an invitation is revoked by a manager or declined by the recipient',
                'parameters' => ['$invitation', '$actor'],
                'example' => "add_action('organization_invitation_revoked', function (\$invitation, \$actor) { /* ... */ });",
            ],
            'organization_member_access_changed' => [
                'description' => 'Fired after commit when syncAccess changes roles or warehouse assignments. Both roles and warehouses list attached and detached IDs',
                'parameters' => ['$organizationId', '$user', '$changes', '$actor'],
                'example' => "add_action('organization_member_access_changed', function (\$organizationId, \$user, \$changes, \$actor) { /* ... */ });",
            ],
            'inter_company_transfer_completed' => [
                'description' => 'Fired after commit when stock moved between two organizations (InterCompanyTransferService::transfer). $transfer holds both organization ids and its lines with both adjustment ids and the serials and batches each moved',
                'parameters' => ['$transfer', '$actor'],
                'example' => "add_action('inter_company_transfer_completed', function (\$transfer, \$actor) { /* ... */ });",
            ],
            'organization_member_removed' => [
                'description' => 'Fired after commit when a membership is withdrawn; the user\'s roles, warehouse assignments and API tokens in that organization are already gone',
                'parameters' => ['$organization_id', '$user', '$actor'],
                'example' => "add_action('organization_member_removed', function (\$organization_id, \$user, \$actor) { /* ... */ });",
            ],
        ];
    }

    /**
     * Get all available filter hooks.
     *
     * A `user_permissions` filter is deliberately NOT offered: letting a
     * plugin rewrite the authenticated user's effective permissions is a
     * privilege-escalation vector, so permission resolution
     * (User::getAllPermissions) does not pass through any filter.
     *
     * @return array<string, array{description: string, parameters: array<int, string>, example: string}> Filter hooks keyed by hook name
     */
    public static function getFilters(): array
    {
        return [
            'scan_lookup.parse' => [
                'description' => 'Decode a scanned code that nothing else matched (for example a GS1 element string). Return an array with gtin and, optionally, lot, serial, expiry (Y-m-d) and quantity. gtin is required for a match and is resolved as a product or variant code; lot and serial are read only together with it, within that product; expiry and quantity are passed through as parsed and not used by core. Runs only when no product, location, batch, serial or document matched',
                'parameters' => ['$parsedOrNull', '$code', '$organizationId'],
                'example' => "add_filter('scan_lookup.parse', function (\$parsed, \$code, \$organizationId) { return \$parsed; });",
            ],
            'order_invoice_document' => [
                'description' => 'Render an issued provider-specific invoice snapshot; null means its renderer is unavailable. $forCustomerPortal is true for the customer portal and for emailed invoices (leave staff-only payment references off); $showPayments is false when the person downloading or sending may not see payments (leave payments, amount paid and balance due off)',
                'parameters' => ['$documentOrNull', '$provider', '$order', '$forCustomerPortal', '$showPayments'],
                'example' => "add_filter('order_invoice_document', function (\$document, \$provider, \$order, \$forCustomerPortal, \$showPayments = true) { return \$document; });",
            ],
            'organization_store_validation_rules' => [
                'description' => 'Additional rules for plugins.{slug}.* fields on the organization creation form',
                'parameters' => ['$rules', '$request'],
                'example' => "add_filter('organization_store_validation_rules', function (\$rules, \$request) { \$rules['plugins.billing.plan'] = 'required|string'; return \$rules; });",
            ],
            'organization_overview_metrics' => [
                'description' => 'Figures shown for one organization on the Organizations overview, computed inside that organization',
                'parameters' => ['$metrics', '$organization', '$member'],
                'example' => "add_filter('organization_overview_metrics', function (\$metrics, \$organization, \$member) { \$metrics['open_invoices'] = 0; return \$metrics; });",
            ],
            'customer_form_data' => [
                'description' => 'Initial namespaced customer form values',
                'parameters' => ['$values', '$customerOrNull', '$request'],
                'example' => "add_filter('customer_form_data', function (\$values, \$customerOrNull, \$request) { return \$values; });",
            ],
            'customer_store_validation_rules' => [
                'description' => 'Customer create validation rules on web and REST',
                'parameters' => ['$rules', '$request'],
                'example' => "add_filter('customer_store_validation_rules', function (\$rules, \$request) { return \$rules; });",
            ],
            'customer_update_validation_rules' => [
                'description' => 'Customer update validation rules on web and REST',
                'parameters' => ['$rules', '$customer', '$request'],
                'example' => "add_filter('customer_update_validation_rules', function (\$rules, \$customer, \$request) { return \$rules; });",
            ],
            'customer_store_data' => [
                'description' => 'Transform validated customer create fields before persistence',
                'parameters' => ['$data', '$request'],
                'example' => "add_filter('customer_store_data', function (\$data, \$request) { return \$data; });",
            ],
            'customer_update_data' => [
                'description' => 'Transform validated customer update fields before persistence',
                'parameters' => ['$data', '$customer', '$request'],
                'example' => "add_filter('customer_update_data', function (\$data, \$customer, \$request) { return \$data; });",
            ],
            // ========================================
            // PRODUCT FILTERS
            // ========================================
            'product_display_name' => [
                'description' => 'Modify the product name shown on the product list and detail pages, the REST product resource (display_name) and global search. The stored name is unchanged',
                'parameters' => ['$name', '$product'],
                'example' => "add_filter('product_display_name', function (\$name, \$product) { return \$name.' (sale)'; });",
            ],
            'product_available_quantity' => [
                'description' => 'Modify the available-to-promise quantity shown for a product or variant (on hand less stock reservations) on the product page, the REST resource (available_stock), GraphQL and MCP. Display only: stock checks never read it. $variant is null for a product',
                'parameters' => ['$available', '$product', '$variant'],
                'example' => "add_filter('product_available_quantity', function (\$available, \$product, \$variant) { return max(0, \$available - 2); });",
            ],
            'product_price_display' => [
                'description' => 'Modify the product price shown on the product list and detail pages and the REST product resource (display_price). The stored price is unchanged',
                'parameters' => ['$price', '$product'],
                'example' => "add_filter('product_price_display', function (\$price, \$product) { return round(\$price * 0.9, 2); });",
            ],
            'product_search_query' => [
                'description' => 'Extend a product search (product list, global search, REST product list). Receives the nested OR group holding the search conditions; add alternatives with orWhere()',
                'parameters' => ['$query', '$search_term'],
                'example' => "add_filter('product_search_query', function (\$query, \$search_term) { return \$query->orWhere('notes', 'like', '%'.\$search_term.'%'); });",
            ],
            'product_list_query' => [
                'description' => 'Modify the product list query (tenant scope is re-applied afterwards)',
                'parameters' => ['$query', '$request'],
                'example' => "add_filter('product_list_query', function (\$query, \$request) { return \$query->where('is_active', true); });",
            ],
            'product_list_data' => [
                'description' => 'Modify the paginated products before the list page renders',
                'parameters' => ['$products', '$request'],
                'example' => "add_filter('product_list_data', function (\$products, \$request) { return \$products; });",
            ],
            'product_list_page_data' => [
                'description' => 'Modify all props passed to the product list page',
                'parameters' => ['$data', '$request'],
                'example' => "add_filter('product_list_page_data', function (\$data, \$request) { \$data['custom'] = 'value'; return \$data; });",
            ],
            'product_show_data' => [
                'description' => 'Modify the product before the detail page renders',
                'parameters' => ['$product', '$user'],
                'example' => "add_filter('product_show_data', function (\$product, \$user) { return \$product; });",
            ],
            'product_show_page_data' => [
                'description' => 'Modify all props passed to the product detail page',
                'parameters' => ['$data', '$product'],
                'example' => "add_filter('product_show_page_data', function (\$data, \$product) { \$data['custom'] = 'value'; return \$data; });",
            ],
            'product_store_validation_rules' => [
                'description' => 'Modify validation rules for creating a product from the web form',
                'parameters' => ['$rules', '$request'],
                'example' => "add_filter('product_store_validation_rules', function (\$rules, \$request) { \$rules['custom_field'] = 'nullable|string'; return \$rules; });",
            ],
            'product_store_data' => [
                'description' => 'Modify validated data before a product is created from the web form',
                'parameters' => ['$validated_data', '$request'],
                'example' => "add_filter('product_store_data', function (\$validated_data, \$request) { return \$validated_data; });",
            ],
            'product_store_response' => [
                'description' => 'Replace the response after a product is created from the web form',
                'parameters' => ['$response', '$product', '$request'],
                'example' => "add_filter('product_store_response', function (\$response, \$product, \$request) { return \$response; });",
            ],
            'product_update_validation_rules' => [
                'description' => 'Modify validation rules for updating a product from the web form',
                'parameters' => ['$rules', '$product', '$request'],
                'example' => "add_filter('product_update_validation_rules', function (\$rules, \$product, \$request) { return \$rules; });",
            ],
            'product_update_data' => [
                'description' => 'Modify validated data before a product is updated from the web form',
                'parameters' => ['$validated_data', '$product', '$request'],
                'example' => "add_filter('product_update_data', function (\$validated_data, \$product, \$request) { return \$validated_data; });",
            ],

            // ========================================
            // ORDER FILTERS
            // ========================================
            'order_total_calculation' => [
                'description' => 'Modify the order total each time OrderService computes it (create and every edit, from every surface), after discounts, tax and shipping. $total is a 2-dp decimal string; return a non-negative number',
                'parameters' => ['$total', '$order'],
                'example' => "add_filter('order_total_calculation', function (\$total, \$order) { return \\App\\Support\\Money::add(\$total, '2.50'); });",
            ],

            // ========================================
            // STOCK AUDIT FILTERS
            // ========================================
            'stock_audit_completing' => [
                'description' => 'Allow or refuse completing a stock audit, on every surface, under the audit lock and before any recount is booked. Return true to allow; return a reason string (shown to the user and returned by the API as error "completion_vetoed") or false to refuse. Keep the previous value when you have no objection',
                'parameters' => ['$allowed', '$stock_audit', '$user', '$allow_uncounted'],
                'example' => "add_filter('stock_audit_completing', function (\$allowed, \$stock_audit, \$user, \$allow_uncounted) { return \$allowed === true && needs_recount(\$stock_audit) ? 'Two lines are waiting for a recount.' : \$allowed; });",
            ],

            // ========================================
            // BATCH FILTERS
            // ========================================
            'batch_allocatable_quantity' => [
                'description' => 'How many units of a batch first-expiry-first-out allocation may draw on when an order line for a batch-tracked product is fulfilled, or a work order consumes a batch-tracked component ($order_item is then the WorkOrderItem), on every surface. Return fewer than $quantity to hold units back (a quarantined or recalled lot); held units are skipped, do not count toward covering the line, and stay in the batch. Answers are clamped to 0..$quantity; anything that is not a number is ignored. Keep the previous value when you have no objection',
                'parameters' => ['$quantity', '$batch', '$product', '$order_item'],
                'example' => "add_filter('batch_allocatable_quantity', function (\$quantity, \$batch, \$product, \$orderItem) { return is_on_hold(\$batch) ? 0 : \$quantity; });",
            ],

            // ========================================
            // SUPPLIER FILTERS
            // ========================================
            'supplier_list_query' => [
                'description' => 'Modify the supplier list query (tenant scope is re-applied afterwards)',
                'parameters' => ['$query', '$request'],
                'example' => "add_filter('supplier_list_query', function (\$query, \$request) { return \$query; });",
            ],
            'supplier_list_data' => [
                'description' => 'Modify the paginated suppliers before the list page renders',
                'parameters' => ['$suppliers', '$request'],
                'example' => "add_filter('supplier_list_data', function (\$suppliers, \$request) { return \$suppliers; });",
            ],
            'supplier_list_page_data' => [
                'description' => 'Modify all props passed to the supplier list page',
                'parameters' => ['$data', '$request'],
                'example' => "add_filter('supplier_list_page_data', function (\$data, \$request) { return \$data; });",
            ],
            'supplier_before_create' => [
                'description' => 'Modify validated data before a supplier is created',
                'parameters' => ['$validated_data', '$request'],
                'example' => "add_filter('supplier_before_create', function (\$validated_data, \$request) { return \$validated_data; });",
            ],
            'supplier_before_show' => [
                'description' => 'Modify the supplier before its detail page renders',
                'parameters' => ['$supplier', '$request'],
                'example' => "add_filter('supplier_before_show', function (\$supplier, \$request) { return \$supplier; });",
            ],
            'supplier_before_update' => [
                'description' => 'Modify validated data before a supplier is updated',
                'parameters' => ['$validated_data', '$supplier', '$request'],
                'example' => "add_filter('supplier_before_update', function (\$validated_data, \$supplier, \$request) { return \$validated_data; });",
            ],

            // ========================================
            // DASHBOARD FILTERS
            // ========================================
            'dashboard_stats_data' => [
                'description' => 'Modify dashboard statistics',
                'parameters' => ['$stats', '$user'],
                'example' => "add_filter('dashboard_stats_data', function (\$stats, \$user) { \$stats['custom_metric'] = 100; return \$stats; });",
            ],
            'dashboard_page_data' => [
                'description' => 'Modify all props passed to the dashboard page',
                'parameters' => ['$data', '$user'],
                'example' => "add_filter('dashboard_page_data', function (\$data, \$user) { return \$data; });",
            ],

            // ========================================
            // EMAIL FILTERS
            // ========================================
            'shipment_should_notify_customer' => [
                'description' => 'Return false when an integration owns a shipment notification. Cannot override notify_customer=false. Runs after commit before the email is claimed.',
                'parameters' => ['$should_notify', '$shipment'],
                'example' => "add_filter('shipment_should_notify_customer', function (\$send, \$shipment) { return \$send; });",
            ],
            'email_notification_data' => [
                'description' => 'Modify the data passed to a notification email',
                'parameters' => ['$data', '$type', '$user'],
                'example' => "add_filter('email_notification_data', function (\$data, \$type, \$user) { return \$data; });",
            ],
            'should_send_email' => [
                'description' => 'Return false to stop a notification email from being sent',
                'parameters' => ['$should_send', '$type', '$user', '$data'],
                'example' => "add_filter('should_send_email', function (\$should_send, \$type, \$user, \$data) { return \$should_send; });",
            ],
            'email_mailable_class' => [
                'description' => 'Supply a Mailable class for a custom notification type',
                'parameters' => ['$mailable_class', '$type', '$data'],
                'example' => "add_filter('email_mailable_class', function (\$mailable_class, \$type, \$data) { return \$mailable_class; });",
            ],

            // ========================================
            // REPORT FILTERS
            // ========================================
            'report_data_sources' => [
                'description' => 'Register extra report builder data sources',
                'parameters' => ['$sources'],
                'example' => "add_filter('report_data_sources', function (\$sources) { \$sources['my_source'] = ['label' => 'My source', 'columns' => []]; return \$sources; });",
            ],
            'report_query_{source}' => [
                'description' => 'Return the rows (a Collection) for a plugin-registered report data source',
                'parameters' => ['$rows', '$organization_id', '$columns', '$filters', '$sort'],
                'example' => "add_filter('report_query_my_source', function (\$rows, \$organization_id, \$columns, \$filters, \$sort) { return collect(); });",
            ],

            // ========================================
            // OUTBOUND WEBHOOK FILTERS
            // ========================================
            'webhook_should_deliver' => [
                'description' => 'Return false to skip one subscribed webhook for one event (nothing is logged or sent for it). $payload is the full envelope [id, event, timestamp, organization_id, data]',
                'parameters' => ['$deliver', '$webhook', '$event', '$payload'],
                'example' => "add_filter('webhook_should_deliver', function (\$deliver, \$webhook, \$event, \$payload) { return \$deliver; });",
            ],
            'webhook_delivery_request' => [
                'description' => 'Change an outbound webhook request before it is signed and sent: [body (string), headers, timeout]. Core signs the returned body, keeps the URL and its private-address checks, ignores its own and transport headers, and caps the timeout at 30 seconds',
                'parameters' => ['$request', '$delivery', '$webhook'],
                'example' => "add_filter('webhook_delivery_request', function (\$request, \$delivery, \$webhook) { \$request['headers']['X-Source'] = 'inventoros'; return \$request; });",
            ],
            'webhook_delivery_retry_policy' => [
                'description' => 'Set the tries and back-off (seconds) for an outbound webhook delivery when it is queued: [tries, backoff]. At most 10 tries; each back-off between 1 second and 24 hours',
                'parameters' => ['$policy', '$delivery', '$webhook'],
                'example' => "add_filter('webhook_delivery_retry_policy', function (\$policy, \$delivery, \$webhook) { return ['tries' => 3, 'backoff' => [30, 120]]; });",
            ],
        ];
    }

    /**
     * Get all hooks (both actions and filters).
     *
     * @return array{actions: array, filters: array} All hooks grouped by type
     */
    public static function getAllHooks(): array
    {
        return [
            'actions' => self::getActions(),
            'filters' => self::getFilters(),
        ];
    }
}
