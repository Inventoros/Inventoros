# Warehouses

Warehouses group storage locations. Stock lives in per-location bins (`product_location_stocks`), so a product's on-hand in a warehouse is the sum of its bins at that warehouse's locations. Products themselves are organization-wide catalogue items.

## Contents

- [Warehouse access](#warehouse-access)
- [Assigning users and the default warehouse](#assigning-users-and-the-default-warehouse)
- [Per-warehouse reorder points](#per-warehouse-reorder-points)
- [Capacity and utilisation](#capacity-and-utilisation)
- [Fulfilment priority](#fulfilment-priority)
- [Choosing a warehouse for a new order](#choosing-a-warehouse-for-a-new-order)

## Warehouse access

Who can see and act on which warehouse is decided in one place, `App\Services\WarehouseAccessService`, and every surface (web, REST, GraphQL, MCP) asks it.

| User | Warehouses they can access |
|---|---|
| Admin, or any role with `access_all_warehouses` | All of them, whatever their assignments |
| Assigned to one or more warehouses | Only those warehouses |
| No assignments, organization setting off (the default) | All of them (the behaviour before assignments were enforced) |
| No assignments, organization setting on | None |

The organization setting is "Restrict users to their assigned warehouses" on the Warehouses page. Changing it, in either direction, needs `manage_warehouse_users` and either admin rights or a role with `access_all_warehouses`, because it decides what every unassigned member can see. Anyone else gets a 403, including a member with no assignments who sees every warehouse only because the setting is off. Each change is recorded in the activity log as the security event `warehouse.access_policy_changed`, with the old and new value. It is off by default so upgrading never locks anyone out; only an explicit assignment narrows what a user sees.

`access_all_warehouses` is granted to the Administrator role (all permissions), the Manager system role, and the Inventory Manager and Read-Only Auditor permission set templates. An upgrade migration adds it to existing copies of those roles.

For a restricted user:

- **Locations**: lists show only locations in their warehouses; creating, editing or deleting a location outside them is refused. A location with no warehouse is outside every assignment. The same goes for location QR labels (printing one outside their warehouses is refused, bulk printing leaves those out), the location filters on the products and import/export pages, the location choices on the product forms (editing keeps the product's current location listed), and the dashboard's location count.
- **Stock adjustments**: must name a location in their warehouses (an adjustment without a location changes the organization-wide total). History, and the dashboard's stock movement chart, show only adjustments made at their locations. GraphQL `createStockAdjustment` and the MCP `adjust_stock` tool accept `location_id` for this.
- **Movement reports**: fixed pages, summaries, exports and custom reports use the viewing user's warehouse scope. Scheduled attachments use the owner's scope and are delivered only to recipients who can access every warehouse in that scope. An organization-wide attachment is not sent to a warehouse-restricted recipient.
- **Transfers**: visible and actionable when either end is in their warehouses; stock can only be sent from a location they can access (sending to another warehouse is allowed).
- **Stock audits**: only audits of a location in their warehouses; whole-organization audits (no location) are hidden and cannot be created.
- **Purchase order receiving**: goods are booked into each product's primary location, so a line can only be received when that location is in their warehouses.
- **Returns (RMA)**: a return belongs to the warehouses its goods go back to, which is the primary location of each line's product (where receiving the return restocks). A return is visible and can be approved, completed or rejected when any of its lines comes back to their warehouses; raising a return, or receiving one, needs every restocked line to land in their warehouses. The originating order is not used, because orders carry no location.
- **Shipments**: a shipment belongs to its ship-from warehouse. Creating one, buying or voiding its label, marking it shipped and downloading the label need that warehouse. Over REST (`GET /shipments`, `GET /shipments/{id}`, `GET /orders/{id}/shipments`), GraphQL (`shipments`, `Order.shipments`) and MCP (`list_shipments`), lists show only shipments from their warehouses and reading another one returns 403. A shipment with no warehouse is outside every assignment. The order page lists only the order's shipments from their warehouses, and offers only their warehouses to ship from.
- **Orders**: an order bound to a warehouse is visible only with access to that warehouse; an order with no warehouse is visible to everyone who may see orders. This is the rule approving, rejecting, cancelling and editing an order already applied. It covers the order list, the order and edit pages, the invoice (download, preview, email), the order exports, the orders on a customer's page, the dashboard's recent orders, global search, and over REST (`GET /orders`, `GET /orders/{id}`, `GET /orders/{id}/payments`, `GET /customers/{id}/orders`, `POST /orders/{id}/invoice/email`), GraphQL (`orders`, `order`) and MCP (`list_orders`, `get_order`, `email_order_invoice`, the recent orders resource). Updating such an order over REST (`PUT /orders/{id}`) or GraphQL (`updateOrder`) is refused too, even when only its details or status would change. So are payment changes on it: recording a payment or refund and voiding one, on the order page, over REST (`POST /orders/{id}/payments`, `POST /orders/{id}/refunds`, `POST /orders/{id}/payments/{payment}/void`) and MCP (`record_payment`). Marking pre-tracking orders paid only settles orders the user can see. Totals count the same orders: the dashboard's order count, pending orders, revenue and outstanding receivables, the receivables, sales analysis, profit margin and ABC analysis reports, and the open orders and orders in the last 30 days on the organizations overview (whose shipment count takes only shipments from their warehouses). Product and stock totals, such as stock value, low stock, dead stock, valuation and category performance, follow the catalogue and are not narrowed. So does the inventory turnover report, units sold and cost of goods included: its ratio needs sales and stock on the same basis, so it stays organization-wide.
- **Products**: the catalogue stays visible, but the per-location stock breakdown and per-warehouse levels show only their warehouses.

Denied requests return 403 (web and REST), an error (GraphQL), or a tool error (MCP).

## Assigning users and the default warehouse

The warehouse edit page has a **User access** section (`manage_warehouse_users`) that saves through `POST /warehouses/{warehouse}/users`. Users who are never restricted (admins, `access_all_warehouses`) are labelled "All warehouses". Saving an empty list removes every assignment. The member list is sent only to users who hold `manage_warehouse_users`. The warehouse page (and `GET /api/v1/warehouses/{id}`) names the assigned users; their email addresses need `view_users`.

The warehouse page and the warehouse list have **Make default** (`edit_warehouses`). The default warehouse is preselected for new orders.

## Transfers and the primary location

Completing a transfer changes a product's primary location only when the transfer leaves none of the product there: the source was the primary location and its bin is now empty. The primary location then becomes the destination. A partial transfer, a transfer from any other location and a variant line leave it unchanged. Receipts, returns and work order output are booked into the primary location by default.

## Per-warehouse reorder points

The product page's **Stock by warehouse** table shows on-hand per warehouse and lets `edit_products` users set min stock, reorder point, reorder quantity and max stock per warehouse (`warehouse_reorder_points`).

- A warehouse with a row is tracked on its own: its on-hand is compared with its thresholds. A blank field inherits the product-level value.
- A warehouse with no row is not tracked separately; the product-level thresholds keep applying to the product's total stock.
- `Product::lowStock()` and `Product::needsReorder()` match a product that is low or due in total **or** in any warehouse with its own thresholds, so the low-stock filter and report, `inventory:check-reorder-points`, and the dashboard's reorder suggestions all pick it up.
- `ReorderService::suggestedQuantity()` orders what the short warehouses need (each warehouse's reorder quantity, or the gap up to its max stock), still never below the supplier's minimum order. `ReorderService::warehouseShortfalls()` lists them.

Generated draft purchase orders use the supplier's currency, with the organization currency as fallback. Automatic checks skip products already covered by outstanding lines on draft, sent or partially received orders; a fully received line no longer blocks replenishment. Products sold by variant require an explicit variant SKU selection on the purchase order form, available through **Choose variants** on reorder suggestions. Aggregate product demand cannot decide which sizes or colours to buy. Warehouse thresholds count active variant bins for those products.
- When a bin change takes a warehouse across its own minimum, stock managers who can access that warehouse get an in-app "Low stock in {warehouse}" alert (type `warehouse_low_stock`, hook `warehouse_low_stock_alert`). The product-level low-stock alert and email are unchanged.

## Capacity and utilisation

Warehouses and locations have an optional capacity in units. The warehouse page shows utilisation as on-hand divided by the warehouse's capacity, or by the sum of its locations' capacities when only those are set. Capacity is informational: nothing is refused for being over it.

## Fulfilment priority

When stock is consumed (orders, work orders, reconciliation), `ProductLocationStockService::consume()` drains bins in the highest-priority warehouse first (higher `priority` wins; a location with no warehouse counts as 0). Within equal priority the product's primary location goes first, then the fullest bins. With every warehouse at the same priority the order is exactly what it was before.

An order that names a warehouse (`orders.warehouse_id`) draws its lines from that warehouse's bins first, in the same order among themselves (primary location, then the fullest bin). Only when they run out does the rest come from the other bins in the priority order above, so an order never fails for being short in its own warehouse. An order with no warehouse, or one whose warehouse holds none of the product, drains purely by priority. Cancelling or editing an order still returns its units to the product's primary location.

## Choosing a warehouse for a new order

The new order form has a **Warehouse** field listing the active warehouses the user can access. It starts on the warehouse they are working in, then the default warehouse, then the first one listed; a warehouse they cannot access is never preselected.

Once the order has lines, **Compare warehouses** (needs `create_orders` and `view_products`) shows, for each accessible active warehouse, whether it can fill every line from its own bins, what is short, what is already on its way in transfers, and which bin transfers from the user's other warehouses would cover the rest. Warehouses are ranked by the units that neither their bins nor a suggested transfer can cover, then by the units they are short, then by priority; at most 10 are shown. **Use warehouse** sets the order's warehouse; users with `transfer_stock` can open a suggested transfer in a new tab, filled in and showing the source bin's stock.

- Lines for the same SKU are added together. A kit line counts as its components, as the order would take them, so a component sold on its own and in a kit shares one balance.
- Available means on hand minus reservations, in the bin and for the SKU overall. Stock in transit is shown but not counted as available.
- The plan is a snapshot. It reserves and moves nothing, and it is cleared when the lines change. The saved order still draws its warehouse's bins first and then the others, as described above. A serial- or batch-tracked product can still be refused on save when its units are in warehouses the user cannot access.

The same plan is available over REST (`POST /api/v1/orders/fulfillment-plan`) and MCP (`plan_order_fulfillment`).
