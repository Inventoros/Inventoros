Inventoros provides REST and GraphQL access to products, stock, orders, customers and other inventory resources. Staff provisioning is available through REST.

## Endpoints at a glance

- REST: `{your-host}/api/v1`
- GraphQL: `{your-host}/graphql`
- OpenAPI 3.1 spec and interactive docs: `{your-host}/docs/api` (sign-in required outside local development unless `API_DOCS_PUBLIC=true`)
- Auth: Sanctum bearer token (the same tokens work for REST, GraphQL and the [MCP server](mcp-server))

`{your-host}` matches the `APP_URL` value in your `.env` (for example `http://localhost` or `https://inventoros.example.com`).

## Authentication

Inventoros uses Laravel Sanctum personal-access tokens. Every request (except `POST /api/v1/login`) must include the bearer token:

```text
Authorization: Bearer {your-token}
```

Get a token by logging in:

```bash
curl -X POST "${APP_URL}/api/v1/login" \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json' \
  -d '{"email":"you@example.com","password":"...","device_name":"my-app"}'
```

If the account has two-factor authentication turned on, also send `code` (the current authenticator code) or `recovery_code`; without one the login is a `422`. To get a token for another organization you belong to, send its `organization_id` (the default is your home organization).

The response contains the `token` (with `token_type: "Bearer"` and a short `user` object), shown only once. Store it securely. A login token is not limited to a list of abilities: it carries the user's full permissions in the organization it was issued for. It expires after 30 days (`expires_at` in the response); sign in again for a new one. Operators can change the lifetime with `API_LOGIN_TOKEN_DAYS`. Tokens issued before 3.1.5 keep the expiry they had.

You can also create tokens in the app under **Settings > API tokens**. There you name the token and tick the permissions it may use, chosen from the permissions you hold; the token is shown once. **Read-only** ticks every permission that only looks, and a token expires after 30, 90 or 365 days; the form picks 90, and **Never** is still a choice. When the token is shown, the page says when it expires. The same page lists your tokens with when each was last used and when it expires, and revokes them. A token minted from another token shows which one, and revoking a token says how many tokens minted from it go too.

Token management endpoints:

- `POST /api/v1/login`. Issue a new token (rate-limited 5/min/IP). After 20 wrong passwords for one email within an hour, counted together with the web sign-in and whatever the address, login for that email returns `429` with `Retry-After` until the hour is up. A completed password reset or `php artisan inventoros:unlock-sign-in <email>` clears it. Unlike the web sign-in, where a browser that has signed in to the account since 3.1.5 is not held by this limit, API login has no such exemption: anyone who knows the account's email can stop `/login` from issuing tokens for it by sending wrong passwords. Scripts and integrations should therefore not sign in with `/login` again and again; give them a long-lived token created under **Settings > API tokens** instead.
- `POST /api/v1/logout`. Revoke the current token and every token minted from it.
- `GET /api/v1/user`. Get the authenticated user, their organization, every organization they belong to, and their permissions.
- `POST /api/v1/tokens`. Create a named token with optional `abilities` (permission names). A new token is never broader than the token creating it or the user's own permissions, and only admins may request the `*` wildcard. Send `expires_in_days` (30, 90 or 365; default 90) to choose when it expires. A new token never outlives the token creating it: if the calling token expires sooner, the new one expires at the same moment. The response includes `expires_at`.
- `DELETE /api/v1/tokens/{tokenId}`. Revoke one of your tokens by id, and every token minted from it.

A token minted with `POST /api/v1/tokens` by another token is revoked with that token, however it is revoked (`DELETE /api/v1/tokens/{tokenId}`, logout, or **Settings > API tokens**), and so are tokens minted from it in turn. Tokens created in **Settings > API tokens** and tokens from before 3.2.5 have no parent token and are not affected. Create a long-lived integration token in **Settings > API tokens**, not from a token you plan to revoke.

## Multi-tenancy

Every record carries an `organization_id`, and the API scopes each request to the organization the token was issued for. A user who belongs to several organizations needs a token per organization (see `organization_id` on login). Cross-organization access returns `404 not_found`, never `403`, so the existence of other organizations' resources is never leaked.

## Permissions

Routes are guarded by `api.permission:` middleware, one permission per verb (read, create, edit, delete). The token's user must hold the permission, and when the token was created with a list of abilities the token must include it too, so a read-only token stays read-only even for an admin. Permissions by resource:

- Products: `view_products`, `create_products`, `edit_products`, `delete_products`; stock moves `manage_stock`
- Categories: `manage_categories`; locations: `manage_locations`; stock adjustments and work orders: `manage_stock`
- Customers: `view_customers`, `create_customers`, `edit_customers`, `delete_customers` (a customer's orders also need `view_orders`)
- Orders: `view_orders`, `create_orders`, `edit_orders` (also emailing the invoice), `delete_orders`, `approve_orders`
- Payments: `view_payments`, `record_payments` (payments, refunds and voids); shipments: `view_shipments`, `create_shipments`
- Returns: `manage_returns`
- Stock transfers: `transfer_stock`
- Stock audits: `view_stock_audits` or `manage_stock_audits` to read, `create_stock_audits` to create, `manage_stock_audits` to start, count and complete
- Suppliers and purchase orders: `view_suppliers`, `create_suppliers`, `edit_suppliers`, `delete_suppliers`, `view_purchase_orders`, `create_purchase_orders`, `edit_purchase_orders`, `delete_purchase_orders`, `receive_purchase_orders`, `override_purchase_order_exchange_rate`
- Warehouses: `view_warehouses`, `create_warehouses`, `edit_warehouses`, `delete_warehouses`
- Approvals: deciding needs the matching `approve_purchase_orders`, `approve_stock_adjustments`, `approve_stock_transfers` or `approve_orders`
- Users: `view_users`, `create_users`, `edit_users`; webhooks: `manage_organization`
- Organization members and invitations require `manage_members`. Assigning warehouses also requires `manage_warehouse_users`.
- Saved reports: `view_reports`; permission sets: `view_roles`, `create_roles`, `edit_roles`, `delete_roles`

A request lacking the required permission returns `403 forbidden`.

An order's `invoice_sent_to` is `null` when it is the linked customer record's address and the user and token do not hold `view_customers`. The response to `POST /orders/{id}/invoice/email` with a `to` always shows the address that was typed. The order's own `customer_email` is order data and always shows.

A product embedded in another record (order, purchase order, stock adjustment, stock audit and transfer lines, a supplier's `products`) carries the full product record only when the user and the token both hold `view_products`. Otherwise it has `id`, `name` and `sku` (a line's `variant`: `id`, `title` and `sku`). GraphQL follows the same rule. So do the web pages for suppliers, purchase orders (including receiving), transfers, stock adjustments, returns and the stock movement report, for users without `view_products` (a supplier's page keeps its own terms for each product).

A purchase order's `supplier` carries the supplier's full record only when the user and the token both hold `view_suppliers`. Otherwise it has `id`, `name`, `code` and `currency`, plus `email` when the user and token hold `edit_purchase_orders` (the permission that sends purchase orders). The purchase order pages follow the same rule. A purchase order's `sent_to`, normally the supplier's email, is left out under the same condition as that email.

## Rate limits

- Default: 60 requests per minute per user (or per IP if anonymous), keyed across the entire `/api/v1/*` group. `POST /graphql` uses the same limiter.
- `POST /api/v1/login`: 5 requests per minute per IP.

Exceeded limits return `429 Too Many Requests` with a `Retry-After` header. Successful responses include `X-RateLimit-Limit` and `X-RateLimit-Remaining`.

## Pagination

List endpoints return Laravel's standard envelope:

```json
{
  "data":  [],
  "links": { "first": "...", "last": "...", "prev": null, "next": "..." },
  "meta":  { "current_page": 1, "from": 1, "last_page": 3, "per_page": 15, "to": 15, "total": 42 }
}
```

Two query params apply to every paginated list endpoint:

- `per_page`, items per page (default 15, max 100)
- `page`, page number (1-indexed)

Most lists also accept `search`, `sort_by`, and `sort_dir` (`asc` or `desc`, default `desc`).

A few lists differ. `GET /warehouses` and `GET /work-orders` return Laravel's plain paginator, with `current_page`, `per_page`, `total` and the page links at the top level next to `data`. `GET /shipments` and `GET /orders/{id}/shipments` return `data` with a short `meta` (`current_page`, `per_page`, `total`, `last_page`) and no `links`. Small nested lists (product options, variants and components, order payments, approvals, permission sets) are not paginated. `GET /reports` (saved reports) is paginated like the other lists, with `data`, `links` and `meta`.

## Error envelope

Errors raised by Inventoros return JSON with this shape:

```json
{
  "message": "Human-readable summary",
  "error":   "machine_readable_code"
}
```

Some errors come straight from the framework and carry only a `message`: a missing or invalid token (`401`, `"Unauthenticated."`), a rate limit (`429`), and a warehouse restriction (`403`). Validation errors (`422`) carry `message` and the standard Laravel `errors` map. An id in the request body that belongs to another organization is a validation error. Common codes: `unauthenticated`, `forbidden`, `not_found`, `insufficient_stock`, `invalid_status`, `already_processed`, `missing_recipient`, `has_orders`, `cannot_send`, `cannot_receive`, `cannot_cancel`.

## Resources

All paths are relative to `/api/v1`. See the OpenAPI spec for full schemas:

- Auth: login / logout / user / token CRUD
- Products: CRUD, plus nested options, variants, components, batches, serials. `verify_serial_scan` (`required`, `optional` or `null`, which means required) says whether Verify at the scan station asks for the serial of a serial-tracked product or also accepts its plain barcode (`optional`); any other value is a `422`. GraphQL `Product`, `createProduct` and `updateProduct` have it too. An update cannot change `tracking_type` while the product has stock (its own or on a variant) or serial or batch records: that is a `422` on `tracking_type` (a GraphQL error), and so is `null`. Sending the current value again is accepted. `PUT /products/{p}/batches/{id}` renames a batch (`batch_number`, unique on the product) or changes its `notes`
- Categories, Locations, Warehouses: CRUD
- Orders: CRUD with line items; stock is decremented when the order is created. Plus `approve`, `reject` and `invoice/email`. Optional line and order discounts; totals are always computed on the server
- Order fulfillment plan: `POST /orders/fulfillment-plan` (needs both `create_orders` and `view_products`) compares the warehouses the caller can access for an order before it is created. See below
- Order payments: `GET /orders/{id}/payments` (`view_payments`), `POST /orders/{id}/payments`, `POST /orders/{id}/refunds` and `POST /orders/{id}/payments/{payment}/void` (`record_payments`). Payment changes on an order bound to a warehouse the caller cannot access return `403`
- Customers: CRUD plus `GET /customers/{id}/orders`
- Returns (RMA): list, show, create, then `approve`, `receive` (restocks), `complete` or `reject`
- Stock Transfers: list, show, create, then `ship`, `complete` (moves stock between location bins) or `cancel`
- Shipments: `GET /shipments`, `GET /shipments/{id}`, `GET /orders/{id}/shipments`, create with `POST /orders/{id}/shipments` (manual or EasyPost), then `rates`, `buy-label`, `void-label`, `ship` (`view_shipments` / `create_shipments`; see [Shipping & Carriers](shipping))
- Stock Adjustments: list, show, and record signed deltas with a `type` (`manual`, `count`, `damage`, `return`, `transfer`) and an optional reason. When the organization's approval rules cover an adjustment it is held for approval and the response is `202` with `status: "pending_approval"`
- Stock Audits: list, show, create, `start`, `items/{item}/count`, `complete` (books recount adjustments)
- Delayed audit counts: send the item's `count_revision` as `expected_revision` to the count endpoint. A changed count returns HTTP `409` with `error: "stale_count"`; fetch and review the latest evidence before retrying. Omitting the token retains the existing unconditional write behavior.
- Suppliers: CRUD
- Purchase Orders: CRUD plus `send`, `mark-sent`, `receive`, `cancel` and `submit-for-approval`. `send` emails the PO to the supplier; `mark-sent` moves a draft to sent without emailing anyone, for orders placed another way. Both refuse a draft that still needs approval. Create, update and receive accept at most 500 `items` per request. A purchase order created in the web app with more than 500 lines cannot have all its lines replaced or received in one API call; receive it in batches of up to 500 lines, or edit it in the web app.
- Purchase orders in a currency other than the organization's carry an exchange rate snapshot (`exchange_rate`, `exchange_rate_from`, `exchange_rate_to`, `exchange_rate_provider`, `exchange_rate_effective_date`, `exchange_rate_retrieved_at`, `exchange_rate_source`, `exchange_rate_set_by`, `exchange_rate_locked_at`) and `converted_subtotal`, `converted_tax`, `converted_shipping`, `converted_total`; every PO also returns `organization_currency` and `organization_currency_total`. The same fields are on the GraphQL `PurchaseOrder` type. Create and update accept an optional `exchange_rate_mode` (`auto`, `manual`, `confirm`) and `exchange_rate`; `manual` and `confirm` need `override_purchase_order_exchange_rate`. See [Exchange rates](#exchange-rates).
- Purchase order lines accept `tax_rate` (a percent such as `27` or `5`) or, without a rate, a `tax` amount, with the same rules as sales order lines: the server computes a rated line's tax on its net (quantity x unit cost; unit costs are always net), rounding each rate's tax once to the cent, and ignores any `tax` sent with the rate. A line is never taxed from the product's `tax_rate` unless you send it. On update, a line with an `id` that sends neither `tax_rate` nor `tax` keeps its rate or amount. The PO's `tax` is the line taxes plus the PO-level `tax`; a non-zero PO-level `tax` alongside any rated line is a `422` on `tax`. Shipping is never taxed. Responses carry each line's `tax_rate` and `tax` (`total` is subtotal plus tax) and, with lines loaded, the PO's `tax_breakdown` per rate with the amounts in the organization currency. GraphQL `PurchaseOrderItemInput` and `PurchaseOrderItem` have `tax_rate` (and the input `tax`).
- Approvals: `GET /approvals` (what the caller may decide), `GET /approvals/mine` (the caller's own requests), and `POST /approvals/{type}/{id}/approve` or `/reject` for a `purchase_order`, `stock_adjustment`, `stock_transfer` or `sales_order` (needs the matching `approve_*` permission; rejecting needs notes). Approving a scan station move (`complete_on_approval: true`) also completes its transfer: the answer says `Request approved and completed`, with `transfer_status: completed`; when it cannot be, the answer is `422` `invalid_state` with the reason and the request keeps waiting. Each item also has `kind`: `approval`, or `review` for a scan station move booked at once in review-after mode. Approving a review answers `Review acknowledged`; rejecting it moves the goods back with a second transfer and answers `Rejected and reversed by transfer ST-…`, with that number in `reversal_transfer`. When the goods can no longer be moved back the answer is `422` `invalid_state` with the reason and the review stays pending. The GraphQL approval item has the same `kind` and `reversal_transfer` fields
- Work Orders: list, show, create, then `start`, `complete`, `cancel`, and delete while draft or cancelled. Variants, serial and batch allocation, tracked output and kits are described in the Work Orders section
- Webhooks: CRUD, `regenerate-secret` and `deliveries`. The signing secret is returned only on create and regenerate
- Users: list, show, create and update, with the same role-assignment guards as the web app
- Barcode lookup: `GET /barcode/{code}` resolves a barcode, SKU, batch number, serial number or location code to a product, variant or location. A batch or serial match returns the product with `batch` or `serial` filled in (both are `null` otherwise)
- Permission Sets: CRUD plus `GET /permission-sets/categories`
- Saved Reports: CRUD plus `GET /reports/{id}/export`

Users assigned to specific warehouses only see and act on locations, stock adjustments, stock audits, stock transfers (either end), returns (by where their goods are restocked), shipments (by their ship-from warehouse), orders bound to a warehouse (orders with no warehouse stay visible) and purchase order receiving in those warehouses, over REST and GraphQL alike; anything else returns `403`. Admins and roles with `access_all_warehouses` are never restricted.

### Organization members and invitations

Use these endpoints to manage staff access in the organization the token was issued for. Both lists support `page` and `per_page`.

| Method and path | Behavior |
| --- | --- |
| `GET /organization/members` | List home and added members, their roles and their warehouses visible to the caller. Use `search` to filter by name or email. |
| `POST /organization/members` | Add a colleague by `user_id` and `role`, with optional `role_ids` and `warehouse_ids`. The colleague must belong to another organization where you hold `manage_members`. |
| `PATCH /organization/members/{user}` | Send the complete `role_ids` list, including `[]` to clear it. For an added member, you may also send a new base `role`. Omit `warehouse_ids` to keep warehouse assignments. |
| `DELETE /organization/members/{user}` | Withdraw an added member. Their roles, warehouse assignments and tokens for this organization are removed immediately. |
| `GET /organization/invitations` | List pending invitations, newest first. Each entry contains its `id`, `email`, `name`, `role`, `created_at` and `expires_at`. |
| `POST /organization/invitations` | Send `email` and `role`, with optional `name`, `role_ids` and `warehouse_ids`. New addresses and existing accounts outside this organization receive the same `201` response with a message. The recipient gains access on acceptance. |
| `DELETE /organization/invitations/{invitation}` | Revoke a pending invitation. An expired, accepted, revoked or foreign invitation returns `404`. |

Base roles are `admin`, `manager` and `member`. Granting `admin` or `manager` requires an administrator with a full-access token. Other role grants are limited to permissions held by both the user and the token. Use the Users endpoints to change a home user's base role. Organization creation is available in the web app.

## Examples

### List low-stock products

```bash
curl -G "${APP_URL}/api/v1/products" \
  -H "Authorization: Bearer ${TOKEN}" \
  -H "Accept: application/json" \
  --data-urlencode "low_stock=1" \
  --data-urlencode "per_page=25"
```

### Create an order

```bash
curl -X POST "${APP_URL}/api/v1/orders" \
  -H "Authorization: Bearer ${TOKEN}" \
  -H "Content-Type: application/json" \
  -d '{
    "customer_name": "Acme Corp",
    "currency": "USD",
    "items": [
      { "product_id": 42, "quantity": 2 },
      { "product_id": 99, "quantity": 1, "unit_price": 49.95 }
    ]
  }'
```

Discounts are optional. Each line may carry `discount_type` (`percent` or `fixed`) and `discount_value`, and so may the order. A line discount comes off that line's quantity times unit price; the order discount then comes off the merchandise net of line discounts. Discounts are applied before tax and never reduce tax or shipping, so the tax you send should be computed on the discounted amounts. The response's `discount_amount` is the whole discount, so `subtotal - discount_amount + tax + shipping = total`. A discount larger than the amount it applies to, or a percentage over 100, is a `422`.

Line tax can be sent as an amount (`tax`) or as a rate (`tax_rate`, a percent such as `27` or `5.5`). With a rate the server computes the tax: the line's taxable amount is its net after its own discount, less its share of the order discount (shared across all lines in proportion to their nets), the tax for each rate is rounded once to the cent and split back across that rate's lines, and any `tax` sent with the rate is ignored. A line without a rate keeps the amount you send, exactly as before, and a line is never taxed from the product's own `tax_rate` unless you send it. The order's `tax` is the sum of its line taxes; responses carry each line's `tax_rate` and `net_amount` and the order's `tax_breakdown` per rate.

An order is in the organization's currency unless you send `currency`. A line without `unit_price` is priced in the order's currency: the product's own price when the order is in the product's currency, otherwise the product's price for that currency (the per-currency prices on the product; a variant with a price of its own has none). If the product has no price in the order's currency the line is a `422` on `items.N.unit_price`; send a `unit_price` for it.

Money is kept to the cent. Unit prices, taxes, shipping, discount values (fixed amounts and percentages alike, so `12.5` is fine and `12.345` is not) and payment amounts accept at most two decimal places; more is a `422` rather than a silent rounding. Computed figures (line totals, percentage discounts) are rounded half up to the cent.

### Record a payment

Partial payments are fine; a payment above the balance due is rejected unless `allow_overpayment` is `true`, and cancelled orders take no payments.

```bash
curl -X POST "${APP_URL}/api/v1/orders/1234/payments" \
  -H "Authorization: Bearer ${TOKEN}" \
  -H "Content-Type: application/json" \
  -d '{ "amount": 50.00, "method": "card", "reference": "ch_123" }'
```

`method` is one of `cash`, `card`, `bank_transfer`, `cheque`, `other`. The order then reports `amount_paid`, `balance_due` and `payment_status` (`unpaid`, `partial`, `paid`, `overpaid`, `refunded`, or `untracked` for orders from before payment tracking that have no payments yet), visible to tokens with `view_payments`. The responses to recording, refunding and voiding include that position (and, for a void, the voided row) only when the user and token also hold `view_payments`; otherwise the order is `id` and `total` and a void returns the payment's `id` and `voided_at`. Refunds cannot exceed what was paid. Payments are never edited or deleted, only voided, and each change fires a `payment.recorded` or `payment.voided` webhook.

### Adjust stock

```bash
curl -X POST "${APP_URL}/api/v1/stock-adjustments" \
  -H "Authorization: Bearer ${TOKEN}" \
  -H "Content-Type: application/json" \
  -d '{
    "product_id": 42,
    "quantity": -3,
    "type": "damage",
    "reason": "Dropped pallet"
  }'
```

### JavaScript (fetch)

```javascript
const APP_URL = "https://your-host";
const TOKEN   = "1|paste-your-token-here";

const api = (path, init = {}) =>
  fetch(`${APP_URL}/api/v1${path}`, {
    ...init,
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
      Authorization: `Bearer ${TOKEN}`,
      ...(init.headers || {}),
    },
  }).then(async (r) => {
    const body = await r.json().catch(() => ({}));
    if (!r.ok) throw Object.assign(new Error(body.message), { status: r.status, body });
    return body;
  });

const { data: products } = await api("/products?low_stock=1");
```

### PHP (Laravel Http client)

```php
use Illuminate\Support\Facades\Http;

$client = Http::baseUrl(config('services.inventoros.url').'/api/v1')
    ->withToken(config('services.inventoros.token'))
    ->acceptJson();

$products = $client->get('products', [
    'search'   => 'widget',
    'per_page' => 25,
])->throw()->json('data');

$order = $client->post('orders', [
    'customer_name' => 'Acme Corp',
    'currency'      => 'USD',
    'items'         => [
        ['product_id' => 42, 'quantity' => 2],
    ],
])->throw()->json('data');
```

### Receive a return

```bash
curl -X POST "${APP_URL}/api/v1/returns" \
  -H "Authorization: Bearer ${TOKEN}" \
  -H "Content-Type: application/json" \
  -d '{"order_id": 1042, "type": "return", "reason": "Damaged in transit",
       "items": [{ "order_item_id": 5531, "quantity": 2, "condition": "damaged", "restock": false }]}'

curl -X POST "${APP_URL}/api/v1/returns/17/approve" -H "Authorization: Bearer ${TOKEN}"
curl -X POST "${APP_URL}/api/v1/returns/17/receive" -H "Authorization: Bearer ${TOKEN}"
```

Until a return is received you can change each line's restock flag and condition. Send only the fields you want to change; a line that is not on the return is a validation error, and a received, completed or rejected return answers 422 with `invalid_status`:

```bash
curl -X PATCH "${APP_URL}/api/v1/returns/17/items" \
  -H "Authorization: Bearer ${TOKEN}" \
  -H "Content-Type: application/json" \
  -d '{"items": [{ "id": 88, "restock": true, "condition": "used" }]}'
```

## Webhook events

Subscribe a URL to any of these events under **Settings > Webhooks** or with `POST /api/v1/webhooks`. Each delivery is signed with HMAC-SHA256 of the request body using the webhook's secret, sent in the `X-Webhook-Signature` header (alongside `X-Webhook-Event` and `X-Webhook-Delivery`), and fires only after the change is committed. Active plugins can register events of their own.

Each webhook created, changed or deleted, under Settings or over the API, is recorded in the activity log as a security event (`webhook.created`, `webhook.updated`, `webhook.deleted`) with who did it and the events. Because the activity log can be read by roles that cannot see webhooks, the URL is shortened to its scheme, host and port (a path becomes `/…` plus a short hash that tells two paths apart; user name, password, query string and fragment are dropped), and a change says whether the URL changed. The signing secret is never recorded: a regenerated secret shows only as `secret` in the list of changed fields.

Delivery requires the PHP cURL extension with libcurl 7.59 or newer and direct
outbound access to a public HTTP/HTTPS receiver. Each attempt validates the
receiver's DNS addresses and pins that answer for its connection, while keeping
the original hostname for TLS certificate verification. Private, reserved and
multicast destinations are rejected. Redirects and environment HTTP proxies are
disabled for webhook delivery so they cannot bypass the checked destination.
An empty DNS answer fails the attempt in every environment; the normal retry
policy applies. Local testing should use HTTP fakes and an injected
`PublicHostResolver`, rather than an internal receiver or permissive DNS fallback.

| Group | Events |
| --- | --- |
| Product | `product.created`, `product.updated`, `product.deleted`, `product.low_stock`, `product.out_of_stock` |
| Order | `order.created`, `order.updated`, `order.status_changed`, `order.approved`, `order.rejected` |
| Payment | `payment.recorded`, `payment.voided` (a refund is a recorded payment of type `refund`) |
| Shipment | `shipment.created`, `shipment.delivered` |
| Stock | `stock.adjusted` |
| Purchase order | `purchase_order.created`, `purchase_order.received`, `purchase_order.cancelled` |
| Customer | `customer.created`, `customer.updated`, `customer.deleted` |
| Return | `return.created`, `return.received` |
| Stock transfer | `transfer.created`, `transfer.completed` |
| Work order | `work_order.completed` |
| Stock audit | `stock_audit.completed` |

### Verifying deliveries and refusing replays

Every delivery attempt also carries:

| Header | Value |
| --- | --- |
| `X-Webhook-Timestamp` | Unix time in seconds when this attempt was signed. Each retry gets a new one. |
| `X-Webhook-Signature-V2` | Hex HMAC-SHA256 of `{timestamp}.{body}`: the `X-Webhook-Timestamp` value, a literal `.`, then the raw request body, keyed with the webhook's secret. |

`X-Webhook-Signature` is unchanged (HMAC-SHA256 of the body alone), so existing receivers keep working. It does not cover a time, so a captured delivery would still verify if sent again. To refuse replays, verify the V2 signature instead:

1. Read the raw request body before any JSON parsing.
2. Reject the request if `X-Webhook-Timestamp` is not an integer or is more than 5 minutes from your clock.
3. Compute `HMAC-SHA256(secret, timestamp + "." + body)` as lowercase hex and compare it with `X-Webhook-Signature-V2` in constant time.
4. Optionally remember `X-Webhook-Delivery` ids seen within the window and ignore repeats. Retries of one delivery share its id.

```php
$body = file_get_contents('php://input');
$timestamp = $_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'] ?? '';
$signature = $_SERVER['HTTP_X_WEBHOOK_SIGNATURE_V2'] ?? '';

$fresh = ctype_digit($timestamp) && abs(time() - (int) $timestamp) <= 300;
$expected = hash_hmac('sha256', $timestamp.'.'.$body, $secret);

if (! $fresh || ! hash_equals($expected, $signature)) {
    http_response_code(401);
    exit;
}
```

## GraphQL

The same data is available via GraphQL at `POST /graphql` (`GET` is accepted too, for queries only; a mutation sent over `GET` is refused), powered by `rebing/graphql-laravel`. Authentication is the same Sanctum bearer token. Use any GraphQL client (Apollo, urql, graphql-request, and so on).

Queries: `products`, `product`, `orders`, `order`, `suppliers`, `supplier`, `purchaseOrders`, `purchaseOrder`, `stockAdjustments`, `locations`, `categories`, `customers`, `customer`, `returnOrders`, `returnOrder`, `stockTransfers`, `stockTransfer`, `users`, `user`, `productVariants`, `shipments` and `pendingApprovals`.

Users are read-only over GraphQL. Orders carry their `shipments`, and their `payments`, `amount_paid`, `balance_due` and `payment_status` when the user and token hold `view_payments`.

Mutations: `createProduct`, `updateProduct`, `deleteProduct`, `createOrder`, `updateOrder`, `createStockAdjustment`, `requestStockAdjustmentApproval`, `createSupplier`, `updateSupplier`, `createCustomer`, `updateCustomer`, `createReturnOrder`, `approveReturnOrder`, `receiveReturnOrder`, `createStockTransfer`, `completeStockTransfer`, `transitionStockTransfer`, `createPurchaseOrder`, `updatePurchaseOrder`, `receivePurchaseOrder` and `decideApproval`.

Every field is gated like the matching REST route: the user must hold the permission and the token must allow it, so a scoped token is enforced the same way over GraphQL. Mutations call the same services as the web app and REST API, so a return received or a transfer completed over GraphQL restocks and moves bins exactly as it would anywhere else. List queries accept `limit` (default 50, max 100), except `pendingApprovals`, which takes none. The endpoint shares the REST rate limit of 60 requests per minute.

A mutation operation may contain at most 10 root fields, aliases included (`GRAPHQL_MUTATION_MAX_ROOT_FIELDS`); split larger batches across requests. An order takes at most 500 lines, over REST and GraphQL alike, the same as purchase orders, transfers and returns.

```bash
curl -X POST "${APP_URL}/graphql" \
  -H "Authorization: Bearer ${TOKEN}" \
  -H "Content-Type: application/json" \
  -d '{"query":"{ stockTransfers(status: \"pending\") { transfer_number from_location { name } to_location { name } items { quantity product { sku } } } }"}'
```

## Versioning

The current API is `v1`, served at `/api/v1`. Future incompatible changes will land at `/api/v2`; `v1` will continue to receive non-breaking additions.

## Order fulfillment plan

`POST /api/v1/orders/fulfillment-plan` compares warehouses for an order before it is created. Send `items` (1 to 100 lines, each with `product_id`, `product_variant_id` for a product sold by variant, and a positive integer `quantity`). It needs both `create_orders` and `view_products`, and returns up to 10 active warehouses the caller can access, ranked by how much of the order each can fill from its own bins, then by warehouse priority. Each candidate has `can_fulfill`, `missing_units` and `uncovered_units`, a line per SKU (`available`, `in_transit`, `shortfall`) and suggested bin transfers from the caller's other warehouses. Lines for the same SKU are combined. A kit line is planned through its components, as the order would take them, and those lines list the kit in `kit_skus`. Incoming stock is not counted as available, and product and bin reservations reduce what is available. The plan reserves and moves nothing; stock can change before the order is saved. The new order screen uses it to pick a warehouse or open a suggested transfer; MCP exposes `plan_order_fulfillment`.
