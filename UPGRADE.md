# Upgrade Guide

## Upgrading from v3.3.3 to v3.3.4

No migrations and no configuration changes.

- **API clients on a non-English install:** REST error messages the controllers write themselves
  (for example "Only draft purchase orders can be deleted") now come in the request's language,
  which is the install's default language unless the client sends another. A client that matches on
  the English text should match on the HTTP status and the `errors` field names instead. English
  installs are unchanged.
- **Warehouse-restricted users** now see dashboard tiles, the sales, profit margin and ABC analysis
  reports, the organizations overview and customer order counts for their own warehouses only.
  Nothing needs doing; tell those users their totals may be lower than before.
- **Plugins:** `ensureOwned($request, $model, 'Invoice')` in API controllers still answers
  "Invoice not found". Use `ensureOwnedOr404($request, $model, $message)` for a custom message.
- **Docker:** `docker-compose.prod.yml` now runs `ghcr.io/inventoros/inventoros:3.3.4`.

## Upgrading from v3.3.2 to v3.3.3

Run the migrations (`php artisan migrate --force`; the Docker image and the in-app updater do
this for you). Two add indexes, on `webhook_deliveries (webhook_id, created_at)` and
`(created_at)` and on `expiration` of `cache` and `cache_locks`; each index is skipped when the
table already has one on the same columns. The third adds `open_key` and a unique index to
`scan_sessions` and keys the sessions that are open, newest first. If one user had two open
sessions for the same document, the station resumes the newer one and the older one is left as
it is.

- **API, GraphQL and MCP currencies.** Orders and customers must use a currency listed under
  `supported` in `config/currencies.php` or the organization's own currency (**Settings >
  Organization > Regional Settings**); a purchase order may also use its supplier's currency.
  Any capitals are accepted and stored in capitals. Other codes were stored as sent and now get
  a 422 where they used to be created. The list is in the REST reference under
  `x-accepted-currencies`. To accept another code, add it to `supported` with its symbol and
  name (and `decimals` when it is not 2), then run `php artisan config:cache` if you cache the
  configuration. Updates replace `config/currencies.php`, so add the code again after each
  update. Customers and purchase orders that already have another code keep it when they are
  saved again.
- **Email addresses ignore capitals.** Signing in, password resets and the uniqueness check no
  longer depend on the capitals typed. Existing accounts are not changed: no address is
  rewritten and no accounts are merged. On SQLite and PostgreSQL two accounts may already have
  addresses that differ only in capitals (MySQL and MariaDB never allowed that). Each of them
  can still be edited keeping its address, and each signs in, and gets reset links, with the
  address typed exactly as stored; typed in other capitals it matches neither account. No
  other account can take such an address. To find them, run
  `SELECT LOWER(email), COUNT(*) FROM users GROUP BY LOWER(email) HAVING COUNT(*) > 1;` and
  give one of each pair another address.
- **Roles.** Before 3.3.3, saving a role on its edit page removed all its permission sets. If
  your roles use permission sets, check them under **Admin > Roles**; since 2.0.0 each
  removal is recorded in the activity log as a `role.updated` security event with
  `permission_sets_removed`.
- **Rate limits.** Each throttled route now counts under its own key, so the counters start
  from zero once after the update. Limits are unchanged. Plugins that use a plain
  `throttle:N,M` still share one counter with every other plain throttle; give them a third
  argument of their own, such as `throttle:60,1,my-plugin`.
- **Cycle counts.** Run times are now read and shown in the organization's time zone. Times
  stored before 3.3.3 cannot be told apart from times meant as UTC, so they are not converted:
  a schedule keeps running at the same moment, which the form now shows in local time. In an
  organization outside UTC, open each schedule under `/cycle-counts`, check the next run time
  and save it again if it is off.
- **API clients** may see other new 422s for values the database columns cannot hold, for
  duplicate location codes and for deleted products in request bodies (see the changelog), and
  translated work order and purchasing errors in the user's language. REST `status[]` filters now
  list rows with any of the values sent.
- **Imports.** Product and order CSV and XLSX imports no longer hold the file in memory, but each
  queued attempt still stops after 10 minutes; the installation guides have a size guide. An
  order import needs free space in `storage/framework/cache/laravel-excel` of up to six times
  the upload.
- **Plugins:** `StockAuditReadService::RELATIONS` is deprecated; use
  `StockAuditReadService::relations()`, which also names archived products, variants and
  locations.
- **Docker:** `docker-compose.prod.yml` now runs `ghcr.io/inventoros/inventoros:3.3.3`. If `.env`
  sets `INVENTOROS_IMAGE`, change it to that tag.

## Upgrading from v3.3.1 to v3.3.2

No migrations and no configuration changes.

- **Source installs:** run `composer install`; exports now use openspout/openspout. It needs no
  new PHP extensions.
- **`EXCEL_CACHE_DRIVER=batch`** is no longer needed for product, order or user exports; it still
  applies to imports, report exports and the activity log export.
- **Plugins and custom code:** `items()` on `Order`, `PurchaseOrder` and `Shipment` is now ordered
  by id. Code that needs another order must call `reorder()` first. That covers `orderBy`, `latest`,
  `oldest` or `orderByDesc` chained on these relations or added in an eager-load closure,
  `lazyByIdDesc` and `chunkByIdDesc`, and `groupBy`, `distinct()->pluck()` or raw aggregate selects
  (PostgreSQL and strict MySQL reject those without `reorder()`). Plain `count`, `sum`, `max`,
  `exists`, `withCount` and `whereHas` are unaffected.
- **Docker:** `docker-compose.prod.yml` now runs `ghcr.io/inventoros/inventoros:3.3.2`. Images
  from 3.3.2 on can be verified with `gh attestation verify`; GHCR may also list a
  `sha256-<digest>` tag that holds the attestation.

## Upgrading from v3.3.0 to v3.3.1

No migrations and no configuration changes. **Docker:** `docker-compose.prod.yml` now runs
`ghcr.io/inventoros/inventoros:3.3.1`.

## Upgrading from v3.2.7 to v3.3.0

Run the migrations (`php artisan migrate --force`; the Docker image and the in-app updater do
this for you). They add `approval_kind`, `reversal_transfer_id` and `undo_transfer_id` to
`stock_transfers`.

- **The scheduler now runs updates you start from the Updates page** when it is running with the
  same PHP version and OS user as the web server. On cPanel, make sure the cron entry for
  `schedule:run` uses the same PHP version as the site. To keep updates in the browser request,
  set `INVENTOROS_UPDATE_VIA_SCHEDULER=false`.
- **Updates and restores wait for running background jobs** (up to
  `INVENTOROS_UPDATE_DRAIN_SECONDS`, default 120 seconds) and refuse if they are still running.
  Try again once the queue is quiet.
- **Scripts that run `php artisan app:update`:** exit code 2 now also means jobs are running or an
  update is waiting for the scheduler.
- **Exports and order imports are not retried** after a failure; start them again.
- **Database minimums** in the docs are now MySQL 8.4, MariaDB 10.11 and PostgreSQL 15. Older
  servers keep working for now; plan an upgrade.
- **Review-after mode** is off; organizations keep "approve before" until an administrator
  changes it.
- **Docker:** `docker-compose.prod.yml` now runs `ghcr.io/inventoros/inventoros:3.3.0`.

## Upgrading from v3.2.6 to v3.2.7

Run the migrations (`php artisan migrate --force`; the Docker image and the in-app updater do
this for you). One adds an index on scan history.

- **Scripts that run `php artisan app:update`:** exit code 2 now means it refused to start (it
  was 1), and GitHub being unreachable exits 1 (it was 0). With `--restore --no-interaction`
  add `--force`.
- **Pre-update backups:** after each successful update only the three newest are kept. Backups
  made by the updater in 3.2.6 and earlier are named `backup_<date>.zip`, so they count as
  backups you took yourself and are never deleted automatically; remove them from the Updates
  page when you no longer need them.
- **Docker:** `docker-compose.prod.yml` now runs `ghcr.io/inventoros/inventoros:3.2.7` unless
  `INVENTOROS_IMAGE` in `.env` says otherwise. Files downloaded before 3.2.7 used `latest`;
  download the new file or set `INVENTOROS_IMAGE` to the release you want. `install.sh` needs
  `--allow-major` to move to a new major version.
- **SQLite:** the database now runs in WAL mode, which keeps `-wal` and `-shm` files next to
  it. On NFS or SMB set `DB_SQLITE_JOURNAL_MODE=delete`. Stop queue workers before
  `migrate:fresh` or `db:wipe` in development.
- **Health checks:** `/up` answers 500 while the database is unreachable.
- **Reports:** Created filters use the organization's time zone and order dates are calendar
  days, so saved and scheduled reports of organizations outside UTC may include slightly
  different rows.
- **Retention:** scan history is kept `SCAN_HISTORY_DAYS` days (default 180); failed jobs are
  deleted after 30 days.

## Upgrading from v3.2.5 to v3.2.6

Run the migrations (`php artisan migrate --force`; the Docker image and the in-app updater do
this for you). They add an index on `scan_sessions (organization_id, shipment_id)` and store
`verify_serial_substitution = false` for every existing organization.

- **Record free serials at Verify is off for your organizations.** Turn it on under
  **Settings > Organization > Scan station** if packers should be able to record a free serial
  they scanned in place of an assigned one. New organizations have it on.
- **Blind receipt of a variant kept in bins needs a location**, as products already did. A
  variant with no bins (and a product with no location) is still received without one.
- **Scanning a product sold by variant** to move it is refused; scan the variant instead.
- **Finished Verify sessions can change after Done:** recording the serial of an Unreadable unit
  from History updates the session summary (`without_serial`, `resolved_serials`). Scans and
  activity log entries are never rewritten.
- **New scan action** `resolve_serial` and its History route; plugins that list scan actions
  should expect it.
- **Plugins:** `TrackedStockAllocationService::applyScannedSerial()` takes an optional fourth
  `array $context = []`; existing calls are unaffected.

## Upgrading from v3.2.4 to v3.2.5

Run the migrations (`php artisan migrate --force`; the Docker image and the in-app updater do this
for you). The migration adds `parent_token_id` and an index to `personal_access_tokens`.

- **Minted tokens are revoked with their parent.** Revoking a token (`DELETE /api/v1/tokens/{id}`,
  `POST /api/v1/logout`, **Settings > API tokens**, a password reset, an administrator setting the
  password, or removing a member) now also revokes every token minted from it with
  `POST /api/v1/tokens`. Tokens created before 3.2.5 have no parent and are not linked: if a token
  leaked before you upgraded, revoke the tokens minted from it by hand in **Settings > API tokens**,
  in each organization. Create long-lived integration tokens in **Settings > API tokens** rather
  than minting them from a token you will revoke.
- **Customer portal sign-in limit.** 20 wrong passwords for one contact within an hour pause that
  contact's portal sign-in, except in browsers that signed in to the contact before. Clear it from
  the customer's page or with
  `php artisan inventoros:unlock-sign-in <email> --portal --organization=<slug>`.
- **Security events in the application log.** Each security event is also written to the
  application log at `warning` level. If you ship logs to a collector, expect these lines; if your
  log level is above `warning`, lower it to keep them. On cPanel and manual installs the default
  log is `storage/logs/laravel.log`.
- **Renamed event.** The console two-factor unlock is recorded as `two_factor.unlocked`. Activity
  log filters or alerts on the new console unlock events should use `auth.sign_in_unlocked`,
  `portal.sign_in_unlocked` and `two_factor.unlocked`.
- **Scheduled reports** are sent through the organization's mailer, like the test email. If your
  reports used to arrive through the server's default mailer, check the organization's mail
  settings.
- **Return notes.** Returns gain an internal notes field that the portal never shows. Notes written
  before 3.2.5 stay in the customer-visible Notes field.
- **New API tokens** in **Settings > API tokens** default to a 90-day lifetime.

## Upgrading from v3.2.3 to v3.2.4

No migrations, commands or settings. This release narrows what users without the matching
permission receive, so some users, plugins and integrations will see less than before:

- **Users limited to some warehouses** no longer see orders bound to other warehouses
  anywhere (order pages, invoices, exports, search, the dashboard, the customer page, REST,
  GraphQL and MCP); they get a 403 or an error instead. Updating those orders, including
  header-only `PUT /api/v1/orders/{id}` and GraphQL `updateOrder`, and recording, refunding
  or voiding their payments is refused. Orders with no warehouse are unaffected. The order
  page lists only shipments from the user's warehouses, and location labels, location
  pickers (including the product form) and the dashboard stock figures cover only their
  warehouses.
- **Without `view_products`**, products nested in orders, purchase orders, returns,
  transfers, adjustments, audits and suppliers carry only `id`, `name` and `sku` (variants:
  `id`, `title`, `sku`) over REST and GraphQL and on the supplier, purchase order,
  receiving, transfer, stock adjustment, return and stock movement pages. GraphQL
  `Product.stock`, `is_active` and `has_variants` are now nullable; regenerate strict
  clients.
- **GraphQL `ReturnOrder.order`** is null without `view_orders`; use the new `order_number`
  and `customer_name` fields.
- **Purchase orders:** PDFs and emails print the supplier's name only unless the sender
  holds `view_suppliers` or the supplier is the only recipient. `sent_to` is hidden without
  `view_suppliers` or `edit_purchase_orders`. Plugins calling
  `DocumentPdfService::purchaseOrder()` or building `PurchaseOrderEmail` themselves must
  pass `showSupplierContact: true` to keep the contact block.
- **Customers:** the customer page sends `orders` (a short projection) only with
  `view_orders`; `invoice_sent_to` is hidden without `view_customers` unless the caller
  typed the address.
- **Payments:** REST record, refund and void responses and MCP `record_payment` leave out the
  order's payment position without `view_payments`.
- **Other pages:** the stock adjustment page sends `reference` as `{id, number, url}`; the
  product and customer pages no longer carry `organization`; colleague records are
  `{id, name}` (emails need `view_users`); the warehouse edit page sends its member list only
  with `manage_warehouse_users`. Plugins that read other fields from these page props must
  load them themselves.
- **MCP:** a refused recipient no longer lists the addresses on file.
- **Portal contacts:** an organization member's own email is refused on invite and resend.
  Existing contacts that use a member's address keep access until you revoke them from the
  customer's page.
- **Saved exports:** downloading a products, orders or order-lines export needs
  `view_products` or `view_orders`.

## Upgrading from v3.2.2 to v3.2.3

No migrations, commands or settings. This release fixes four access checks, so some
users and integrations will see less data than before:

- Users restricted to some warehouses no longer see shipments from other warehouses, or
  shipments with no warehouse, through REST, GraphQL or MCP. The web order page still
  lists an order's shipments.
- Without `view_suppliers`, the purchase order pages, `GET /api/v1/purchase-orders` and
  the MCP purchase order tool return only the supplier's id, name, code and currency (plus the email for
  users who can send purchase orders). API tokens need the `view_suppliers` ability as
  well as the role permission, in REST and GraphQL.
- The order edit page sends the customer's picker fields only. A plugin page that read
  other customer fields from the `order.customer` prop must load them itself.

## Upgrading from v3.2.1 to v3.2.2

One migration adds a unique index on batch numbers per product. After updating, run
once:

```
php artisan inventoros:batches:ensure-unique-index
```

If it reports no duplicates, the index is in place and there is nothing else to do. If
some product already had two batches with the same number, the update still completes:
it skips the index, renames nothing, and the command (and the log) list each duplicate
with its batch ids. Rename all but one batch in each group with
`PUT /api/v1/products/{product}/batches/{batch}` and a new `batch_number`, then run the
command again. [Tracked stock](docs/features/tracked-stock.md#batch-numbers) has the
steps. New duplicate numbers are refused either way.

Other changes existing users and integrations may notice:

- Changing a product's tracking type is refused on the web, REST and GraphQL while the
  product or its variants hold stock or serial or batch records (`422` on
  `tracking_type`). An explicit `"tracking_type": null` is now a `422`, not a `500`.
- `inventory:reconcile-tracked-stock --fix` no longer lowers stock unless you add
  `--allow-decrease`. `TrackedStockReconciliationService::reconcile()` takes an
  `allowDecrease` argument that defaults to `false`; a plugin that called it to lower
  stock must pass `true`.
- Report builder exports that include an order, purchase order or product amount gain
  a **Currency** column at the end. Existing columns keep their order.
- Completing a partial transfer no longer moves the product's primary location.
- A product marked "has variants" with no variants is ordered, bought and reserved as
  the product itself, so lines for it no longer ask for a variant.

## Upgrading from v3.2.0 to v3.2.1

No migrations. Two things existing integrations may notice:

- Product exports have two more columns, **Tracking Type** and **Verify Serial Scan**,
  placed before **Inventoros Text Encoding**. A script that reads that marker by position
  needs updating; reading it by heading keeps working. Importing a file with
  `tracking_type` refuses to change the tracking type of a product that has stock or
  serial or batch records.
- `POST /api/v1/approvals/stock_transfer/{id}/approve` answers
  `Request approved and completed` (instead of `Request approved`) when the approval also
  booked a scan station move. Approval items gain `transfer_status`.

## Upgrading from v3.1.5 to v3.2.0

Verify at the scan station now asks for the serial on serial-tracked products. Scanning
the product's own barcode for a line of the order or shipment being verified is refused
with "Scan the serial number of ..." until the unit's serial is scanned, as pick already
does. Variant lines and products that are not on the document are verified by barcode
as before. To keep accepting a product's plain barcode at Verify, edit the product and
set "Serial scan at Verify" to Optional (or send `"verify_serial_scan": "optional"` to
the product API).

When a unit's serial cannot be read, a user with the new `verify_without_serial`
permission can verify it without the serial (**Unreadable**, or `CMD:UNREADABLE`).
A migration grants it to the built-in Administrator and Manager roles; add it to custom
roles that verify at the station. Print the command barcode sheet again to get
`CMD:UNREADABLE`.

The serial scanned at Verify must be one the order holds. When an order is created, its
serial-tracked lines are given the oldest available serials; a pick at the scan station
swaps the serials it picks onto the order, but picking any other way (a paper list, the
shipment screen) does not. On such orders, Verify now reports "Serial ... is not
allocated to ..." and a mismatch for the unit that was actually packed. If you pick
outside the station, set "Serial scan at Verify" to Optional on those products, or pick
them at the station.

Approving a scan station move that was held for approval now books it: the transfer is
completed as the approver, instead of waiting for someone to complete it on the transfer
screen. A migration flags the station moves already waiting, so they are booked when
approved too. Before updating, look through the station moves on Pending approvals: if
the stock of one was already corrected some other way while it waited (a stock
adjustment, or a second transfer), reject that request instead of approving it, or the
stock moves twice. Transfers created on the transfer screen are approved as before.

Approving a station move can now be refused: when the approver has no access to the
source warehouse, or the source bin no longer holds the stock. The
request keeps waiting, so it can be rejected instead. The web app shows the reason;
`POST /api/v1/approvals/stock_transfer/{id}/approve` answers `422` with
`"error": "invalid_state"`, and the MCP tool `decide_approval` and the GraphQL mutation
`decideApproval` return an error with the same message. The approver needs
`approve_stock_transfers`, not `transfer_stock`: an approver without `transfer_stock`
books the move all the same.

## Upgrading from v3.1.4 to v3.1.5

API tokens now expire. A token from `POST /api/v1/login` stops working after 30 days;
set `API_LOGIN_TOKEN_DAYS` to change this. A script that signs in once and keeps the
token must sign in again when it gets `401`, or use a token created in Settings > API
tokens instead. A token created with `POST /api/v1/tokens` expires after 90 days unless
`expires_in_days` asks for 30 or 365, and never later than the token that created it.
Tokens issued before the update keep the expiry they had.

Organization email with Encryption "TLS" (the form's default) now requires the mail
server to offer STARTTLS, and SendGrid always requires TLS. Before, "TLS" sent in plain
text, password included, when the server did not offer it. A relay that has no TLS
(a local Postfix with TLS off, an internal relay, Mailpit or MailHog) now stops that
organization's mail. To tell: in Settings > Email, "Send test email" answers "The mail
server did not offer TLS"; queued mail fails with "TLS required but neither TLS or
STARTTLS are in use", and the log has a warning starting "Organization mail not sent:
the mail server did not offer TLS". For such a relay, choose Encryption "None", and
only when it is on a network you trust. The instance's own mailer (`MAIL_` settings in
`.env`) is not affected.

Sessions are now encrypted unless `SESSION_ENCRYPT=false` is set. Where it was off,
everyone who is signed in is signed out once after the update and signs in again.
Nothing else changes. An `.env` that sets `SESSION_ENCRYPT=false` keeps sessions
unencrypted: installs made before 1.0.2 copied that line from `.env.example`. Check your
`.env` and change it to `SESSION_ENCRYPT=true` unless you turned it off on purpose.

Uploading a plugin, installing or updating one from the marketplace, and activating a
plugin now need an administrator (of the plugin administrator organization) as well as
the `manage_plugins` permission. A custom role that grants `manage_plugins` to someone
who is not an administrator now only lets them deactivate and delete plugins; the other
actions are hidden for them and answer `403`. Have an administrator do them instead.

Sign-in is now also limited per account: after 20 wrong passwords for one email within
an hour, counted from any address and for the web and the API together, sign-in for that
email is refused, even with the right password, until the hour is up. A browser that has
signed in to the account since this update (through the sign-in form or its "Remember me" cookie)
is not held by this limit; that entry stops working when the password changes, except in
the browser where users change their own password. API login has no such exemption, so
give scripts a token from Settings > API tokens rather than having them call
`/api/v1/login` again and again. Completing a password reset clears the limit for that
account, and so does `php artisan inventoros:unlock-sign-in user@example.com` (on Docker:
`docker compose -f docker-compose.prod.yml exec app php artisan inventoros:unlock-sign-in
user@example.com`).

New passwords must be at least 12 characters (8 before) and must not appear in a known
data breach. This applies wherever a password is set: registration, invitations, password
reset, the account and profile pages, users created or changed by an administrator, the
installer, the customer portal, and the API (`POST /api/v1/users` and the user update
endpoint), which answers `422` for a shorter or breached password. An integration that
creates users with 8 to 11 character passwords must send longer ones. Passwords already
stored are not checked again, so everyone keeps signing in as before. The breach check
makes an outbound HTTPS request to `api.pwnedpasswords.com` each time a password is set;
only the first five characters of the password's SHA-1 hash are sent. If the service
cannot be reached the password is accepted after at most 5 seconds and a warning is
logged. To turn the check off (for a server without internet access, for example), set
`PASSWORD_CHECK_BREACHED=false`; the 12-character minimum still applies.

## Upgrading from v2.9.1 to v3.0.0

Requirements are unchanged and there are no migrations. Back up first, then update the
same way as for 2.9.1. Docker installs pull the new image and must not use the in-app
updater.

Classes moved, and their 2.x names keep working, so plugins written for 2.x keep working
without a change. A few things now report the new name, such as `get_class()`; see
[Backwards compatibility](docs/architecture/domains.md#backwards-compatibility). If you
changed core files yourself, look up where they went in
`app/Compatibility/class-names.php`.

`TRUSTED_PROXIES=*` now trusts only the address that connects, not every address in
`X-Forwarded-For` (a Laravel 13.45 change). Behind a single proxy nothing changes. Behind
more than one, such as a CDN in front of nginx, the logged client address becomes the
outer proxy's: list the proxies, or a range, instead of `*`. `private_ranges`, the Docker
default, is not affected.

Queue workers restart by themselves after an in-app update. If you update another way,
restart them, as with every release. Before going **back** to 2.x, let the queue empty:
2.x cannot read some of the emails that 3.0 queued.

## Upgrading from v2.9.0 to v2.9.1

Requirements are unchanged and there are no migrations. Back up first, then update the
same way as for 2.9.0, with the version set to 2.9.1. Docker installs pull the 2.9.1
image and must not use the in-app updater.

Restoring a backup now removes tables created after it was made. If other software
shares the database, that includes its newer tables. Give Inventoros a database of its
own.

Profit Margin and ABC Analysis now deduct discounts, so their figures go down for
discounted orders. Several reports keep currencies apart and their exports have a
Currency column at the end. Orders made before 2.0 in an organization that does not use
US dollars can be stored in USD; Profit Margin lists them in a USD row without a cost, as
Sales Analysis already did. Draft stock audits whose location was changed before the
update keep their old lines until the location is changed again.

## Upgrading from v2.8.0 to v2.9.0

Back up the installation and apply the update using your usual deployment method. Run
`php artisan migrate --force` on source installs. Docker installs pull the 2.9.0 image
and must not use the in-app updater; the app runs migrations on startup. One migration creates `organization_invitations`. The other adds
`manage_members` to the system Administrator role only.

Base administrators already have this permission. Grant `manage_members` to a
custom role in each organization where staff should manage members and invitations.
Staff who assign warehouses also need `manage_warehouse_users`.

API tokens created with every permission selected do not gain `manage_members`, so
they no longer count as full-access tokens. Recreate those that manage administrators
or members.

Accounts created or imported by someone limited to some warehouses now start with
those warehouses, unless unassigned users are restricted to none. Existing accounts
are not changed.

MCP clients can no longer pass `source` to `create_order`, and `create_shipment`
accepts only https tracking links on known carriers' sites. If two plugins register
overlapping MCP tool names, the second registration now fails.

Review `INVENTOROS_ORGANIZATION_CREATION` before making the new screens available.
The default, `installation`, allows creation from a browser session with the base
`admin` role and `manage_organization` in the installation administrator
organization (`INVENTOROS_PLUGIN_ADMIN_ORG`, or the first organization when unset).
Choose `administrators` to allow those administrators in any active organization
to create one, or `off` to disable web creation. Rebuild the configuration cache
if your deployment caches configuration. See [Organizations and members](docs/site/sections/organizations.md).

## Upgrading from v2.7.1 to v2.8.0

Requirements are unchanged and there are no migrations. Back up first, then
update the same way as for 2.6.0 below, with the version set to 2.8.0. Docker
installs pull the 2.8.0 image and must not use the in-app updater.

The sidebar now shows one section at a time. Browser tests or scripts that
click sidebar links must pick the section on the rail first, and Log Out is
inside the account menu (`[data-testid="user-menu"]`, then
`[data-testid="logout"]`). See the [2.8.0 release notes](docs/releases/2.8.0.md).

## Upgrading from v2.7.0 to v2.7.1

Requirements are unchanged and there are no migrations. Back up first, then
update the same way as for 2.6.0 below, with the version set to 2.7.1. Docker
installs pull the 2.7.1 image and must not use the in-app updater.

## Upgrading from v2.6.2 to v2.7.0

Requirements are unchanged. Back up first, then update the same way as for
2.6.0 below, with the version set to 2.7.0. Docker installs pull the 2.7.0
image and must not use the in-app updater.

One migration adds a table, `order_item_kit_components`, which records what
each kit order line took from its components. Existing data needs no
changes. Orders placed before 2.7.0 with a kit on them keep their old
behaviour: cancelling or returning them puts the units back on the kit
itself, exactly as they were taken.

Plugin authors: filled controls in core now use `bg-brand-solid`; see the
[2.7.0 release notes](docs/releases/2.7.0.md).

## Upgrading from v2.6.1 to v2.6.2

Requirements are unchanged. Back up first, then update the same way as for
2.6.0 below, with the version set to 2.6.2. Docker installs pull the 2.6.2
image and must not use the in-app updater.

One migration adds a nullable column, `products.release_date`, so existing
data needs no changes. Products without a release date behave exactly as
before, and preorders only take orders past stock while backorders are on.

## Upgrading from v2.6.0 to v2.6.1

Requirements are unchanged. Back up first, then update the same way as for
2.6.0 below, with the version set to 2.6.1. Docker installs pull the 2.6.1
image and must not use the in-app updater.

Three migrations add columns, each with a default, so existing data needs no
changes: `products.allow_backorder` (false), `order_items.quantity_backordered`
(0) and `orders.backordered_at` (null). The scheduler gains
`inventory:reconcile-backorders`, every fifteen minutes; installs that already
run `schedule:run` pick it up with no change. Backorders stay off until an
administrator turns them on under Settings > Organization > Backorders.

## Upgrading from v2.5.0 to v2.6.0

The [2.6.0 release notes](docs/releases/2.6.0.md) describe every change and
list the migrations. Requirements are unchanged: PHP 8.4.1 or newer, MySQL
8.0+ or PostgreSQL 13+, and Node.js 20.19+ or 22.12+ if you build the frontend.

1. Back up the database, `.env` (with `APP_KEY`), uploads and installed
   plugins.
2. Update the way your install is meant to be updated:
   - **Docker and Coolify:** pull the 2.6.0 image and recreate the app, worker
     and scheduler; the app runs the migrations on start. Never use the in-app
     updater in a container. If a 2.5.0 container was left in maintenance mode
     by it, run
     `docker compose -f docker-compose.prod.yml exec app rm -f storage/framework/down`.
   - **Linux installer:** `sudo bash install.sh --version 2.6.0`.
   - **cPanel, Composer and other in-app updates:** Admin > Update. Set PHP's
     `memory_limit` to at least 256M first. If an earlier attempt failed,
     delete the `extracted_*` folders and any `update_*.zip` in
     `storage/app/temp` before retrying: the 2.5.0 updater, which runs this
     upgrade, copies them into its backup and can run out of memory.
   - **Source (git):** check out `v2.6.0`, then
     `composer install --no-dev --optimize-autoloader`,
     `npm ci && npm run build`, `php artisan migrate --force` and
     `php artisan optimize`.
3. Restart queue workers (`php artisan queue:restart`, or restart the worker
   and scheduler containers).
4. Run `php artisan inventoros:check-smtp-hosts` (see
   [Organization SMTP hosts](#organization-smtp-hosts)).

On PostgreSQL, a migration builds trigram search indexes without
`CONCURRENTLY`, so writes to the products, orders, customers, suppliers and
purchase orders tables may wait while it runs on large tables. The `pg_trgm`
extension must be installed or creatable by the database user, as before.

### Behaviour changes

- **Two-factor.** Users signed in with two-factor are asked for a code once
  more after the upgrade. Each code then works only once (a second sign-in in
  the same 30-second window gets "This code was already used; wait for the
  next one."), and 5 wrong codes in 15 minutes lock authenticator codes for
  the rest of that window. Recovery codes still work.
  `php artisan inventoros:2fa-unlock user@example.com` clears a lockout. With
  several app servers, use a shared cache store so the limit applies across
  them.
- **Current password.** Changing the sign-in email, enabling two-factor and
  creating an API token in Settings ask for the current password.
- **API tokens.** An emailed password reset, or an administrator setting a
  user's password, revokes that user's API tokens. See also
  [API token scopes](#api-token-scopes).
- **Orders.** Statuses only move forward: cancelled and delivered are final,
  and shipped can only become delivered. Orders that earlier versions moved
  back from shipped (pending or processing with `shipped_at` set) are treated
  as shipped; list them with
  `SELECT id, organization_id FROM orders WHERE status IN ('pending','processing') AND shipped_at IS NOT NULL;`
  and clear `shipped_at` on any that never shipped. With order approval on,
  editing the terms of an approved order with no shipment yet sends it back
  for approval.
- **REST and GraphQL.** `GET /api/v1/reports` is paginated (15 by default, up
  to 100 with `per_page`). Orders and purchase orders accept at most 500 lines.
  GraphQL mutations sent with `GET` are refused, and a mutation request holds
  at most 10 root fields (`GRAPHQL_MUTATION_MAX_ROOT_FIELDS`).
- **Webhooks.** Deliveries add `X-Webhook-Timestamp` and
  `X-Webhook-Signature-V2` (hex HMAC-SHA256 of `{timestamp}.{body}`).
  `X-Webhook-Signature` is still sent unchanged.
- **MCP.** The server speaks protocol revision 2026-07-28; clients that open
  with `initialize` on 2025-11-25, 2025-06-18 or 2025-03-26 keep working. Requests with a browser
  `Origin` other than `APP_URL` or localhost are refused.
- **Product import** needs `create_products` or `edit_products` as well as
  `import_data`.
- **Exchange rates.** Existing purchase orders have no rate recorded. With
  purchase order approvals and a threshold on, a purchase order in another
  currency without a rate, or with a hand-entered rate, needs approval,
  existing unapproved drafts included. Suppliers stored as `USD` stay USD,
  since that cannot be told apart from the old default; review them.
- **Browsers.** The frontend targets Chrome and Edge 111, Firefox 114 and
  Safari 16.4 or newer.

### Organization SMTP hosts

Organizations other than the administrator organization can no longer send
mail through an SMTP host on a loopback, private, link-local or otherwise
non-public address, or through a host that does not resolve. The host is
checked when email settings are saved and again before each message is sent.

- **The administrator organization** is the one set by
  `INVENTOROS_PLUGIN_ADMIN_ORG`, or, when that is unset, the organization with
  the lowest id (the one the installer created). The same setting already
  decides who may manage plugins, updates and storage; it now also decides
  whose SMTP host is trusted. On a single-organization install nothing
  changes: that organization may still use a local relay such as
  `localhost:25` or Mailpit.
- **A host saved before this change** that is now refused is not rejected
  until mail is sent. That organization's mail then fails (queued mail lands
  in `failed_jobs`) and each refusal is logged at error level with the
  organization id and host. After upgrading, run
  `php artisan inventoros:check-smtp-hosts` to list the affected
  organizations; it exits with status 1 when it finds any.
- **To allow a trusted internal relay** for every organization, list it in
  `INVENTOROS_SMTP_ALLOWED_HOSTS` (comma-separated host names or IPs). The
  production Compose file and the Coolify template pass it to the app, worker
  and scheduler containers.
- The settings page's "send test email" shows the transport error only to the
  administrator organization; other organizations see a generic message, and
  the detail is logged. It is limited to 6 attempts per minute.

### API token scopes

A personal access token's abilities now also limit user management and
saved reports, not only the route it calls:

- Managing administrators or managers (creating, promoting, or changing their
  email or password) needs a full-access token: one created with every
  permission selected in Settings > API tokens, or a `*` token. A narrower
  token gets a 403 explaining that it is scoped.
- A narrower token can only grant roles and build permission sets from the
  permissions it includes.
- Running a saved report needs the token to include the data source's view
  permission as well as `view_reports`: `view_products`, `view_orders`,
  `view_customers`, `view_suppliers` or `view_purchase_orders`. Re-create
  report-only integration tokens with the matching `view_*` abilities.

Signed-in web sessions are unaffected.

## Upgrading from v2.0.0 to v2.1.0

Use the signed package or pinned container image from the
[v2.1.0 release](https://github.com/Inventoros/Inventoros/releases/tag/v2.1.0).
Review the [release notes](docs/releases/2.1.0.md) and
[deployment checklist](docs/releases/2.1.0-checklist.md) before updating.

1. Test the upgrade against a restored database and copied files in staging.
   Back up the database, `.env`, uploads and installed plugins; pause external
   stock integrations and drain active inventory work before maintenance.
2. Replace application files and compiled assets using the chosen release
   package or pinned container image. Preserve `.env`, uploads and installed
   plugins, and keep the same `APP_KEY` so stored credentials remain readable.
3. Clear old caches, preview migrations with `php artisan migrate --pretend
   --force`, then run `php artisan migrate --force` and rebuild application
   caches. Source deployments should install from the lockfiles with
   `composer install --no-dev --optimize-autoloader` and `npm ci`, then build
   frontend and installed plugin assets according to their deployment process.
4. Restart long-lived queue workers and ensure `php artisan schedule:run` runs
   every minute. The scheduler drains the dedicated inventory-reset queue;
   installations using a separate reset worker need its documented timeout and
   shutdown grace period. See [administrator stock reset](docs/ADMIN_STOCK_RESET.md).
5. Run the staging smoke checks in the checklist before reopening inventory
   writes and resuming integrations. Existing audits keep variance approval
   disabled; automatic variant replenishment is also disabled until configured.

New migrations add inventory, audit evidence and replenishment structures.
The in-app core updater preserves installed plugin files. Update those plugins
separately after checking compatibility; the attached Hello World example ZIP
is version 1.3.2. Existing core updates do not replace an installed plugin bundle.

Keep the pre-upgrade database and file backup together. If rollback is needed,
restore that pair and the previous application artifact while writers and
workers remain stopped; do not use blanket migration rollback as a substitute
for restoring inventory data.

## Upgrading from v1.0.x to v2.0.0

v2.0.0 is a major release: MCP tool names, the plugin asset path, access to `/docs/api` and the license all change. Read this whole section before you start. The full list of changes is in [CHANGELOG.md](CHANGELOG.md).

> **Every 1.0.x install must be upgraded by hand this time.** The in-app updater in 1.0.8 and earlier cannot install any release: GitHub serves release downloads through a redirect, and the 1.0.x updater refuses redirects. Follow the [upgrade steps](#upgrade-steps) below. From 2.0.0 on, the in-app updater (Admin > Update) installs later releases again.

### Contents

- [Requirements](#requirements)
- [Upgrade steps](#upgrade-steps)
- [Scheduler and queue worker](#scheduler-and-queue-worker)
- [New environment variables](#new-environment-variables)
- [New permissions](#new-permissions)
- [MCP tool names](#mcp-tool-names)
- [Plugin assets](#plugin-assets)
- [API reference access](#api-reference-access)
- [Plugin marketplace](#plugin-marketplace)
- [Currencies and money](#currencies-and-money)
- [Other behaviour changes](#other-behaviour-changes)
- [License](#license)

### Requirements

- **PHP 8.4.1 or newer** (8.4 and 8.5). The 1.0.8 release package already needed PHP 8.4.1, so most 1.0.8 installs meet this.
- **Node.js 20.19+ or 22.12+**, only if you build the frontend yourself. The cPanel release package and the Docker image ship pre-built assets.
- MySQL 8.0+ or PostgreSQL 13+ (SQLite for development), as before.

### Upgrade steps

**Do not use the in-app updater (Admin > Update) to move from 1.0.x to 2.0.0.** It cannot install any release. Upgrade by hand as described below.

Before you start, on every install:

- **Take a database backup you have checked.** Do not rely on the 1.0.x backup alone: `php artisan app:update --backup` (and Admin > Update's backup) in 1.0.x silently leaves the database out when `mysqldump` or `pg_dump` is not installed, which is common on shared hosting, and still reports success. Make your own dump and check it:

  | Database | Dump | Check it |
  |---|---|---|
  | MySQL | `mysqldump --single-transaction --routines --triggers -u USER -p DATABASE > inventoros-1.0.sql` (or phpMyAdmin > Export, or cPanel > Backup) | `grep -c "CREATE TABLE" inventoros-1.0.sql` counts your tables; `grep -c "INSERT INTO" inventoros-1.0.sql` should not be 0 |
  | PostgreSQL | `pg_dump -Fc -h HOST -U USER DATABASE > inventoros-1.0.dump` | `pg_restore --list inventoros-1.0.dump` lists every table and its `TABLE DATA` |
  | SQLite | `sqlite3 database/database.sqlite ".backup 'inventoros-1.0.sqlite'"` (or copy the file while the site is down) | `sqlite3 inventoros-1.0.sqlite ".tables"` and `sqlite3 inventoros-1.0.sqlite "select count(*) from products"` |

  Better still, restore the dump into a scratch database and open a few records. Keep your host's own backup as well.
- **On MySQL or PostgreSQL, preview the migrations first** with `php artisan migrate --pretend --force` (run it after replacing the files, before migrating). `--force` is needed because with `APP_ENV=production` the command otherwise stops at a confirmation prompt, which waits forever in a non-interactive shell or cron. `--pretend` only prints the SQL; nothing changes. Installs that were patched by hand, or that have been upgraded many times, can have a schema that differs from a fresh one. If the preview shows something that will fail, stop and restore rather than migrate halfway.
- **Clear the old caches before migrating.** Cached 1.0.x config and routes do not know about 2.0.0's customer portal guard, so the app fails with `Auth guard [customer] is not defined` until `php artisan optimize:clear` runs.

#### cPanel (release package)

1. **Back up** the database and the files (see above). Keep a copy of `.env`.
2. **Put the site in maintenance mode:** `php artisan down` from the application folder (the one that contains `artisan`).
3. **Download** `inventoros-cpanel-2.0.0.zip` from [the v2.0.0 release](https://github.com/Inventoros/Inventoros/releases/tag/v2.0.0) and extract it on your computer.
4. **Replace the application folder.** Rename the current folder (for example `~/inventoros` to `~/inventoros-1.0`), upload the new `inventoros/` folder in its place, then copy these across from the old folder:
   - `.env`
   - `storage/` (uploaded files, logs, backups)
   - any plugins you installed yourself under `plugins/` (the bundled `hello-world` plugin is in the new package)

   Then add `APP_PUBLIC_PATH=../public_html` to `.env` (adjust if your web root is elsewhere). Command-line tasks such as plugin activation and `php artisan update` use it to write to the web root the site serves.
5. **Replace the web root files.** From the package's `public_html/`, upload `index.php` and the `build/` folder over the ones in your `public_html/` (replace `build/` completely). `index.php` must be replaced: the 2.0.0 version calls `usePublicPath()` so plugin assets resolve. Keep `public_html/storage` and, if it exists, `public_html/plugin-assets/`. If your application folder is not `../inventoros`, edit `$laravelPath` in the new `index.php` as you did before.
6. **Clear caches, migrate, and rebuild caches:**

   ```bash
   cd ~/inventoros
   php artisan optimize:clear
   php artisan migrate --pretend --force    # MySQL / PostgreSQL: review the SQL first (prints only)
   php artisan migrate --force
   php artisan optimize
   php artisan up
   ```

7. **Add the scheduler cron entry** in [Scheduler and queue worker](#scheduler-and-queue-worker) if you do not have it. It is required.
8. **Review warehouse access and grant the new permissions** your roles need (see [New permissions](#new-permissions)).

When everything works, delete the old folder.

**Later updates (2.0.0 onwards).** Admin > Update installs new releases. It downloads `inventoros-cpanel-<version>.zip` and its signature, checks the package's `release.json` (version, package layout, supported PHP range) before touching anything, backs up the files (including `vendor/` and the web root) and the database, then installs `inventoros/` into the application folder and `public_html/` into the web root. Code folders (`app`, `config`, `database`, `resources`, `routes`, `vendor`, ...) are replaced whole, so files removed from a release disappear. Never touched: `.env`, `storage/`, `plugins/`, `bootstrap/cache`, a SQLite database in `database/`, `public_html/plugin-assets/`, the storage link, and an existing `.htaccess`, `.user.ini`, `web.config` or `robots.txt`. Other files in the web root are left in place. `index.php` is rewritten to point at your application folder. Caches are cleared before migrating and rebuilt after, in a separate `php artisan` process; if any step fails, the backup (files and database) is restored.

#### VPS (git checkout)

```bash
cd /var/www/inventoros
php artisan app:update --backup    # 1.0.x may skip the database: take and check your own dump too
php artisan down
git fetch --tags
git checkout v2.0.0
composer install --no-dev --optimize-autoloader
npm ci && npm run build
php artisan optimize:clear
php artisan migrate --pretend --force    # MySQL / PostgreSQL: review the SQL first (prints only)
php artisan migrate --force
php artisan optimize
php artisan queue:restart
php artisan up
```

Then set up the scheduler and queue worker below if they are not already running.

#### Docker

Pull the `2.0.0` image and recreate the containers. With `RUN_MIGRATIONS=true` on the `app` service, migrations run on start. See [installation-docker.md](docs/site/sections/installation-docker.md#updating). Back up the database volume first.

#### Database changes

This release adds many migrations. Existing `order_items` rows get an estimated `unit_cost` (the product's current cost), which reports flag as estimated. Existing copies of the system roles and permission set templates receive the new permissions listed below.

**Payment status on older orders.** Payments were not recorded before 2.0.0, so orders created before the upgrade show the payment status **Not tracked** rather than Unpaid. They are left out of the Outstanding Balances report, the dashboard receivables figure, the customer portal balance and the invoice balance line. Recording a payment on one starts tracking it. If those orders were paid, a user with `record_payments` can use **Mark older orders paid** on the Orders page: every Not tracked, non-cancelled order placed before the chosen date gets a payment of method Other for its full total, dated on the order date, with the reference "Marked paid (pre-tracking)", and the change is logged.

### Scheduler and queue worker

**The scheduler cron entry is required.** Without it, queued email is never sent and cycle counts, scheduled reports, shipment tracking and reorder checks never run. Add one entry that runs every minute:

```text
* * * * * cd /path/to/inventoros && php artisan schedule:run >> /dev/null 2>&1
```

It runs `inventory:run-cycle-counts` (hourly), `reports:send-scheduled` (every 15 minutes), `shipping:track` (every 30 minutes), `inventory:check-reorder-points` (daily) and the nightly `activity-logs:prune` and `webhooks:prune`.

**The queue.** Purchase order and invoice emails, scheduled reports, approval, shipment and user activity alerts, webhook deliveries and import jobs go through the database queue. A purchase order, invoice or shipment email shows **Queued** until the mail is actually delivered, then Sent.

The admin dashboard warns when the scheduler has not run for 10 minutes, when queued jobs have waited more than 15 minutes, or when jobs failed in the last 24 hours.

- **cPanel and other shared hosting:** with `QUEUE_CONNECTION=database` the scheduler also works through the queue every minute (`queue:work --stop-when-empty --max-time=50 --tries=3 --backoff=60,300,900`), so the `schedule:run` entry above is all you need. No separate worker is required. `QUEUE_RUN_VIA_SCHEDULER` turns this off or on.
- **VPS:** run a dedicated worker so jobs are processed as soon as they are queued. Install the systemd units in `deploy/systemd/` (`inventoros-worker.service`, plus `inventoros-scheduler.timer` if you prefer it to cron). See [installation-vps.md](docs/site/sections/installation-vps.md#scheduler-and-queue-worker). Run `php artisan queue:restart` after each deploy.
- **Docker:** `docker-compose.prod.yml` already runs `worker` and `scheduler` containers (and sets `QUEUE_RUN_VIA_SCHEDULER=false`).

Before an update or restore, stop accepting writes and let in-flight requests
and queue jobs finish. Imports, exports and scheduled reports can take up to
600 seconds. Maintenance mode prevents new ordinary work but does not stop a
job already executing. The updater now enters maintenance before taking its
rollback backup and restarts workers after a successful update or restore.
If restoration fails, it keeps the site in maintenance for operator recovery;
do not bring it back online until the files and database are consistent.

Queue reservations now default to 660 seconds. Remove old 90-second overrides,
or set `DB_QUEUE_RETRY_AFTER`, `REDIS_QUEUE_RETRY_AFTER` and
`BEANSTALKD_QUEUE_RETRY_AFTER` above 600. SQS users must set visibility timeout
above 600 in AWS. Refresh cached configuration and restart workers after
changing these values.

Updates and installation-wide backups are restricted to administrators of the
installation owner organization, selected by `INVENTOROS_PLUGIN_ADMIN_ORG`
(the first organization by default). Administrators of other organizations
continue to manage their own organization but cannot restore or replace the
whole installation.

Work orders support untracked, non-variant products only. Serial/batch-tracked
products, variants and virtual kits are refused as components or output, because
work orders do not yet record production against those individual stock records.
Existing work orders using those products cannot start or complete until their
inventory workflow is migrated to a supported operation.

### New environment variables

All are optional. `.env.example` lists each one with its default.

| Variable | Default | Purpose |
|---|---|---|
| `API_DOCS_PUBLIC` | `false` | Make `/docs/api` public outside `local`. |
| `APP_PUBLIC_PATH` | unset | Web root of a split (cPanel) install, e.g. `../public_html`. Set by the installer and the updater. |
| `QUEUE_RUN_VIA_SCHEDULER` | `true` with the database queue | Let `schedule:run` work the queue every minute. Set `false` when a dedicated worker runs. |
| `INVENTOROS_MARKETPLACE_URL` | `https://inventoros.com` | Marketplace the app installs plugins from. |
| `INVENTOROS_MARKETPLACE_PUBLIC_KEY` | see [Plugin marketplace](#plugin-marketplace) | Ed25519 public key marketplace packages are verified against. |
| `INVENTOROS_MARKETPLACE_CACHE_SECONDS` | `300` | How long the catalog is cached. |
| `INVENTOROS_MARKETPLACE_TIMEOUT` | `20` | Marketplace request timeout, in seconds. |
| `INVENTOROS_MARKETPLACE_MAX_DOWNLOAD_BYTES` | 50 MB | Largest plugin package the app downloads. |
| `INVENTOROS_UPDATE_ALLOW_NO_DB_BACKUP` | `false` | Let the updater continue when no database backup method works. |
| `INVENTOROS_UPDATE_MAX_ENTRIES`, `INVENTOROS_UPDATE_MAX_BYTES` | 50000, 300 MB | Update archive limits. |
| `INVENTOROS_UPDATE_HOSTS` | GitHub's download hosts | Hosts the updater follows download redirects to. |
| `INVENTOROS_UPDATE_MAX_REDIRECTS`, `INVENTOROS_UPDATE_MAX_DOWNLOAD_BYTES` | 5, 200 MB | Download redirect and size limits. |
| `INVENTOROS_RESTORE_MAX_ENTRIES`, `INVENTOROS_RESTORE_MAX_BYTES` | 500000, 4 GB | Limits when restoring a pre-update backup. |
| `INVENTOROS_UPDATE_PHP_BINARY` | found automatically | PHP CLI binary the updater runs `php artisan` with. |
| `INVENTOROS_UPDATE_ARTISAN_SUBPROCESS`, `INVENTOROS_UPDATE_ARTISAN_TIMEOUT` | `true`, 900 | Run post-update commands in a separate process, and its timeout in seconds. |
| `INVENTOROS_PLUGIN_MAX_ENTRIES`, `INVENTOROS_PLUGIN_MAX_BYTES` | 2000, 50 MB | Plugin package limits. |
| `INVENTOROS_PLUGIN_ADMIN_ORG` | first organization | The one organization whose admins may install, update and remove plugins. See [Plugin marketplace](#plugin-marketplace). |
| `LOW_STOCK_ALERT_COOLDOWN_MINUTES` | `1440` | Minimum gap between low-stock alerts for one product. |
| `REPORTS_MAX_ROWS` | `10000` | Row cap for any report. |
| `REPORTS_PDF_MAX_ROWS` | `1000` | Row cap for report PDFs; CSV and Excel carry the full set. |
| `DOCUMENT_EMAILS_PER_USER_PER_MINUTE` | `10` | Purchase order and invoice emails one user may send per minute. |
| `DOCUMENT_EMAILS_PER_ORGANIZATION_PER_DAY` | `500` | Purchase order and invoice emails one organization may send per day. |
| `RUN_MIGRATIONS` | `false` | Docker image only: migrate on container start. |

EasyPost API keys are entered in Settings > Shipping and stored encrypted, not in `.env`.

### New permissions

Administrators hold every permission. The upgrade migrations grant the new permissions to the built-in roles and permission set templates as shown; **custom roles get nothing automatically**, so grant what they need in Roles.

| Permission | Built-in roles | Permission set templates |
|---|---|---|
| `view_shipments`, `create_shipments` | Administrator, Manager | Order Processor and Warehouse Staff get both; Read-Only Auditor gets view |
| `view_payments`, `record_payments` | Manager | Order Processor gets both; Read-Only Auditor and Reports Viewer get view |
| `access_all_warehouses` | Manager | Inventory Manager, Read-Only Auditor |
| `approve_purchase_orders`, `approve_stock_adjustments`, `approve_stock_transfers` | Administrator, Manager | New "Approver" template (added when your install has the default templates) |

Things to check after upgrading:

- **Warehouse access is enforced.** A user who has warehouse assignments and whose role lacks `access_all_warehouses` is limited to the assigned warehouses in these areas: the warehouse list, locations, stock adjustments, stock audits, stock transfers (either end), returns (by where their goods are restocked), purchase order receiving, shipments (the ship-from warehouse), the per-warehouse stock breakdown on products, per-warehouse low-stock alerts, the stock-by-location and sales-by-location reports, and approving stock adjustments, transfers and sales orders (an order by the warehouse set on it). Everything else is not filtered by warehouse: the order list and order pages, customers, suppliers, purchase orders themselves, invoices and the other reports show the whole organization, and the product catalogue stays visible. Details: [docs/features/warehouses.md](docs/features/warehouses.md#warehouse-access). The Manager role gets the permission on upgrade, but **Member and custom roles do not**, so staff on those roles who were assigned warehouses (for example just to set the header switcher) lose sight of the others. To keep a role organisation-wide, open Roles, edit the role and tick "Access All Warehouses", or remove the user's warehouse assignments. Users with no assignments are unaffected unless the organization setting "Restrict users to their assigned warehouses" is on.
- **Payments are hidden without `view_payments`.** Order payloads omit payment fields unless both the role and the API token allow it.
- **Approvals are off by default.** Turn them on per organization; make sure someone holds the matching `approve_*` permission first.
- **The dashboard** hides figures the user's permissions do not cover.

### MCP tool names

MCP tools used to be exposed under kebab-case names derived from their class names. They now have explicit snake_case names. Update any MCP client configuration, allow-list or prompt that names a tool. Resource URIs are unchanged.

| 1.0.x name | 2.0.0 name |
|---|---|
| `who-am-i-tool` | `who_am_i` |
| `list-products-tool` | `list_products` |
| `search-products-tool` | `search_products` |
| `get-product-tool` | `get_product` |
| `lookup-barcode-tool` | `lookup_barcode` |
| `list-categories-tool` | `list_categories` |
| `list-locations-tool` | `list_locations` |
| `list-warehouses-tool` | `list_warehouses` |
| `list-low-stock-tool` | `list_low_stock` |
| `adjust-stock-tool` | `adjust_stock` |
| `list-orders-tool` | `list_orders` |
| `get-order-tool` | `get_order` |
| `create-order-tool` | `create_order` |
| `list-suppliers-tool` | `list_suppliers` |
| `list-purchase-orders-tool` | `list_purchase_orders` |
| `get-purchase-order-tool` | `get_purchase_order` |
| `create-purchase-order-tool` | `create_purchase_order` |
| `send-purchase-order-tool` | `send_purchase_order` |
| `receive-purchase-order-tool` | `receive_purchase_order` |
| `list-work-orders-tool` | `list_work_orders` |
| `start-work-order-tool` | `start_work_order` |
| `create-product-tool` | `create_product` |
| `reorder-helper-prompt` (prompt) | `reorder_helper` |

New in 2.0.0: `email_order_invoice`, `record_payment`, `list_shipments`, `create_shipment`, `submit_purchase_order_for_approval`, `list_pending_approvals`, `decide_approval` and `delete_work_order`. The catalog is in [docs/mcp/README.md](docs/mcp/README.md). `laravel/mcp` is now a production dependency, so the MCP server is included in the release package and the Docker image.

### Plugin assets

Plugin UI bundles are published to `public/plugin-assets/{slug}` instead of `public/plugins/{slug}`. The app republishes active plugins' bundles and removes the old copies itself. On cPanel, the new `public_html/index.php` from the release package is required (step 5 above).

Plugins now declare the minimum Inventoros version in `requires`, and it is enforced. The bundled `hello-world` plugin requires 2.0.0. Build-time plugins that imported the removed components `DropdownLink`, `NavLink`, `ResponsiveNavLink`, `SidebarNavItem` or `SidebarUserProfile` must be updated. See [docs/PLUGIN_DEVELOPMENT.md](docs/PLUGIN_DEVELOPMENT.md).

### API reference access

The interactive API reference at `/docs/api` now requires a signed-in user outside the `local` environment. Set `API_DOCS_PUBLIC=true` to make it public again. The OpenAPI file is also in the repository at `docs/api/openapi.yaml`.

### Plugin marketplace

Plugins > Marketplace installs and updates plugins from inventoros.com. Every package is verified against the marketplace signing public key configured in `config/marketplace.php` (override it with `INVENTOROS_MARKETPLACE_PUBLIC_KEY`); the app never trusts a key the marketplace advertises. If the Marketplace tab says installs are off, no key is configured. Paid plugins need an inventoros.com account connected on the same tab.

- **Signed manifest.** The marketplace signs each package's slug, version and sha256 together, not just the ZIP bytes. The package's `plugin.json` must declare the signed version, and an update must be newer than the installed version, so an older package cannot be installed as an update. Marketplaces or mirrors that sign only the ZIP bytes are refused.
- **Marketplace updates only replace marketplace installs.** Update is offered only for plugins installed from the marketplace. A plugin you uploaded or copied in by hand is never overwritten, even if it has the same name as a marketplace plugin; delete it and install the marketplace version to switch.
- **One organization administers plugins.** Plugins are shared by every organization on an installation, so installing, updating, uploading, activating, deactivating and deleting them needs Manage Plugins in the plugin administrator organization: `INVENTOROS_PLUGIN_ADMIN_ORG`, or the first organization when unset. Single-organization installs are unaffected; on multi-organization installs, other organizations' admins can only browse plugins.
- **Plugin pages always need sign-in.** A page registered with `register_page()` is always behind `auth`; a plugin's own `middleware` is added after it instead of replacing it. Pages under a reserved prefix (`api`, `portal`, `install`, `graphql`, `mcp`, `webhooks`, `plugins`, `plugin-assets`, the sign-in and password pages) or at a URI the app already uses are skipped and logged. Plugin author links are shown only for http(s) URLs, and marketplace icons only for https ones.

### Currencies and money

- **Products stored as USD by default move to your organization's currency.** In 1.0.x a product created through the REST API, GraphQL, MCP or the products import without a currency was saved as USD, whatever your organization's currency. The 2.0.0 migrations change every USD product of an organization whose currency is not USD to that organization's currency. Nothing changes for organizations whose currency is USD. **If you really price some products in USD in a non-USD organization**, open each one after upgrading and set its USD price under the product's additional currency prices (and set its currency back if you want USD to be its main one). New products created without a currency now take the organization's currency.
- **Orders default to the organization's currency** on every surface. The REST API, GraphQL and MCP used to default to USD.
- **Order lines without a unit price are priced in the order's currency**: the product's own price when the order is in the product's currency, otherwise the product's price for that currency. If the product has no price in the order's currency the order is rejected (`422` on `items.N.unit_price`) instead of silently using a price in another currency. Send `unit_price` for such lines.
- **Money takes at most two decimal places.** Unit prices and costs, taxes, shipping, discount values (percentages included) and payment amounts with more decimals are rejected on the web forms, REST, GraphQL, MCP and imports. Calculated amounts are rounded half up to the cent (they used to be truncated).
- **Totals are shown per currency.** The Outstanding Balances, dead stock, inventory valuation and category performance reports and the dashboard money figures no longer add amounts in different currencies together. Each figure is in your organization's currency with the other currencies listed beside it, and report exports have a Currency column (one row per currency where rows are totals).
- **A failed import row no longer affects the others.** Each order in an order import commits on its own, and a product or user row that fails in the database is reported against that row while the rest of the file imports (on PostgreSQL it used to abort the rest).

### Other behaviour changes

- `/api/v1` accepts bearer tokens only. Browser sessions are not accepted there.
- `POST /api/v1/purchase-orders/{id}/send` emails the supplier and returns `Purchase order sent`.
- **Queued and sent emails.** Sending a purchase order, invoice or shipment email records `queued_at` (`invoice_queued_at`, `customer_notification_queued_at`); `sent_at` (`invoice_sent_at`, `customer_notified_at`) is set only when the mail is delivered, so it is empty until the queue runs. The MCP send tools say the email was queued and return `queued_at`. A purchase order still moves from draft to sent when it is queued.
- **Plugins and the route cache.** Activating, deactivating or deleting a plugin rebuilds a cached route table (`php artisan route:cache`) so the plugin's pages appear or disappear straight away. If the rebuild fails, routes are left uncached. A plugin's main file now runs once for each application Inventoros boots rather than once per PHP process, so `route:cache` and `optimize` include plugin pages. Plugin authors: see [The main file](docs/PLUGIN_DEVELOPMENT.md#the-main-file).
- **Secure session cookie on new installs.** `.env.example` now has `SESSION_SECURE_COOKIE=false`, so the web installer works over plain HTTP (it failed with 419 before). The installer writes `true` when the site is served over HTTPS or `APP_URL` starts with `https://`, and `false` otherwise. Existing `.env` files are not changed; production should run over HTTPS with `SESSION_SECURE_COOKIE=true`.
- **Web installer: database and production settings.** The database step now migrates the database you enter (it switches the running request to that connection) and fails with an error if the tables are not there afterwards; before, with the shipped `DB_CONNECTION=sqlite` it could migrate into `database/database.sqlite` and report success. Finishing the installer writes `APP_ENV=production` and `APP_DEBUG=false` to `.env`. Existing installs are not affected; check that yours has both set.
- **Cancelled orders in sales figures.** Sales Analysis (orders, revenue, items sold, average order value, top products, daily trend, period comparison, and their exports) and the dashboard's revenue this month leave cancelled orders out, as the payment position and the analytics reports already did. Figures for periods with cancelled orders are lower than in 1.0.x. Sales by status still lists cancelled orders.
- **Sessions and cache before installation.** Until the installer has finished, sessions and the cache use files even when `SESSION_DRIVER` or `CACHE_STORE` is `database`, because those tables do not exist yet. Installed applications are unaffected.
- Invoice PDFs are named after the invoice number (`INV-000001.pdf`).
- REST reads of categories, locations and stock adjustments require `manage_categories`, `manage_locations` and `manage_stock`.
- The MCP `create_product` tool requires `create_products`.
- `settings.organization.users.*` redirects to `/users`, and the webhook `create` and `edit` routes were removed.
- **Organization email settings.** Each organization's provider is used only for its own mail and never changes the instance's mail config. Mail carrying a sign-in or set-password link (staff password resets and invitations, portal invitations and password resets) always uses the instance mailer, so configure `MAIL_*` in `.env`. An organization with no usable provider uses the instance mailer. SendGrid now sends through its SMTP relay (`smtp.sendgrid.net`, user `apikey`) and "PHP mail" through the sendmail transport (`MAIL_SENDMAIL_PATH`). Mailgun needs `composer require symfony/mailgun-mailer symfony/http-client`; without them the instance mailer is used and a warning is logged.
- **Document email limits.** Sending purchase orders and invoices (web, REST, MCP) is limited to 10 per user per minute and 500 per organization per day by default. Over the limit REST returns `429` with `error: rate_limited`. Adjust with the `DOCUMENT_EMAILS_*` variables above.
- **API token minting.** `POST /api/v1/tokens` never grants more than the calling token and the user's permissions. Without `abilities`, an admin using an unrestricted token still gets `*`; a non-admin gets the explicit list of permissions they hold (previously `[]`), and a non-admin holding none gets `422`. Requesting `*` or an ability the caller lacks is a `422`. Existing tokens are unchanged.
- **Approvals and tokens.** GraphQL `decideApproval` and `requestStockAdjustmentApproval` check token abilities like REST, and the approval listings (REST, GraphQL, MCP) only show request types the token has an ability for.
- **Order self-approval.** The user who created an order cannot approve it (REST `422`, `error: self_approval`) unless they are an admin and the organization's approvals setting "admins can self-approve" is on (the default).
- **User management.** Users with `edit_users` or `delete_users` who are not admins get `403` when editing or deleting an admin, a manager, or anyone holding permissions they lack.
- **Scheduled reports.** Recipients must hold `view_reports` and the view permission of the report's data source; others are rejected when saving and skipped when sending. Review existing schedules after upgrading.
- **Exports.** A generated export can only be downloaded by the user who requested it, or by an admin.
- **Purchase order totals.** Editing a purchase order always recomputes its total from subtotal, tax and shipping, including REST and GraphQL edits that change only shipping or tax. A PO whose new total reaches the approval threshold needs approval again before it can be sent, and a cleared tax or shipping is stored as 0.
- **Spreadsheet imports.** Laravel Excel is now 4.x with PhpSpreadsheet 5.x (fixes CVE-2026-59933 and related advisories). Imports pick the CSV, XLSX or XLS reader from the file's detected content, not its name, and the file name must end in `.csv`, `.txt`, `.xlsx` or `.xls`. Custom code that implements Laravel Excel concerns must match the 4.x signatures (for example `ToCollection::collection(): void`).
- **Shipments and warehouse access.** A user limited to some warehouses can only create shipments from those warehouses (web, REST and MCP return 403 otherwise).
- **Warehouse permissions.** The web warehouse pages check `create_warehouses`, `edit_warehouses` and `delete_warehouses` for creating, editing and deleting, as the REST API already did. Before, `view_warehouses` alone allowed all three. Grant those permissions to any custom role that should keep managing warehouses.
- **Database errors.** A database error during a web, REST or GraphQL action is logged and answered with the standard error page or an HTTP 500, instead of showing its SQL in a message or returning it in a 422. REST clients that treated every 422 from receiving, transfers, audits, work orders or order actions as a business refusal now see real failures as 500s.
- **Products sold by variant.** Their stock is the sum of their active variants' stock wherever stock is shown, valued or compared with `min_stock` and `reorder_point` (dashboard, reports, reorder suggestions, low-stock filters). `products.stock` itself is unchanged, and the REST and GraphQL `stock` field still returns it; read `total_stock` for the figure the app shows.
- **Sales Analysis exports.** The daily, status and top products exports have a Currency column after the first column (after SKU for products), and a day or status with orders in two currencies has one line per currency.
- **Receivables exports.** Both receivables exports have a Currency column after Customer.
- **Regional settings.** Currency and timezone are chosen from lists: a currency from `config/currencies.php` (or the one the organization already has) and a timezone PHP recognises. Saving an unknown code or timezone name is refused.
- **Localized validation messages.** Web and REST validation errors (the `message` and `errors` of a 422) are in the user's saved language, for REST the language of the token's user. Clients that match English error text should match on field names instead. The `lang/` directory is new; the cPanel and in-app updaters already copy it.

### License

Inventoros 2.0.0 and later are licensed under the [GNU Affero General Public License v3.0 only](LICENSE) (AGPL-3.0-only). Releases up to and including 1.0.8 remain under MIT. If you modify Inventoros and let others use it over a network, the AGPL requires you to offer them the source of your modified version.

### Getting help

- [GitHub Issues](https://github.com/Inventoros/Inventoros/issues)
- [Contributing Guide](CONTRIBUTING.md)
