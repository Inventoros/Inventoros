# Changelog

All notable changes to Inventoros are recorded here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/).

Full release notes, with the pull request behind each change, are on [GitHub Releases](https://github.com/Inventoros/Inventoros/releases).

## [Unreleased]

## [3.3.4] - 2027-01-02

Warehouse limits on dashboard and report totals, REST API messages in the user's language, and an activity log export that pages by key. No migrations. Read [UPGRADE.md](UPGRADE.md) if an API client matches on message text and the install's language is not English.

### Changed

- **Totals follow a warehouse-restricted user's warehouses.** The dashboard order, revenue and receivables tiles, the sales analysis, profit margin and ABC analysis reports, the organizations overview's order and shipment counts, and the customer order counts on REST (`GET /customers`, `GET /customers/{id}`) and GraphQL (`customers`, `customer`) count only the orders such a user can see, with the same rule as the order and receivables pages: orders with no warehouse stay visible. Users without a warehouse restriction see the same figures as before. Product and stock totals (stock value, low and dead stock, valuation, category performance, batch expiry) and the inventory turnover report stay organization-wide, like the products list.
- **REST API messages follow the request language.** Refusals, conflicts and not-found and permission answers that the REST controllers write themselves are now translated, with the strings added to all 14 languages. English text is unchanged.

### Fixed

- **Activity log export** pages by key, like the product, order and user exports, so entries written during an export can no longer repeat or skip a row.
- **MCP `record_payment`** refuses a payment date its column cannot hold (before 1970-01-02 or after 2038-01-18), as the REST payment endpoint does.
- **Streamed exports** with a configured page size of 0 or less read pages of 1,000 rows instead of never finishing.

## [3.3.3] - 2027-01-02

A large fix release: validation that matches the database on every surface, email addresses that ignore capitals, warehouse limits on more pages and reports, numbers and dates on the organization's day, a rate limit counter per route, and order and product imports that stream. Three migrations (two index migrations, each skipping an index that is already there, and a key on open scan sessions). Read [UPGRADE.md](UPGRADE.md) before updating: API, GraphQL and MCP clients that send a currency outside the configured list now get a 422.

### Fixed

- **Stock: archived records keep their names.** Finished stock transfers, stock audit lines (on the page, in its items list and over REST) and finished reservations still name a product, variant or location after it is archived, instead of showing "-" or `null`.
- **Stock: the default warehouse stays active.** It can no longer be deactivated, and an inactive warehouse cannot be made the default, on the web or over REST; an organization's first warehouse is always active. The check runs under the inventory lock, and the warehouse forms show the reason under Active. Making a warehouse the default after someone else deleted it says so instead of showing a 404.
- **Stock: variant stock is counted** in the warehouse page's on-hand, utilisation and product count, in a bin's contents at the scan station, and in the message for a short transfer line, which now names the variant.
- **Stock: values stay within what the columns hold.** Adjustment quantities and notes, adjustments that would take stock past the column range (checked under the adjustment lock, on every surface), counted quantities on stock audit lines, transfer quantities and warehouse fulfilment priorities are field errors instead of database errors. The transfer form accepts only live locations, products and variants of the organization, and a stock audit reports another organization's location or products as field errors instead of a 404 or dropping them.
- **Stock: cycle count run times are the organization's time.** The form read and showed the run time as UTC, so a Toronto schedule set to 06:00 ran at 01:00 local time. Runs now also keep their local time across daylight saving changes.
- **Stock: smaller fixes.** A draft stock audit is deleted only after it is read again under the audit lock, so one that started counting meanwhile is kept, and a draft whose location was archived can still be edited. The stock page opens unfiltered when the header warehouse was deleted or is no longer accessible. A reservation released by someone else meanwhile is reported as no longer active, and the reservations owner filter lists only owners of holds the user can see. Stock, warehouse, location, adjustment, transfer and audit list filters sent as a list (`?search[]=x`) or a text id are validated instead of answering 500.
- **Products.** Duplicating a product skips SKUs held by deleted products, keeps the SKU and name within 255 characters, starts without the original's barcode, makes one copy per click and is refused for a warehouse the user cannot access. The SKU check counts deleted products. A barcode generated from a SKU is refused when another product already has it. A deleted product is refused as a kit or assembly component. Bulk price changes are rounded once, half up to the cent, with exact decimal math, and are refused when they would push a price past the column limit. The price range counts variants without their own price at the product price. An unreadable image is a field error, and label bulk print with ids sent as a list answers 400, both instead of a 500.
- **Numbers and dates follow the organization's day.** ORD-, RMA-, PO-, WO-, ST- and BATCH- numbers, purchase order and invoice PDFs, report files, scheduled report emails, REST saved-report download names and the dashboard's 30-day stock movement chart used the server's (UTC) day, so an Auckland organization on 1 January got numbers and dates of 31 December.
- **Sales: warehouse limits.** A user limited to some warehouses can no longer edit, delete or cancel another warehouse's order, fulfil its backorders, open the return form for it or delete it over REST. The customer list's order counts, the pre-tracking banner, the receivables report, the report builder's orders source and the customers report's order counts cover only orders the user may see, and new-order notifications go only to users who may see the order's warehouse. Scheduled orders reports, and customers reports with order counts, are not mailed to recipients limited to fewer warehouses.
- **Sales: orders and returns.** A REST order delete keeps the order's lines, as the web delete does, so shipment lines, batch allocations and sold serials stay linked. An order line for a deleted product is a field error instead of a server error. A web order edit accepts only that order's own line ids, and a web return only an order of the organization that is not deleted, with lines of that order. Ship is no longer offered on an order held on backorder. An address or note over 16,000 characters written elsewhere can be saved again unchanged from the customer and order forms.
- **Purchasing.** A purchase order update that names the same line twice is refused (the line was counted twice in the totals). Receiving and editing accept only the purchase order's own line ids. A purchase order cancelled while it waited for approval can no longer be approved or rejected. A work order whose component need would overflow a line is refused with a form error, and the work order form loads bills of materials without a query per assembly. Report builder text filters match `%` and `_` literally and ignore case on PostgreSQL too, and a supplier's product count leaves out deleted products.
- **Fulfilment and the scan station.** A shipment cancelled while its label was being bought stays cancelled and the label is voided, and rates that come back after a label was bought no longer replace the carrier shipment, so a void refunds the right one. The message for a shipment line asking for more than is left names the item, not an internal line id. Two opens of the same document at once share one scan session instead of doubling the pick claims. A scan whose client id a colleague already used is refused instead of returning the colleague's scan, also when both arrive at the same moment. A station count and its undo lock the stock audit before its line, as the rest of the app does, so the two cannot deadlock. Scan station and approval ids too large for an integer answer 404, and a list-valued workflow filter on scan history is ignored, both instead of a 500. Approving an adjustment whose product was deleted or whose location was archived gives a message and keeps the request open instead of a 404. A warehouse-restricted approver can decide a sales order with no warehouse from the approvals inbox, as on the order page. A reversing transfer links back to the reviewed move it reversed.
- **Organizations and users: roles.** Editing a role no longer removes its permission sets (the edit page never sent them), and an update that leaves out the permissions, sets or description keeps them. A permission set that was switched off is listed on the role edit page, marked Inactive, so it can be removed.
- **Organizations and users: administrators and settings.** Administrators added from other organizations count when guarding the last administrator, and the check locks the organization, so two administrators demoting or deleting each other at the same moment cannot both succeed. The user export no longer filters on or reports a status and last sign-in that users do not have (it exported nobody on SQLite and failed on MySQL and PostgreSQL). Saving Mailgun or SendGrid settings with the secret left blank keeps the saved secret, as the page says. A very long email address no longer makes the staff or portal sign-in rate limit key too long for the database cache. Searching the organizations list matches `%` and `_` literally. Role descriptions and organization addresses are bounded to what their columns hold.
- **Platform: failed jobs and updates.** On the Failed jobs page an id too large for the column, or a job removed while it was retried, is reported as gone; the count of jobs left after Retry all is capped ("1000+") instead of reading every row, and no longer asks for another Retry all when none can be retried. An update request the scheduler never picked up records a result (`request_expired`) and an `update.failed` security event. The Updates page notices within seconds that an update run has died and offers Recover, instead of waiting 30 minutes.
- **Platform: webhooks, plugins and documents.** Only a failed webhook delivery can be retried, so a double click cannot send one twice, and a delivery whose retry cannot be queued goes back to failed. A test delivery or retry of a turned-off webhook is refused instead of being reported as sent. The plugins page reads activation status in one query and shows a malformed marketplace catalog entry instead of failing. PDF documents work on split shared-hosting installs ([#545](https://github.com/Inventoros/Inventoros/issues/545)).
- **API, GraphQL and MCP.** REST list filters sent as a list, or empty, no longer answer 500. A taken SKU, a deleted product in a request body, a category moved under itself or one of its subcategories, and purchase order line quantities past the column are 422s instead of server errors or silent writes. A non-numeric token id on revoke answers 404. Framework-rendered 401, 403 and 404 answers carry the documented `error` code. A saved-report update can clear its description, filters, sort and chart with `null`, must send columns when it changes the data source, and may resend its current data source without them. REST stock audits name archived products, variants and locations. Products count their variants only when the response includes `variants_count`. GraphQL order and line discounts are capped as on REST and MCP, and a zero stock adjustment quantity is refused on REST and GraphQL.
- **Imports and exports.** The low-stock product export uses the product list's rule, so a product low in one warehouse is included. Streamed exports page by key, so rows written during an export cannot shift or repeat rows, and `exports:prune` deletes the files a killed export leaves behind. Product import row numbers stay those of the file after a blank row at the end of a 500-row chunk (later rows were reported early, and the blank row not at all).
- **Interface.** Every stock adjustment type the server books has a label and can be filtered to. Order statuses in the sales analysis are translated, and translated words are no longer lower-cased inside sentences. The Approvals menu item shows for users who approve sales orders. Numeric report builder filters save. Validation errors now show on the customer edit form, the email settings, report builder filters, sort, chart and description, permission sets, payment notes, purchase order shipping, parcel size and the bulk price modal. A refused plugin upload says why. Delete, cancel and duplicate buttons, and the create supplier link, are hidden from users without the permission. The product bulk action buttons are freed when a request fails, and pressing Camera again keeps the scanner in camera mode. Keyboard users can open the plugin and product image file pickers; icon-only buttons and the variant, notes, kit quantity and test email inputs have accessible names; selected images, SKU patterns, permission sets and email tabs are announced, and the email settings tabs are real tabs with arrow-key support.
- **Security hardening.** The returns list, return page and new return form send only the order's number and currency, not its customer details, notes or other lines. The plugins page no longer sends each plugin's path on the server. REST stock audits read only the user and location columns they show. Web returns, order edits and purchase orders no longer confirm whether another organization's ids exist. Webhook URLs must be `http` or `https` (other schemes always failed to deliver). The global search term is validated (a list or more than 255 characters is a 422).
- **Translations.** Many server messages that were English only are now translated in all 14 languages, among them the bulk product, product import, image, component and inline supplier and category answers, the return, payment void, portal contact and portal password reset messages, the purchase order, quick reorder, work order, cycle count and report builder messages, the marketplace install and update messages, the missing EasyPost key messages, the customer portal switch, the activity log category filter and the last administrator refusal.

### Changed

- **API, GraphQL and MCP accept only configured currencies.** Orders and customers take a currency listed in `config/currencies.php` or the organization's own; purchase orders also take their supplier's currency. Codes are three letters in any capitals and are stored in capitals. Any other code used to be stored as sent and now gets a 422. A customer or purchase order keeps its current code when it is saved again. The web customer and purchase order forms follow the same rules. The REST reference (`x-accepted-currencies`), the GraphQL argument descriptions and the MCP tool descriptions list the accepted codes.
- **More 422s for values the columns cannot hold**, over REST and, where they take the field, GraphQL and MCP, as on the web: orders (dates outside 1970-01-02 to 2038-01-18, addresses and notes over 16,000 characters), customers (a credit limit above 9,999,999,999.99, addresses and notes over 16,000 characters), payments (`paid_at` outside the same dates), purchase orders (line quantities above 2,147,483,647, a line id of another purchase order, the same line twice), products and variants (prices above 99,999,999.99, stock outside the integer range), stock adjustments (zero or outside the integer range) and locations (a code another live location of the organization already has). These used to fail in the database with a 500 on MySQL, MariaDB and PostgreSQL, or were stored.
- **Email addresses ignore capitals.** Sign-in on the web and over REST, password reset links and resets, the known-browser check and lockout logging find the account whatever capitals are typed. A new address that differs from another account's only in capitals is refused at registration, on the Users screen, in the profile and account settings, and over REST. Addresses set by an administrator are stored in lowercase. Existing accounts are not changed; UPGRADE.md says what happens to addresses two accounts already share.
- **`status[]` filters use every value.** REST lists of orders, purchase orders, returns, stock audits, transfers, webhook deliveries, work orders, serials and shipments list rows with any of the statuses sent as `status[]=`. Before, a status sent as a list answered 500 on most of them.
- **Each throttled route has its own rate limit counter.** A plain `throttle:N,M` keys on the user, or on the IP for guests, so all such routes shared one counter: 31 exchange-rate quotes from the purchase order form locked the organization switch, 7 scans locked Send test email, and 5 portal sign-in attempts locked staff Forgot password from the same office. Every web route and the REST sign-in now count separately, with the same limits. Three pairs still share a counter each: the staff password reset link and reset, the same two in the portal, and email verification and its resend.
- **API clients get translated work order and purchasing errors.** The refusals of the work order service (status rules, stock, kits, variants, serials, warehouse access) and of the purchasing services (editing, cancelling and receiving purchase orders, line tax, receiving locations, sending, approval, quick reorder) are now translated, so REST, GraphQL and MCP clients get them in the user's language, as web users do. Messages the REST controllers write themselves, such as "Only draft purchase orders can be deleted", are still English.
- **Location codes are unique within an organization**, on the web and over REST. A location that already shares its code with one saved before can still be edited keeping its code.
- **Report builder requests** take at most 50 filters and 100 columns, in the builder and for REST saved reports.
- **Order and product CSV and XLSX imports are read a row at a time**, so memory no longer limits their size: a 50,000-row order or product file stays within a 192 MB PHP memory limit (a 50,000-row order CSV ran out of memory before). Each queued attempt still stops after 10 minutes, so the installation guides give a size guide. A queued product import that is stopped carries on after the last 500-row chunk it saved when it is tried again. An XLSX damaged partway fails at once and saves nothing, instead of being tried again. An order import keeps its rows in a temporary file in `storage/framework/cache/laravel-excel` (up to six times the upload) and stops with a clear message before creating any order if the disk fills up; import temp files are removed even when the worker is killed, and `exports:prune` deletes any a day old. Results are the same, apart from the row number fix above. XLS files and user imports are read as before.
- **Dependencies:** openspout/openspout 5.21, for the XLSX reader advisory GHSA-2fvc-2hc6-3v92.
- **Release pipeline:** the image push fails unless it reports exactly one digest, and a registry host (including `localhost`) in `DOCKERHUB_IMAGE` is refused before anything is pushed.

### Added

- **Indexes** on webhook deliveries (by webhook and age, for the webhook page and `webhooks:prune`) and on `expiration` of the `cache` and `cache_locks` tables (for the nightly prune). Each is skipped when the table already has an index on the same columns.
- **One open scan session per user, workflow and document**, enforced by a new `open_key` column on `scan_sessions` with a unique index.
- **`interrupted`** in the `admin/update/status` answer: true when an update or restore record is there, is not waiting for the scheduler, and nothing holds its run lock.

## [3.3.2] - 2026-12-30

Large exports that stay within memory, signed provenance on Docker images, and a stable line order. No migrations.

### Changed

- **Product, order, order-line and user exports are written row by row**, both direct downloads and queued exports, so memory stays flat: a 50,000-line export fits in a 192 MB PHP memory limit (it ran out of memory before). Headings, cell types, values and formula escaping are unchanged; whole numbers are stored as `10` rather than `10.0`, the same value. Uses the new dependency openspout/openspout (MIT). Imports, report exports and the activity log export are unchanged, and `EXCEL_CACHE_DRIVER` now only affects those.
- **Lines of orders, purchase orders and shipments are always listed by id** on GraphQL, REST, MCP, the order page and packing slips. Before, the database could return them in any order. An order's shipments are still listed newest first.

### Added

- **Docker images carry a signed build provenance attestation again**, for the exact image that was tested and pushed, on GHCR and the Docker Hub mirror. Verify with `gh attestation verify oci://ghcr.io/inventoros/inventoros:3.3.2 --owner Inventoros`.

## [3.3.1] - 2026-12-30

A PostgreSQL fix and dependency updates. No migrations.

### Fixed

- **PostgreSQL: permanently deleting an organization.** The security log entry for the deletion was refused by the database and cancelled the rest of the transaction. The entry is now written separately, so the rest of the work is kept.

### Changed

- Dependencies updated within their current versions, including Laravel 13.50, Symfony 8.2.3, Guzzle 8.9, PhpSpreadsheet 5.14 and vue-i18n 11.7. `composer audit` and `npm audit` report nothing.

## [3.3.0] - 2026-12-30

Updates that survive a cut-off request, a failed jobs page, review-after approval for scan station moves, and a release pipeline that waits for green tests. Two migrations. Read [UPGRADE.md](UPGRADE.md) before updating: updates can now run from the scheduler and wait for running background jobs.

### Added

- **Updates follow through a cut-off request.** The Updates page polls a new status endpoint while an update, restore or recovery runs, so a proxy timeout or closed connection no longer ends in "connection lost". It gets through maintenance mode with the bypass link.
- **Updates run from the scheduler** when it ran in the last 3 minutes with the same PHP major.minor version and OS user as the web server. The page hands the update over and follows it; a request not picked up within 3 minutes runs in the browser request instead, and a waiting request can be withdrawn (it is withdrawn automatically after 5 minutes). Turn it off with `INVENTOROS_UPDATE_VIA_SCHEDULER=false`. The Updates page shows the scheduler's PHP version next to the web server's.
- **Updates and restores wait for running background jobs** on database queues for up to `INVENTOROS_UPDATE_DRAIN_SECONDS` (default 120) and otherwise refuse with nothing changed. Redis and SQS queues only get a warning.
- **Failed jobs page** under Settings for installation administrators: see, retry (50 at a time) and delete failed background jobs without a shell. Job contents never reach the browser. Failed imports cannot be retried, since the upload is deleted when an import fails.
- **Review-after approval for scan station moves.** With stock transfer approval on, **Settings > Organization > Approvals** can be set to "Review after the move (scan station moves only)": station moves are booked at once and raised for review. Acknowledging accepts the move; rejecting reverses it with a second transfer, refused if the stock has moved on or the move was already undone at the station. Everything else keeps "approve before". REST, GraphQL, MCP and hook payloads gain `kind` (`approval` or `review`) and `reversal_transfer`.
- `app:update --run-requested` runs an update the page handed to the scheduler.

### Changed

- **Exports and order imports fail after one try** instead of being retried, with a clear "ran out of memory or was stopped" error for an export whose worker died. The spreadsheet cell cache stays in memory by default; `EXCEL_CACHE_DRIVER=batch` moves it to files (one per cell above the batch limit, so mind inode quotas).
- **`app:update` exit code 2** also covers jobs still running, an update waiting for the scheduler, and a handed-off update whose bypass secret is missing.
- **Documented database minimums** are MySQL 8.4, MariaDB 10.11 and PostgreSQL 15. Nothing refuses older servers yet.
- **PHP 8.5 is the newest supported version**; the installer refuses 8.6 until CI tests it.
- **Release pipeline:** a release is published only after the required checks pass on its commit; the Docker image pushed is the one that was smoke-tested; `latest`, `3` and `3.3` move only for the newest release of their line; the base image is pinned by digest. Images no longer carry a provenance attestation.
- CI tests MySQL 8.4, MariaDB 11.4, PostgreSQL 15 and 17, PHP 8.5, static analysis, workflow linting and upgrading from the previous release.

### Fixed

- A test of scheduled task failures could fail when the first run crossed a second.

## [3.2.7] - 2026-12-30

Reliability of updates, the scheduler, Docker and the installers, plus small fixes. One migration (an index for scan history pruning). Read [UPGRADE.md](UPGRADE.md) before updating: `app:update` exit codes, the Docker image pin and SQLite defaults change.

### Changed

- **`php artisan app:update` exit codes:** 0 when it did what was asked or had nothing to do, 1 when it failed (now including GitHub being unreachable, which used to exit 0), 2 when it refused to start (another update or restore running, an unfinished one to recover, not enough disk space, or the site already running again on Recover). `--restore --no-interaction` needs `--force`.
- **Only the three newest pre-update backups are kept** after an update succeeds (`INVENTOROS_UPDATE_KEEP_PRE_UPDATE_BACKUPS`, at least two). Pre-update backups leave out `storage/logs` and `storage/app/private/exports`. Backups you take yourself, the newest backup and the one an unfinished update needs are never deleted.
- **The Docker production file pins the release it came with** instead of `latest`, and `install.sh` refuses to cross a major version unless you pass `--allow-major` (also with an explicit `--version`).
- **SQLite uses WAL** with a 5 second busy timeout and immediate transactions. On a network file system (NFS, SMB) set `DB_SQLITE_JOURNAL_MODE=delete`.
- **`/up` checks the database** and answers 500 while it is unreachable.
- **Report date filters use the organization's day**; order dates are calendar days.
- Scan history retention is configurable with `SCAN_HISTORY_DAYS` (default 180) and pruned through an index. Failed jobs older than 30 days and expired database cache rows are pruned nightly.
- Release lookups are cached and time out sooner.

### Fixed

- An update or restore killed before it recorded anything no longer blocks updates for three hours; its lock is released once no update is running.
- Temp file cleanup respects the update run lock, and the app starts in a fresh process after an update.
- The updater checks that `VERSION` is writable before it changes anything.
- A backup started from the Updates page keeps running past PHP's request time limit (up to 10 minutes) and when the browser is closed; a database dump it leaves behind is removed after a day.
- Scheduled tasks get overlap windows that fit how long they run, and a task that keeps failing shows a warning to admins on the dashboard.
- Docker gives migrations 10 minutes before health checks count, and the container stops with a clear error when the database never comes up.
- The web installer writes `.env` atomically and marks the install finished last.
- Negative bin quantities are set to 0 when the column becomes unsigned, and each one is logged with its product, location and old quantity so it can be recounted.
- Approve and reject are hidden on cancelled transfers.
- Changing a purchase order line's variant resets its destination.
- Rounding in the work order start check.

## [3.2.6] - 2026-12-30

Scan station and approval follow-ups. One migration (an index and a stored setting). Read [UPGRADE.md](UPGRADE.md) before updating.

### Added

- **Record free serials scanned at Verify.** When a packer scans a free unit of the right product that the order does not hold, **Record scanned serials** on Done writes it to the order line in place of an assigned serial that was not scanned. A serial scanned in the session is never released, and recording is refused on short lines, lines with a unit verified without its serial, shipments a station pick created, and lines partly shipped outside the station. Controlled by **Settings > Organization > Scan station** (`verify_serial_substitution`): on for new organizations, off for organizations that existed before 3.2.6. Needs `edit_products` and access to the product's warehouses.
- **Record the serial of an Unreadable unit later.** From **History**, **Record serial** on a unit verified without its serial confirms it or records it by the same rules. The activity log gets a `serial_unreadable_resolved` entry linked to the original one.
- **Variant stock at the scan station.** Move, adjust and blind-receive variants per location, under the same warehouse limits as transfers and adjustments in the app.

### Fixed

- Scan history pruning keeps a pick while its shipment has not left, so a shipped status corrected later still lets the station swap units.
- Approvals record whether approving booked the stock transfer, for every approval type.
- The station and its code lookup share one warehouse-access rule.
- Scanning a product sold by variant at the station is refused with a clear message instead of failing without a record.
- Scan sessions are indexed by shipment.

## [3.2.5] - 2026-12-30

A security hardening release that closes the remaining items from the December security review. One migration (a column and index on API tokens). Read [UPGRADE.md](UPGRADE.md) before updating.

### Security

- **Sign-in counting.** Web, API and two-factor attempts are counted before the password or code is checked, so parallel guesses can no longer slip past the limit.
- **Customer portal sign-in limit.** After 20 wrong passwords for one contact within an hour, portal sign-in for that contact pauses, except in a browser that has signed in to that contact before. Staff can clear the limit from the customer's page, and operators with `php artisan inventoros:unlock-sign-in <email> --portal --organization=<slug>`. Lockouts are logged as `portal.lockout`.
- **Step-up password guessing.** Running out of attempts at a password check records `auth.password_check_locked`, emails the account holder and alerts administrators who turned on user activity alerts, at most once every 15 minutes.
- **Minted API tokens.** A token created with `POST /api/v1/tokens` is revoked together with the token that minted it, at any depth. New tokens in **Settings > API tokens** default to 90 days; "Never" is still available.
- **Security trail.** Every security event is also written to the application log at `warning` level, with the actor's id, email and name, and the OS user and hostname for console runs, so a database restore cannot erase it. Clearing lockouts from the console is recorded (`auth.sign_in_unlocked`, `portal.sign_in_unlocked`, `two_factor.unlocked`).
- **Return notes.** Returns have a separate internal notes field for staff, which the customer portal never shows.

### Fixed

- Scheduled reports are sent through the organization's own mailer.
- Changing your own email keeps the browser's known-device mark, so you are not asked to verify the same browser again.
- When the organization's SMTP host resolves to several checked addresses, sending falls back to the next one (up to three, 10 seconds each) instead of failing on the first.
- The dark-mode checkbox tick now meets contrast guidelines (5.2:1).
- Deleting your own account on PostgreSQL no longer leaves the deletion unlogged and the rest of the request failing; the activity log records it without an actor.
- `inventoros:unlock-sign-in` refuses an `--organization` number that is both an id and another organization's slug, and says which value to pass.

## [3.2.4] - 2026-12-30

A security release from an internal review of who can see what. No migrations, permissions or settings. Several pages, API responses and documents now send less data to users without the matching permission, and warehouse limits now cover orders. Read [UPGRADE.md](UPGRADE.md) before updating.

### Security

- **Purchase order documents** [#524](https://github.com/Inventoros/Inventoros/issues/524). The PDF and email leave out the supplier's contact details unless the sender holds `view_suppliers` or the supplier is the only recipient, and `sent_to` is hidden without `view_suppliers` or `edit_purchase_orders`.
- **A return's sales order in GraphQL** [#525](https://github.com/Inventoros/Inventoros/issues/525). `ReturnOrder.order` is null without `view_orders`; new `order_number` and `customer_name` fields cover the common case.
- **Nested products** [#526](https://github.com/Inventoros/Inventoros/issues/526), [#540](https://github.com/Inventoros/Inventoros/issues/540). Without `view_products` (role and, for the API, token), products inside orders, purchase orders, returns, transfers, adjustments, audits and suppliers carry only id, name and SKU over REST, GraphQL and the matching web pages.
- **MCP recipient refusals** [#527](https://github.com/Inventoros/Inventoros/issues/527) no longer list the addresses on file.
- **The stock adjustment page** [#528](https://github.com/Inventoros/Inventoros/issues/528) sends only the reference's number and link, not the referenced record.
- **Customer orders and invoice recipients** [#529](https://github.com/Inventoros/Inventoros/issues/529). The customer page lists orders only with `view_orders`, and `invoice_sent_to` is hidden without `view_customers` unless the caller typed it.
- **Payment responses** [#530](https://github.com/Inventoros/Inventoros/issues/530) leave out the order's payment position without `view_payments`.
- **The organization record** [#531](https://github.com/Inventoros/Inventoros/issues/531) is no longer sent with the product and customer pages.
- **Colleague details** [#532](https://github.com/Inventoros/Inventoros/issues/532). Pages that name colleagues send only their name; emails need `view_users`.
- **Warehouse limits** [#533](https://github.com/Inventoros/Inventoros/issues/533), [#534](https://github.com/Inventoros/Inventoros/issues/534). For users limited to some warehouses: location labels, location pickers, the dashboard stock figures and orders now follow those limits. Orders bound to another warehouse are hidden on every surface (pages, invoices, exports, search, the dashboard, REST, GraphQL, MCP), and changing them, including recording, refunding or voiding payments, is refused. Orders with no warehouse stay visible to everyone.
- **Portal contacts** [#535](https://github.com/Inventoros/Inventoros/issues/535). An organization member's own email address is refused as a customer portal contact.
- **Saved exports** [#536](https://github.com/Inventoros/Inventoros/issues/536) need the matching view permission to download.

## [3.2.3] - 2026-12-29

A security release fixing four access-check bugs reported privately. No migrations, permissions or settings. Read [UPGRADE.md](UPGRADE.md) before updating.

### Security

- **Shipment reads follow warehouse limits** ([#520](https://github.com/Inventoros/Inventoros/issues/520)). A user restricted to some warehouses could list and open shipments from other warehouses through REST (`/api/v1/shipments`, `/api/v1/shipments/{id}`, `/api/v1/orders/{id}/shipments`), GraphQL (`shipments`, `Order.shipments`) and the MCP `list_shipments` tool, though changing them was already refused. Reads now apply the same limits as writes, including hiding shipments with no warehouse.
- **GraphQL supplier details check the token** ([#521](https://github.com/Inventoros/Inventoros/issues/521)). Supplier contact details, payment terms and notes nested under products, purchase orders and other types checked the user's role but not the API token, so a token issued without `view_suppliers` could read them. Both must now allow it.
- **The order edit page sends only the customer picker fields** ([#522](https://github.com/Inventoros/Inventoros/issues/522)). It sent the whole linked customer, including tax ID, credit limit, payment terms and notes, to users with `edit_orders` but not `view_customers`.
- **Purchase orders hide supplier details without `view_suppliers`** ([#523](https://github.com/Inventoros/Inventoros/issues/523)). The purchase order pages, the REST purchase order resource and the MCP `get_purchase_order` tool returned the whole supplier record. Without `view_suppliers` (role and, for the API, token) they now return the supplier's id, name, code and currency; the email is kept for users who can send purchase orders.

## [3.2.2] - 2026-12-29

One migration: a unique index on batch numbers per product, skipped on installs that already have duplicate numbers. New REST endpoint: `PUT /api/v1/products/{product}/batches/{batch}`. New command: `inventoros:batches:ensure-unique-index`. No new permissions or settings. Read [UPGRADE.md](UPGRADE.md) before updating.

### Added

- **Rename a batch.** `PUT /api/v1/products/{product}/batches/{batch}` changes a batch's number or notes. It needs `edit_products`, and the new number must not be used by another batch of the same product.
- **Untracked units are shown.** A serial- or batch-tracked product whose stock is higher than its serial or batch records says how many units have no record. Creating such a product with opening stock, on the form or by import, warns that the units have no serial or batch records yet; it is not refused, as receiving a purchase order works the same way.

### Changed

- **The tracking type cannot change while a product holds units.** Editing a product on the web, through `PUT /api/v1/products/{id}` or the GraphQL `updateProduct` mutation now refuses to change its tracking type while the product (or one of its variants) has stock or serial or batch records, the same rule the product import has applied since 3.2.1. Sending the tracking type it already has still saves. An explicit `"tracking_type": null` is refused with a validation error instead of a server error.
- **Tracked-stock reconcile only lowers stock when asked.** `inventory:reconcile-tracked-stock --fix` still raises stock to match serial and batch records, but now lowers it only with `--allow-decrease`, and otherwise lists the products it would have lowered. Before, it booked a tracked product's opening stock down to zero.
- **Report money columns use each row's currency.** In the report builder, order, purchase order and product amounts are shown in the currency of their own row, not the organization's. Exports with such a column gain a **Currency** column at the end. A purchase order's converted total is still in the organization's currency.
- **Batch numbers are unique per product.** A product cannot have two batches with the same number; adding a duplicate is refused. Generated numbers (`BATCH-YYYYMMDD-0001`) count up correctly past `-9999`, are retried if two are taken at the same moment, and ignore numbers typed with the day's prefix but another ending. Another product may still use the same number.
- **Inter-company transfers match lots the way the database does.** An incoming lot number that matches a destination lot as the database compares them (on MySQL, ignoring case) tops up that lot instead of failing.
- **Partial transfers keep the primary location.** Completing a transfer moves a product's primary location only when the transfer empties it: the source was the primary location and holds none of the product afterwards. Before, any transfer of the product moved it.
- **Location reconcile reports what it skipped.** `inventory:reconcile-location-stock --fix` counts a product as fixed only when it booked something, lists products it skipped (for example, no primary location) with the reason, and carries on past a product that fails.
- **Products marked as having variants but with none are sold by the product.** A product with "has variants" on and no variants (active or inactive) can be ordered, bought, reserved, planned, transferred and used in kits as a plain product. A product with any variant still needs one on each line.

## [3.2.1] - 2026-12-29

No migrations, permissions or settings. The product CSV gains two columns, and approval answers on REST, GraphQL and MCP gain `transfer_status`. Read [UPGRADE.md](UPGRADE.md) before updating.

### Added

- **Tracking type and Serial scan at Verify in the product CSV.** Product exports and the import template gain `tracking_type` (`none`, `batch`, `serial`; `lot` reads as `batch`) and `verify_serial_scan` (`required`, `optional`), so an exported file imports back unchanged. A missing column or blank cell keeps the product's value; any other value fails the row. The tracking type cannot change on a product that has stock (its own or its variants') or serial or batch records, nor switch to serial or batch in a row that also books stock; such a row fails and the product is not changed. The columns come before **Inventoros Text Encoding**, after the existing ones.

### Changed

- **The API and MCP say when approving booked a move.** Approving a scan station move through REST now answers `Request approved and completed`, and the MCP tool says the transfer is booked and its stock has moved, as the web page already did. Approval items on REST, GraphQL and MCP gain `transfer_status`, the transfer's own status, so a client can see the transfer was completed without reading the message.
- **Undoing an Unreadable scan is logged.** Undoing a unit verified without its serial writes a `serial_unreadable_undone` activity entry naming who undid it, the scan, the `serial_unreadable` entry it reverses and who made the override. The original entry is not changed.

## [3.2.0] - 2026-12-28

Five migrations: two on stock transfers (the approval flag and its backfill for moves already waiting), one adding a product setting, one adding a refusal code to scans, and one granting the new permission to the built-in Administrator and Manager roles. New permission: `verify_without_serial`. New product setting: `verify_serial_scan`. New REST endpoint: `POST /api/v1/orders/fulfillment-plan`; new MCP tool: `plan_order_fulfillment`. No new environment settings. Read [UPGRADE.md](UPGRADE.md) before updating.

### Security

- **Dependencies.** egulias/email-validator 4.0.7, league/commonmark 2.12.0, masterminds/html5 2.15.1 and nette/utils 4.1.7, for advisories published on 2026-12-28 (SMTP command injection and slow validation in email address checks, unlimited fetching in Markdown embeds, slow parsing of deeply nested HTML, and slow text-to-ASCII conversion).

### Added

- **Choose the warehouse on a new order.** The new order form has a Warehouse field listing the active warehouses you can access. It starts on the warehouse you are working in, then the default warehouse, then the first one listed, and never on one you have no access to.
- **Compare warehouses for a new order.** Once a new order has lines, **Compare warehouses** shows which of the warehouses you can access can fill every line from its own bins, what is short, what is already in transit, and which bin transfers from your other warehouses would cover the rest. **Use warehouse** sets the order's warehouse, and users with `transfer_stock` can open a suggested transfer already filled in. Kit lines count as their components. The comparison reserves and moves nothing. It needs both `create_orders` and `view_products`, and is also available as `POST /api/v1/orders/fulfillment-plan` and the MCP tool `plan_order_fulfillment`.
- **Prefilled stock transfers.** The new stock transfer form accepts `from_location_id`, `to_location_id`, `product_id`, `product_variant_id` and `quantity` in its address and opens filled in, showing the source's stock straight away. The source must be a location you can send from.

### Changed

- **The Linux installer backs up before it upgrades.** `install.sh` now downloads the new image first, stops the app, and saves the database, `.env` and Compose files to `backups/` in the installation directory. If the download or the backup fails, nothing is upgraded and the old release keeps running. `--no-backup` skips it. The guide has the [steps to restore one](docs/site/sections/installation-linux.md#restoring-the-backup).
- **Scan station moves are booked when approved.** Approving a move held for approval at the scan station now completes its transfer, as the approver, instead of leaving the goods booked in the source bin until someone completes it on the transfer screen. If the transfer cannot be completed (no access to the source warehouse, or the source bin no longer holds the stock), the approval is refused with the reason and the move keeps waiting, so it can be rejected instead; the REST API answers `422` `invalid_state`, and MCP and GraphQL return the reason as an error. The approver needs `approve_stock_transfers`, not `transfer_stock`. Transfers created on the transfer screen are approved as before. On the Pending approvals page such a move says "Scan station move: approving it books the transfer.", and approving it confirms "Request approved and completed."; approval items in the REST API, GraphQL and MCP carry `complete_on_approval` to tell them apart. Two migrations: one adds `complete_on_approval` to stock transfers, the other sets it on station moves already waiting for approval, so moves held before the update are booked when approved too. Reject any of those whose stock was already corrected another way, as [UPGRADE.md](UPGRADE.md) explains.
- **Verifying a shipment checks serials against that shipment.** At the scan station, a serial scanned while verifying a shipment is flagged when a station pick put it into another shipment of the same order that is not cancelled, and the message and result name that shipment. A serial scanned for a shipment created outside the station passes unless a station pick put it into another shipment of the order, because core does not record which serials left in such a shipment.
- **Verify asks for the serial of serial-tracked products.** At the scan station, scanning the plain barcode of a serial-tracked product that is on the order or shipment being verified is refused with "Scan the serial number of ...", as pick already does. A new product setting, "Serial scan at Verify", can be set to Optional to accept the product's own barcode as before. Variant lines and products that are not on the document are verified by barcode as before. The serial must be one the order holds, so on orders picked outside the station, which keep the serials assigned when the order was created, set the product to Optional or pick at the station (see [UPGRADE.md](UPGRADE.md)). The setting is `verify_serial_scan` (`required`, `optional` or null for required) on the product in the REST API, GraphQL and the MCP product tools. A refused scan now carries `refusal_code` (`serial_required` here) in the station's JSON. Two migrations add `verify_serial_scan` to products and `refusal_code` to scans.
- **Verify a unit whose serial cannot be read.** After Verify asks for a serial, a user with the new `verify_without_serial` permission can press **Unreadable** or scan `CMD:UNREADABLE` to verify that unit at product level, without its serial, one unit at a time. Each one is written to the activity log (`serial_unreadable`) with the session, product and user. The summary on **Done** lists, per line, how many units were verified without their serial. Others who send `serial_unreadable` are refused with "You may not verify without the serial." A migration grants the permission to the built-in Administrator and Manager roles; custom roles need it added. Print the command barcode sheet again to get `CMD:UNREADABLE`.

## [3.1.5] - 2026-12-28

Two migrations: a table that records the highest version of each plugin installed, and an index on orders by customer where the database has none. No new permissions. New settings: `PASSWORD_CHECK_BREACHED`, `API_LOGIN_TOKEN_DAYS` and `INVENTOROS_PLUGIN_ALLOW_DOWNGRADE`; `SESSION_ENCRYPT` now defaults to on. New command: `inventoros:unlock-sign-in`. Read [UPGRADE.md](UPGRADE.md) before updating.

### Security

- **Warehouse access policy.** Only administrators and users with `access_all_warehouses` can change "restrict users to assigned warehouses". Before, a warehouse-restricted user with `manage_warehouse_users` could turn it off and give every unassigned account access to every warehouse.
- **Emailed invoices.** An invoice emailed from the web or the API shows payments only when the sender can see payments, and never includes internal payment references. An invoice sent by someone without `view_payments` therefore shows no amount paid or balance due. Plugin invoice renderers receive the same decision.
- **Plugin code needs an administrator.** Uploading, installing or updating from the marketplace, and activating a plugin now need an administrator of the plugin administrator organization as well as `manage_plugins`.
- **Plugin downgrades.** A signed plugin upload older than a version installed before (recorded from this release on) is refused. Set `INVENTOROS_PLUGIN_ALLOW_DOWNGRADE=true` to allow it.
- **Password re-checks are limited.** Confirming your password, changing your password or sign-in email, creating an API token, turning two-factor sign-in on or off, deleting your account and resetting stock allow 5 wrong passwords per 15 minutes, and each wrong password is recorded in the security log.
- **Sign-in is limited per account** as well as per address: 20 wrong passwords for one email within an hour, from anywhere, block that email for the rest of the hour. A browser that has signed in to the account since this update is not held. A password reset or `php artisan inventoros:unlock-sign-in <email>` clears the limit.
- **Password policy.** New passwords need 12 characters and must not appear in a known breach (checked with api.pwnedpasswords.com, skipped after 5 seconds if it cannot be reached; `PASSWORD_CHECK_BREACHED=false` turns the check off). Stored passwords keep working.
- **API tokens expire.** Tokens from `POST /api/v1/login` expire after 30 days (`API_LOGIN_TOKEN_DAYS`). Tokens from `POST /api/v1/tokens` default to 90 days and never outlive the token that created them. Existing tokens are unchanged.
- **Organization SMTP.** Mail for organizations other than the administrator organization connects to the address its host check approved, so a host name that changes its answer between the check and the connection cannot reach an internal address. The certificate is still checked against the configured name.
- **TLS for SMTP.** Encryption "TLS" now requires the server to offer STARTTLS, and SendGrid always requires TLS. "Send test email" says when a relay does not offer TLS.
- **Sessions are encrypted by default**, including on Docker. Where encryption was off, everyone is signed out once.
- **Security log.** Records who uploaded, installed, updated, activated, deactivated or deleted a plugin; started, finished or failed an update; created, deleted or restored a backup; created, changed or deleted a webhook (host only, never the secret or any part of the path); and changed shipping or exchange-rate settings (which settings, never their values). Password and sign-in email changes are recorded with who made them, and the account is told by email (an email change also at the old address).

### Fixed

- **Dashboard and reports on MariaDB 11.8.6** (the Debian 13 package) no longer fail with "isn't in GROUP BY" when adding up stock value.
- **Ticked checkboxes** that have a background colour class now show their fill.
- **Order emails** show totals in the order's currency, with that currency's decimal places, instead of a dollar sign.
- **Barcode labels** print one label per page without the toolbar and show the product name. A barcode type the code cannot be printed as gives a clear message.
- **Product form** has a Scan button on the barcode field.
- **Camera scanning** uses the browser's barcode reader on the whole frame when the browser has one, and the existing decoder on a larger area otherwise. Closing the scanner while the camera starts now turns the camera off, and no scan is reported after it closes.
- **Purchase order receipts and reorders** are dated on the organization's day instead of the server's.
- **SMTP hosts given as a bare IPv6 address** now connect.
- Fewer repeated role queries per page, and an index on orders by customer where the database had none (PostgreSQL and SQLite).

## [3.1.4] - 2026-12-27

No migrations, no new permissions and no new settings.

### Changed

- **Documents with no warehouse at the scan station.** A warehouse-restricted user can no longer open a pick or verify session on an order or shipment that has no warehouse, and scanning one answers like an unknown code. This matches core's pick lists and shipment API. Installs where orders often have no warehouse should assign one, or give pickers access to all warehouses.
- **Open sessions follow access changes.** Every use of an open scan station session on an order, shipment or stock audit checks access again: if the user loses access to its warehouse or audit, or the workflow's permission, the session can no longer be shown, scanned into or finished (403). It can still be cancelled from the tab that has it open, or by an admin from History.

### Fixed

- **Pick holds.** A pick is refused when it opens, and on every scan, if the order is on backorder or holds preorder items before their release date. Before, the picker found out only at Done, after the units were off the shelf. Scanning such an order while you already have a pick open on it returns that session, says why it is held and how to abandon it.
- **Serial and lot lines added after a pick opened.** A serial- or batch-tracked line with no line in the session (for example, its pending shipment was cancelled after the pick opened) now takes the scanned serial or lot instead of asking for it forever.
- **Stock audits at the station.** The station applies core's stock audit access rule, so a restricted user can count a whole-warehouse audit of their own warehouse.
- **Identify.** Stock in bins the user cannot see is shown as "In other warehouses" instead of "Unassigned", and a scanned variant shows its own bins and stock.
- **Scan history cleanup.** `scan:prune-history` keeps a finished pick whose order is still pending or processing and whose shipment has not been cancelled, so its serials stay protected and old station shipments are no longer treated as shipped elsewhere.

## [3.1.3] - 2026-12-26

No migrations, no new permissions and no new settings. One new command barcode, `CMD:ABANDON`.

### Security

- Updated `nesbot/carbon` to 3.17.0 for two advisories about quadratic CPU time when parsing long localized dates, durations and interval formats (GHSA-5cvh-686p-h46c, GHSA-3hfg-7jjg-93f8).

### Fixed

- **Scan station undo held for approval.** When the reversal of an undo is held for approval, the original scan is no longer marked undone. The history shows it as "undo pending" until the request is decided: approved (or, for a move, the reverse transfer completed) shows it undone, and rejected makes it undoable again. Undoing it again while it waits is refused with a message saying so.
- **F8 and `CMD:UNDO` undo the newest scan.** They act on the newest scan that changed or recorded something. If that scan cannot be undone (for example, it is itself waiting for approval), the station says why instead of reversing an older scan.
- **Esc never discards a session.** Esc and `CMD:CANCEL` only drop the pending scan. With nothing pending in an open pick, verify or count, they say how to discard the session. Discarding now takes the new Abandon command (`CMD:ABANDON` or the Abandon button) twice in a row; the first says how many scanned units would be lost, and any other scan or key keeps the session.
- **Done in Adjust or Move.** F9 or `CMD:DONE` in Adjust, Move or receiving without a purchase order finishes the session and returns to the workflow menu. The next scan no longer fails with "could not reach Inventoros".
- **Scan station retries.** A resent scan whose first attempt was refused plays the error tone, not the info tone. A resent scan that was applied before its session closed gets its original result instead of "This session is closed".

## [3.1.2] - 2026-12-26

No migrations, no new permissions and no new settings.

### Fixed

- **Scan station verify.**
  - A cancelled or delivered order or shipment, or a shipment of a cancelled order, can no longer be verified. If the document is cancelled or delivered while it is being verified, the result is a mismatch and says why.
  - Batches are compared by quantity, not only by membership: a batch scanned more often than the order (or the station pick behind a shipment) records is reported with the scanned and recorded counts.
  - The result is checked against the order as it is when the session is finished. An edit made during the session is reported, and units scanned for a product still on the order count toward its current line.
  - A verify scan that reaches a session finished in the meantime is refused.
- **Order edits during a pick.** While a scan station pick session is open on an order, editing its lines or deleting it is refused on the web and through the REST API, with a message to finish or cancel the pick first. Header-only edits still go through. A pick whose order lines were replaced anyway gets a plain message instead of one naming internal line ids.
- **Plugin updates on Docker and Coolify.** Updating a plugin from the marketplace no longer fails with "Could not move the installed plugin aside". The update is now staged inside the plugins directory, so it no longer crosses from the storage volume to the plugins volume, and a directory move that still fails falls back to copy and delete. An interrupted update's previous version is kept, with a log warning, until an admin restores or removes it.
- **Plugin changes without a restart.** After a plugin is installed, updated or removed, and after the route cache is rebuilt, the web process clears its opcode cache, so the new code and routes take effect at once on the Docker image (which never rechecks PHP files).

## [3.1.1] - 2026-12-25

No migrations. One new optional setting, `INVENTOROS_UPDATE_FREE_SPACE_FACTOR`. Queued mail and the queue workers now retry failed jobs.

### Security

- The scan station applies warehouse access when receiving a variant without a purchase order, as the adjust workflow and every other surface already did. It also no longer accepts deleted variants.
- Product pages and the GraphQL `Product.suppliers` field no longer send supplier contact details, address, payment terms, notes or rating to users without `view_suppliers`. Supplier name, code, currency and the product's own supplier fields (SKU, cost, lead time, primary) are unchanged. In GraphQL the fields stay in the schema and resolve to `null`.

### Fixed

- **Scan station receiving.** When two people receive the same purchase order line at once, the station now records what was actually booked: the smaller quantity with a note when part of the line had already arrived, or a refusal when nothing was left. The message names the bin the stock went into, and the scan links to its own stock movement.
- **Scan station retries.** A scan keeps the same request id across every retry and resend until the server answers, so a lost response can no longer apply a scan twice. Retries back off, and after a network failure the station reloads its history before sending again.
- **Stock on products sold by variant.** A product with variants keeps its stock on the variants, on every surface:
  - Manual adjustments through REST, MCP and GraphQL must name a variant, as the web form already required. MCP `adjust_stock` and GraphQL `createStockAdjustment` gain an optional variant id. A product flagged as having variants but with none yet is adjusted on its own stock, on the web form too.
  - Turning variants on or off, removing a variant from the product, or deactivating a variant is refused while it would hide stock (on-hand units, bin quantities or active holds). Deleting a variant that holds stock says to move or zero its stock first.
  - A product edit that names a variant without `is_active` keeps the variant's current state instead of reactivating it.
- **Returns.** Shipments that never left the warehouse (pending or label created) no longer count as shipment history, so an order with only such shipments that was then marked shipped can be returned again.
- **In-app updater.**
  - An update or restore keeps running if the browser disconnects.
  - The Updates page shows a maintenance bypass link before the update starts, so the page stays reachable while the site is in maintenance mode.
  - Progress is recorded on disk. If the host kills an update partway, the Updates page offers **Recover**, and `php artisan app:update --recover` does the same from a shell: it puts back the pre-update backup if files had already changed, then brings the site back up. A new update is refused while an interrupted one is still recorded. When the site is already running again (repaired by hand), Recover refuses and the page offers **Discard record** instead (`app:update --discard`; `--recover --force` restores anyway). Restoring a backup from the list also clears the record and brings the site up.
  - Before taking the site offline, the updater checks for free disk space (about 2.5 times what the update needs) and refuses with the amounts if there isn't enough. `INVENTOROS_UPDATE_FREE_SPACE_FACTOR` changes the margin; `0` turns the check off.
  - A restore stages each directory before swapping it in, so a failed copy leaves the original in place.
- **Queued mail.** Mail is tried three times, waiting 1 and then 5 minutes, whatever flags the worker runs with. The scheduler worker, the Docker and Coolify compose files and the systemd unit pass `--tries=3 --backoff=60,300,900`.

### Changed

- PHP and JavaScript dependencies are updated within their allowed ranges (Laravel 13.49, vue-i18n 11.6, Vite 8.4.6). ([#507](https://github.com/Inventoros/Inventoros/pull/507))

## [3.1.0] - 2026-12-21

Four additive migrations create the scan station's tables (`scan_sessions`, `scan_session_lines`, `scans` and `scan_session_units`). There is one new scheduled command and no new permissions or settings.

### Added

- **Scan station.** **Stock > Scan station** (`/scan`) is one screen for a handheld or keyboard-wedge scanner. It receives against a purchase order or without one, identifies products, shows what a location holds, moves, adjusts, picks an order into a new pending shipment, verifies an order or shipment, and counts into a stock audit in progress. Each workflow needs the core permissions that guard the same change on the other screens, and every change goes through the same core service, so approvals, warehouse access and the stock ledger apply as usual. A scan sent twice is applied once. See [docs/features/barcode-scanning.md](docs/features/barcode-scanning.md).
- **Command barcodes.** A printable sheet at `/scan/commands` drives the station by scan: confirm, cancel, undo, done, quantities, adjustment direction and reason, recount and workflow. Enter, Esc, F8 and F9 do the same from the keyboard.
- **Serial and lot capture at pick.** Picking a serial- or batch-tracked line at the station records the scanned serial or batch. When the pick is finished, each unit is checked again and confirmed, or swapped, moved or assigned on the order line. Swapping, moving or assigning needs `edit_products` and warehouse access. Undoing a scan or cancelling the session changes nothing in core, a restocked return does not reopen room on a line, and backordered units never get a serial or lot.
- **Scan history.** `/scan/history` lists the latest 200 scans, everyone's for an admin and their own for other users. `scan:prune-history` runs daily at 04:20 and deletes history older than 180 days (`--days` changes it). Open sessions are always kept.
- **Cancelling abandoned sessions.** History lists the organization's open scan sessions for an admin, who can cancel one that someone left open. An open pick session holds its order's units, so cancelling it lets others pick the order. Cancelling only closes the session.
- **Station lookups follow permissions.** The station matches a purchase order, order, shipment or stock audit number only for a user who may see that kind of document, and skips orders, shipments and audits in warehouses the user cannot access. A location in such a warehouse answers as an unknown code, except as a move destination.
- **`scan_lookup.parse` filter.** A plugin can decode labels such as GS1-128 into a GTIN, lot, serial, expiry and quantity. It runs only for codes nothing else matched. Core does not parse GS1 itself.

### Changed

- `GET /api/v1/barcode/{code}`, the in-app scanner's `GET /barcode/lookup` and the MCP `lookup_barcode` tool also find batch and serial numbers, and return the product with the new `batch` or `serial` field filled in (`null` otherwise). A batch number shared by several products is not matched. Every code that matched before returns the same match.
- PHP and JavaScript dependencies are updated within their allowed ranges, which fixes three `webonyx/graphql-php` advisories.

## [3.0.2] - 2026-12-07

No migrations and no new settings.

### Security

- Reactivating a permission set through the REST API now checks that the caller holds every permission in the set, as editing one already did. Before, a user with `edit_roles` could switch a deactivated set back on and restore its permissions to every role using it. ([#498](https://github.com/Inventoros/Inventoros/pull/498))
- Revoking an invitation now applies the same role check as resending one, so a delegated member manager can no longer revoke an invitation that grants a higher role. ([#498](https://github.com/Inventoros/Inventoros/pull/498))

### Fixed

- An order that claims a reservation now consumes only the holds for products on the order. Holds for other products stay active, and an order that shares no product with the reservation is refused. ([#499](https://github.com/Inventoros/Inventoros/pull/499))
- Order prices, quantities, shipping and tax have upper limits on every surface (web, REST, GraphQL, MCP and import), so an order too large to store gets a validation error instead of a server error. ([#499](https://github.com/Inventoros/Inventoros/pull/499))
- The order import removes the apostrophe the order-lines export adds in front of values starting with `-`, `+`, `=` or `@`, so an exported file imports back unchanged. ([#499](https://github.com/Inventoros/Inventoros/pull/499))
- Reports, receivables aging, exports and date filters count days in the organization's time zone instead of UTC, and orders created through the API without a date are dated with the organization's day. ([#500](https://github.com/Inventoros/Inventoros/pull/500))
- Preorder release dates are compared with the organization's date instead of the server's. ([#500](https://github.com/Inventoros/Inventoros/pull/500))
- A plugin hook that fails with a database error no longer aborts the surrounding order, import or stock audit on PostgreSQL: each hook runs in its own savepoint. ([#500](https://github.com/Inventoros/Inventoros/pull/500))

## [3.0.1] - 2026-12-06

No migrations and no new settings.

### Changed

- Dependencies are updated within their existing version ranges, including Inertia 3.8, the GraphQL server (graphql-php 15.52, graphql-laravel 10.3), Laravel MCP 1.3, the Sentry and AWS SDKs, Vue 3.5.47, vue-i18n 11.4.26, axios 1.22 and Vite 8.4. No dependency has a known security advisory.

## [3.0.0] - 2026-12-05

No migrations and no new settings.

### Security

- Laravel is updated to 13.45 for [GHSA-c25c-x5r7-2v5m](https://github.com/advisories/GHSA-c25c-x5r7-2v5m): numeric validation could be made to exhaust resources with an extreme exponent. Installs now require Laravel 13.44.1 or later.

### Changed

- **The code is organized by domain.** 285 classes moved to `App\Domains\<Domain>`. Every 2.x class name keeps working, in plugins, stored data and queued jobs, with no plan to remove them. Routes, REST, GraphQL, MCP, hooks, the database and `.env` are unchanged. See [docs/architecture/domains.md](docs/architecture/domains.md).
- REST and GraphQL order updates, serial status changes, draft stock audit edits, warehouse creation over REST and warehouse stock levels run one rule in the domain that owns the data.
- A test fails when a domain starts to depend on one it may not.

### Fixed

- A location that a draft or in-progress stock audit counts cannot be deleted. Completing that audit used to fail. New REST error code: `has_open_audits`.
- Two requests making different warehouses the default at the same moment, or creating an organization's first warehouses, can no longer leave two default warehouses.

## [2.9.1] - 2026-12-01

No migrations and no new settings.

### Fixed

Updates and backups:

- **Restoring a backup over a schema that gained tables.** A PostgreSQL restore stopped on "cannot drop constraint", and a MySQL restore left the new tables behind, so the next update failed. Applies to the rollback of a failed update and to **Admin > Updates > Restore**, with backups of any version.
- **Restoring a PostgreSQL backup on a server older than its client tools.** `pg_dump` 17, which the Docker image has, writes a setting PostgreSQL 16 and older refuse, so the restore stopped at the start.
- A restore that cannot write the application files (in Docker, for one) is refused before maintenance mode. It used to leave the site down.

Stock:

- Stock audits and scheduled cycle counts can be created again after the newest draft audit is deleted. A deleted audit's number is not reused.
- A location with pending, prepared or in-transit stock transfers cannot be deleted, and REST refuses one that still holds stock. New REST error codes: `has_stock` and `has_open_transfers`.
- Changing a draft audit's location rebuilds its lines for the new location, so line ids change.
- Completing an audit can no longer take a bin below zero. `stock_moved_since_count` can now fire for a bin.
- Completing part of a work order no longer uses one component too many.
- Work orders no longer use serials or batch units held by a reservation. Choosing a held serial gives `serial_unavailable`. The completion form asks for the same number of units as the server and offers only free ones.
- Automatic reordering and the dashboard suggestions skip inactive products. Automatic reordering also skips inactive organizations.
- Product import recounts and bin reconciliation keep bins in step with the total when units are reserved.
- Product import no longer writes stock onto the parent of a product stocked by variant. It warns and imports the other columns.
- Cycle-count schedules skip products with nothing to count instead of stalling on them.
- Cancelled stock transfers leave the approval queue and can no longer be approved or rejected.

Orders, returns and purchasing:

- Updating an order through REST or GraphQL can no longer undo a cancellation or shipment made at the same moment. A null `status` leaves it unchanged instead of failing.
- A cancelled shipment no longer stops a delivered order from being returned.
- Changing the product on a purchase order line clears the old product's receiving location and replenishment policy.

Reports:

- Profit Margin and ABC Analysis take line discounts and each line's share of the order discount off revenue. Fully discounted products no longer rank in ABC Analysis.
- Profit Margin, ABC Analysis, Sales by Location, Inventory Turnover and Low Stock no longer add amounts in different currencies. Totals are in the organization's currency; `by_currency`, `totals_by_currency` and `reorder_cost_by_currency` list the others, and rows carry `currency`. Exports gain a Currency column at the end. A cost in another currency than the order counts as missing.
- Valuation by Location and Inventory Turnover count products sold by variant.
- Report counts include a currency whose value is zero.
- Report builder: date filters cover the whole day, counts can be filtered and sorted without being selected, yes/no filters accept words, and unfinished or unreadable filter values are ignored instead of failing.
- Exports over 1,000 rows no longer skip or repeat rows created at the same moment.

Webhooks:

- A webhook the receiver accepted is no longer sent again when its reply is not valid UTF-8.

### Documentation

- `SECURITY.md` no longer says Inventoros is not ready for production, and describes how update downloads follow redirects.

## [2.9.0] - 2026-11-30

Two additive migrations support organization administration. One creates `organization_invitations`. The other grants `manage_members` to the system Administrator role.

### Added

- **Organizations overview and creation.** Search the organizations you belong to, see figures allowed by your role in each, and switch directly to its dashboard, Members or Settings. Eligible administrators can create an organization with a currency, time zone and optional first warehouse.
- **Members and invitations.** Staff with the new `manage_members` permission can add colleagues, invite people by email, edit local roles and warehouse assignments, and withdraw added members. People can leave an organization they joined from **Account Settings > Organizations**.
- **Member administration over REST.** The `/api/v1/organization/members` and `/api/v1/organization/invitations` endpoints manage access in the token's organization.
- **Organization hooks for plugins.** Plugins can follow organization creation and status, member role and access changes, and invitation sends, acceptances and revocations. New page slots let plugins add fields and actions. The `organization_overview_metrics` filter and `OrganizationActivitySummary` expose per-organization figures.
- **What holds a kit back.** A kit now names the component that runs out first. The product list shows "Can make 3, limited by Part A" (or "and 2 more" when several components tie). The order product picker shows the same. The kit's components table gains an "Allows kits" column, marks the limiting components, and says how many more units one more kit needs. Free stock is on hand less reservations, as for "Can make".
- **Kit availability over the API and MCP.** `GET /api/v1/products/{product}/components` for a kit adds `meta.kit`: `available`, `problem` (why the kit cannot be sold, or null), and per component `free`, `per_kit`, `allows`, `limiting` and `needed_for_next`. The `get_product` MCP tool returns the same as `kit` (null for other products).
- **Connect an AI assistant.** **Settings > API tokens** gives the MCP server's address and ready-to-paste setup for several clients, with a new token filled in. A read-only preset ticks every permission that only looks, and a token can expire after 30, 90 or 365 days. No expiry stays the default.

### Security

- **Someone limited to some warehouses can no longer change the email or password of a colleague who sees more.** They could have signed in as that colleague. Other changes are unaffected.
- **An invitation ends with the account.** Creating or deleting an account revokes the invitations to its address from the organizations it belongs to. Before, the old link could bring a deleted user back, with the invited role.
- **Only a verified address is told in the app about an invitation to it.** The email is sent as before.

MCP server audit (prompt injection, excessive agency, access control and input handling):

- **The untrusted-data envelope can no longer be closed early.** Text planted in a record could end the `<untrusted-data>` envelope with a nested tag (`</untrusted-<untrusted-data>data>`), fullwidth brackets, an invisible character or an unterminated tag, and continue as apparently trusted output. Stripping now repeats until nothing changes and catches those forms.
- **More people-entered text is labelled.** Customer, product, supplier, contact, category, location and warehouse names, order and PO line names, shipment addresses, the carrier's tracking status text, and approval summaries and notes now come back wrapped, with the notice. Before, an approver's agent read a customer-typed name, unlabelled, next to `decide_approval`.
- **`create_shipment` cannot be used to phish customers.** It emailed the order's customer, with a tracking link the agent chose, even at an address the agent had typed itself. Now the customer is emailed only at an address on file, and `tracking_url` must be an https link on a known carrier's site.
- **`create_order` no longer takes `source`.** An agent could mark an order as an import, which sends staff no new-order alert. MCP orders are always `mcp`. Order discounts are capped as on REST.
- **`lookup_barcode` and the REST barcode lookup respect warehouse restrictions on storage locations,** as the location list already did.
- **`list_warehouses` returns addresses only with `view_warehouses`,** as REST does; `view_products` alone gives the id, name and code to pick by.
- **`list_pending_approvals` returns at most 100 items,** the oldest first, so a large backlog is not loaded and authorized on every call. Only requests the caller may decide count towards the 100, here and in GraphQL.
- Read and search tools accept a labelled name copied from another tool's answer.
- List tools validate their arguments (search text, statuses, dates, flags) before they reach a query, and a refused resource read answers with its reason instead of a logged internal error.
- `email_order_invoice` and `send_purchase_order` tell the agent to confirm the recipients and message with the user first.
- A plugin can no longer silently replace another plugin's MCP tool through an overlapping name prefix; the second registration fails.
- `who_am_i` now lists the permissions the token actually holds, as its description promised.

### Changed

- MCP tools share one base class (`App\Mcp\Tools\McpTool`) for organization-scoped lookups, pagination, list-argument rules and responses, so a new tool gets those rules by default.
- The top-bar switcher links to **All organizations** and **New organization** when available. Users with pending invitations for their verified email can accept or decline them there, including users with a single organization.
- Purchase order receiving now fires `purchase_order_receipt_recorded` once per delivery that books stock, including successive partial deliveries. Each line identifies the quantity, destination location and stock adjustment. The existing `purchase_order_received` hook still follows status changes.
- The read-only MCP tool `who_am_i` now lists the user's active organizations with `id`, `name` and `is_home`. Its top-level `organization_id` identifies the token's organization.

### Fixed

- Administrators who opted in to account activity alerts now get them when someone is added or promoted on Members, or joins through an invitation.
- The Organizations overview counts only the warehouses and receipts the viewer may see.
- The Docker Compose and Coolify templates pass `INVENTOROS_PLUGIN_ADMIN_ORG`, `INVENTOROS_ORGANIZATION_CREATION` and `INVENTOROS_INVITATION_EXPIRES_DAYS` to the containers. Set in `.env`, they had no effect.
- The components table on a kit or assembly's product page showed "Unknown", no SKU and 0 stock for every component. It now shows each component's name, SKU and stock, and editing a component refreshes the kit's figures as well.
- **Changing a user's email address clears its verification.** It did so on the account page but not when an administrator changed it. An address must be verified before an account can accept an invitation without the emailed link.
- **Warehouse access of new members.** A member manager limited to some warehouses must give a new member at least one of them, unless unassigned people see no warehouse. An invitation whose warehouses have all been deleted can no longer be accepted.
- **Old invitations end.** Adding someone directly, or withdrawing them, revokes their pending invitation to that organization.
- **Invitation limits.** Resending an invitation is rate limited, and searching for colleagues no longer uses up the limit on inviting them.
- **New accounts created by someone limited to some warehouses get those warehouses.** An account with no warehouses sees every warehouse, so a user manager limited to some could create or import one that saw them all.
- **A mail failure no longer turns a saved invitation or access change into an error page.** The inviter is told the email was not sent and can resend it.
- **Scan button no longer covers the pagination (#482).** On the Products page, the round barcode button fixed to the bottom corner sat on top of the pagination's Next button. It is now a Scan Barcode button in the page header, next to Add Product. Ctrl+B still opens the scanner.

## [2.8.0] - 2026-11-24

No migrations. See the [2.8.0 release notes](docs/releases/2.8.0.md).

### Changed

- **Two-level sidebar (#479).** The single long menu becomes a navy rail with one icon per section (Workspace, Catalog, Stock, Insights, Plugins; Admin at its foot) and a panel listing only the selected section's pages. The panel follows the current page, and picking a rail icon swaps it without leaving the page. Hovering or focusing an icon shows its name; arrow keys move between icons.
- **Responsive menu.** From 1280px the rail and panel are docked (240px), and the panel can be collapsed to the rail, remembered per browser. From 768 to 1279px only the 56px rail is docked, giving pages 176px more room, and a section opens over the page. Phones get one drawer with both.
- **Account menu.** Your initials at the foot of the rail open your account link and Log Out, which used to sit at the bottom of the sidebar.
- **Approvals dot.** With requests waiting and the Workspace panel closed, the Workspace icon shows a dot and its name says how many are waiting.
- **Stock by warehouse and Receive** switch to their card layout below 64rem of page width (was 52rem), so tablets keep cards with the wider page.

## [2.7.1] - 2026-11-24

A fix release for 2.7.0. No migrations. See the [2.7.1 release notes](docs/releases/2.7.1.md).

### Fixed

- **"/" over dialogs.** Pressing "/" while a dialog is open no longer opens global search behind it (#477).
- **Product photos load once.** Photo URLs carry a version, so browsers now cache each photo privately instead of downloading it on every page (#477).
- **Focus rings in the top bar.** Breadcrumb links no longer have their keyboard focus ring clipped (#477).
- **Table text.** Field errors and notes inside table rows wrap instead of running out of the cell, and product names, stock audit and warehouse descriptions get their width back, truncating with the full text on hover (#477).
- **Breadcrumbs at laptop widths.** Between 1024 and 1279px only the shared "Workspace" crumb is hidden, never a page's own first crumb (#477).
- **Icons.** The last generic icons in empty states (Returns, Work Orders, Users, Roles, Plugins) use the Inventoros set, and an icon with a label is no longer hidden from screen readers (#477).

## [2.7.0] - 2026-11-24

This release adds one migration, which is additive. See the [2.7.0 release notes](docs/releases/2.7.0.md).

### Added

- **Sellable kits (#472).** A kit (a product with a component list) can be sold on an order as one priced line, while stock comes out of its components. What each line took is recorded, so cancelling, rejecting, deleting, editing or returning the order gives back exactly that, even if the kit's components change later. How many kits can be sold is the scarcest component's free stock (on hand less reservations) divided by its quantity per kit, shared with plain lines for the same products on the order. Kits with fractional quantities, variants, or tracked, kit or assembly components are refused with the reason. Pick lists list each kit's contents.
- **Kits on the order form and product pages.** Kits show how many can be made from their components ("Can make N") in the order product picker, the product list and the product page, which also says why a kit cannot be sold. An order's kit line lists the components it took.
- **Dashboard redesign (#471).** A lighter layout with Inventory value as the one highlighted figure. Replenishment sits beside a 30-day stock movement chart (units in and out per day from the stock ledger; location transfers, kit assembly and opening balances are left out), shown to users with `manage_stock`. Each low-stock product shows on hand over minimum above a meter whose hatched part is the shortfall. Revenue this month compares month to date with the same days of last month, and only when last month had sales.
- **Product photos in lists (#471, #473).** The product list, the dashboard's low-stock and recent products show each product's photo, or its initials when it has none.
- **Search in the top bar (#471, #473).** Search moves from the sidebar to the top bar. Cmd/Ctrl+K opens it anywhere and "/" opens it when focus is not in a field.
- **Plugin marketplace installs work out of the box.** Inventoros now trusts inventoros.com's package signing key by default, so signed plugins (starting with the official Shopify plugin) install from **Plugins > Marketplace** without setting `INVENTOROS_MARKETPLACE_PUBLIC_KEY`.
- **Sidebar icons (#475).** A set drawn for Inventoros replaces the generic icons in the sidebar, list headers and empty states; every item has its own.
- **Save and view on the product edit page.** A "Save and view" button saves the product and opens its page, instead of going back to the inventory list (#461).
- **`update_product` MCP tool.** AI agents can now edit an existing product's prices, tax rate, names, reorder levels, barcode, category, location, active flag, backorder setting and release date. Only the fields passed change, which suits bulk price updates one product per call. It needs `edit_products`. Stock stays on `adjust_stock`, and variants, options, images and supplier links stay in the web UI and REST API (#462).

### Changed

- **Sizing at laptop and tablet widths (#476).** Order numbers, SKUs, dates, emails and money no longer wrap or break mid-word in tables; a table that cannot fit scrolls sideways inside its panel instead of crushing its columns, and long emails truncate with the full address on hover. Order line items are laid out by the room they have, so the product name and SKU stay readable at 1280px, and order forms and record pages use one column until 1280px. Icon buttons on phones have 44px tap areas.
- **Colours (#471).** In the light theme, primary actions, links and selection use a deep blue, and every page sits on a soft grey behind white panels. In the dark theme, primary buttons and other filled controls are a solid blue with white text, and the page sits a step below its panels.
- **Plugins:** filled surfaces (primary buttons, checked controls, the active page) now use the `bg-brand-solid`, `hover:bg-brand-solid-hover` and `text-brand-solid-foreground` classes. Plugin UIs that fill with `bg-brand` still work, but should switch to match core in dark mode (#471).
- **Plugins:** the dashboard's `stockMovements` prop now covers 30 days, one entry per day (zero-filled), with `in`, `out` and `total` (net). It used to cover 7 days, only days with movement, and every adjustment type (#471).
- **Reservations:** a kit cannot be reserved; reserve its components instead (#472).

## [2.6.2] - 2026-11-20

This release adds one migration, which is additive. See the [2.6.2 release notes](docs/releases/2.6.2.md).

### Added

- Preorders by release date (#453). Products have an optional release date (`products.release_date`), set on the product form or as `release_date` over the REST API. Until that date the product is a preorder: while the organization's backorder switch is on it can be ordered past stock even without the product's "Allow backorder" toggle, and the shortfall goes on backorder as usual. An order holding a preorder product cannot ship before the latest release date among its lines, even if stock has arrived: creating a shipment and setting the status to shipped or delivered are refused through the web app, REST, GraphQL and MCP, and an order cannot be created as shipped or delivered. The order page shows the date in a banner and on each preorder line, the shipping panel explains the hold, and the edit form disables the shipped and delivered statuses. Products return `release_date` and `is_preorder`; orders and order lines return `preorder_release_date` when their items and products are loaded.

### Changed

- The stock adjustment form uses the searchable product picker (#456, #458), the same one as orders, purchase orders and stock transfers. Products can be found by name, SKU or barcode, including a variant's title, SKU or barcode, and the barcode scan button sits beside it.

### Fixed

Fixes from an audit of 2.6.1 (#457):

- An order created as `cancelled` (web, REST, GraphQL or MCP) no longer takes stock. Cancel and delete skip a cancelled order, so that stock was lost for good.
- Receiving a return restocks a product deleted since the sale, and completing a stock audit no longer fails when a counted product was deleted.
- A product import that leaves a column out keeps that field on existing products instead of blanking it, and a status cell with stray spaces is read correctly.
- A user's permission list includes permissions from a role's permission sets, matching `hasPermission()`. This feeds the navigation, API token abilities and the check that stops someone managing a user who holds more than they do.
- The barcode scan buttons check real permission names, so they show.
- REST and GraphQL order updates are atomic, so a refused cancel no longer leaves a discount or other changes saved. Malformed REST order filters are ignored instead of a 500, and GraphQL returns warehouse-access refusals and missing records as client errors.
- Stock transfer variant ids are checked against the caller's organization.
- MCP product tools, the low-stock resource and product webhooks add `total_stock` for products sold by variant.
- The activity log and webhook delivery prunes delete in batches and never overlap.
- A purchase order total beyond `decimal(12,2)` is a 422 instead of a 500, and a manual exchange rate like `.5` is a validation error instead of a 500.
- The stock adjustment value threshold is compared in the organization's currency; without a rate the adjustment is held.
- Resaving an approved draft purchase order's lines unchanged keeps the approval.

## [2.6.1] - 2026-11-19

This release adds three migrations, all additive, and a scheduled command. See the [2.6.1 release notes](docs/releases/2.6.1.md).

### Added

- Backorders (#453, #454). An organization can accept a sales order past available stock and hold it from shipping until the stock arrives (off by default). A master switch under Settings > Organization > Backorders and a per-product "Allow backorder" toggle gate it: a short line is then split into fulfilled and backordered units, the order is held from shipping, and it reconciles oldest order first when stock comes back (purchase-order receiving, stock adjustments, a per-order "Fulfil backorder" action, or the scheduled `inventory:reconcile-backorders` sweep). Cancelling, rejecting or deleting a backordered order restocks only the units that left; editing recomputes the split. The web app, REST, GraphQL and MCP all follow the same rule through the shared order service, and an order on backorder cannot be set to shipped or delivered by any of them. The REST product endpoints accept and return `allow_backorder`, order webhooks include `backordered_at` and each line's `quantity_fulfilled` and `quantity_backordered`, and pick lists show only the units in stock.

## [2.6.0] - 2026-11-18

Before upgrading, read the Upgrade section of the [2.6.0 release notes](docs/releases/2.6.0.md) and [UPGRADE.md](UPGRADE.md#upgrading-from-v250-to-v260). This release adds migrations, and several security fixes change behaviour: two-factor codes work only once, some account changes ask for the current password, order statuses only move forward, password resets revoke API tokens and `GET /api/v1/reports` is paginated.

### Added

- Exchange rates for purchase orders in a supplier's currency (#420, #424). A purchase order in another currency stores the rate for its order date (rate, currencies, provider, effective date, retrieval time, whether it was entered or confirmed by hand and by whom) and its totals in the organization's currency. The rate can change while the order is a draft and locks when it is sent; later rate updates never change it. Receiving books costs in the organization's currency at the locked rate, the approval threshold is compared in the organization's currency, and the PDF, REST, GraphQL, MCP and the report builder show both currencies.
- Settings > Exchange rates: choose the provider (Frankfurter, the ECB reference rates, by default; or manual rates), an optional fallback provider, the stale limit, the currencies to keep, automatic synchronization and its frequency, refresh now, sync status and errors, and manual rates. New permissions `manage_exchange_rates` and `override_purchase_order_exchange_rate`; a migration grants both to the system Administrator role and `override_purchase_order_exchange_rate` to the Purchasing Agent permission set. Custom roles and sets are left to their owners.
- `exchange-rates:sync`, scheduled hourly: one request per provider and foreign currency for every organization that is due, with back-off on rate limits and outages.
- Plugins can add exchange rate providers with `register_exchange_rate_provider()`.
- Product tax rates and per-line tax on sales orders (#416, #425). Products have a tax rate (`products.tax_rate`) and the product form a "Selling price incl. tax" field; the selling price stays net. The order create and edit forms have a tax rate per line (`order_items.tax_rate`), pre-filled from the product, and show each line's net, tax and gross. The server computes the line taxes: an order discount is shared across the lines before tax, tax is rounded once per rate, and the order tax is the sum of the line taxes. A non-zero order-level tax is refused once any line has a rate. The order page and invoice PDF show net, tax and gross per line and the tax per rate. REST, GraphQL and MCP accept `tax_rate` per line and return `tax_rate`, `net_amount` and `tax_breakdown`; the product export adds `Tax Rate` and `Price Incl. Tax` columns and the import reads `tax_rate`. Orders without line rates, and API clients that send only tax amounts, get the same totals as before.
- Per-line tax on purchase orders (#416, #426). The purchase order form has a tax rate per line, pre-filled from the product's tax rate, and shows each line's net, tax and gross, the tax per rate and the totals in the organization's currency. The server computes the line taxes with the same rules as sales orders; the PO-level tax amount stays for purchase orders without line rates. The purchase order page, PDF and supplier email show the tax per rate; REST, GraphQL and MCP accept and return `tax_rate` per line and `tax_breakdown` per order. Unit costs stay net, so receiving records net costs.
- Mark as Sent for draft purchase orders (#417, #423): moves the order to sent so it can be received, without emailing anyone, for orders placed by phone or on the supplier's website. The same checks as Send to Supplier apply (at least one line, approval when the organization's rules require it). Available on the purchase order page, as `POST /api/v1/purchase-orders/{id}/mark-sent` and as the MCP tool `mark_purchase_order_sent`, with the `edit_purchase_orders` permission.
- Supplier costs keep their own currency (#429, #438). The new `product_supplier.cost_currency` column records the currency of each supplier cost, and the product form has a currency selector next to each cost, defaulting to the supplier's currency. Changing a supplier's currency no longer re-denominates costs already entered for it. The product page shows supplier costs and price history in their own currency, with the amount in the organization's currency underneath at a stored rate and its date; viewing a product never calls the rate provider. REST, GraphQL and MCP return `cost_currency`; the product export adds a `Supplier Cost Currency` column and the import reads `supplier_cost_currency`.
- Install with Composer: `composer create-project inventoros/inventoros` (#427). The package is renamed from `laravel/laravel` to `inventoros/inventoros`, and after the download Composer copies `.env`, generates `APP_KEY` and prints the remaining steps (build the frontend, then finish in the web installer) instead of creating and migrating a SQLite database. Release source archives no longer include the test suites, browser test fixtures or screenshot tooling.
- `php artisan update:clean-temp` removes the updater's temporary files from `storage/app/temp` (`--dry-run` lists them, `--older-than=HOURS` keeps newer ones). It refuses to run during an update (#419, #422).
- `php artisan inventoros:2fa-unlock {email}` clears a user's two-factor lockout (#371).
- `php artisan inventoros:check-smtp-hosts` lists organizations whose saved SMTP host is no longer allowed (#369).
- `POST /api/v1/orders/{order}/revert-shipment` lets an administrator move an order marked shipped by mistake back to processing, as long as no shipment has left the warehouse and the order has no returns (#353).

### Changed

- With purchase order approvals on and a threshold set, a purchase order in another currency needs approval when it has no exchange rate recorded, since its total cannot be compared with the threshold, or when its rate was entered by hand (#424, #447).
- Supplier price history entries from received purchase orders record the currency of the cost (and, for converted costs, the supplier's price and the rate). Entries for foreign-currency orders without a recorded rate are labelled with the order's currency instead of being shown as the product's currency.
- A new purchase order line, and a quick reorder draft, only takes the supplier cost or the product's price when it is in the purchase order's currency; otherwise the line starts at 0 instead of a figure in the wrong currency (#438).
- A supplier without a currency always bills in its organization's currency (#441): clearing a supplier's currency on edit now falls back to it too, and the `suppliers.currency` column no longer defaults to USD (a write that bypasses the app now fails instead of storing dollars). Suppliers with a blank currency are set to their organization's currency. Suppliers already stored as USD are not changed, since an explicit USD cannot be told apart from the old default.
- The New Product form starts on the organization's currency instead of the install default (#418, #421).
- Search ignores apostrophes and quotes, straight or curly, in both the search and the stored text (#430, #435, #440): "Players Handbook", "Player's Handbook" and "Player’s Handbook" all find each other, and "its" finds "it's". Every other character, including `%`, `_`, `\`, hyphens, slashes and dots, is matched literally. On PostgreSQL a migration adds trigram indexes on the quote-free form of the searched product, order, customer, supplier and purchase order columns, so searches stay index-backed.
- Sales orders, purchase orders and stock transfers pick products with one searchable picker, on the create and the edit pages (#413, #443, #444). It searches product and variant names, SKUs and barcodes and works with the keyboard. Stock transfers show the stock available at the chosen source location instead of the organization-wide total.
- Interface: product forms group related fields and keep Save reachable while scrolling (#398); long order, purchase order, transfer and audit forms do the same and link a validation summary to the fields (#414); the dashboard replenishment panel shows minimum-stock rulers and Review stock is a clearer decision sheet (#401, #402); report cards have their own pictograms (#403); empty lists tell "nothing yet" from "no matches" and offer Clear filters (#404); settings, import/export, approvals and plugin pages use accessible section tabs (#405); receiving and warehouse stock are usable on phones (#406, #410); work order creation explains how to set up an assembly (#411); translated labels damaged by an encoding step are restored (#415).
- The MCP server runs on `laravel/mcp` 1.2 and speaks MCP protocol revision 2026-07-28 (`server/discover`, protocol metadata and `Mcp-Method`/`Mcp-Name` headers on every request, no sessions) (#436). Clients that open with `initialize` on 2025-11-25, 2025-06-18 or 2025-03-26 keep working. Requests with a browser `Origin` other than `APP_URL` or localhost are refused, and malformed requests get JSON-RPC errors instead of HTTP 500.
- GraphQL runs on `rebing/graphql-laravel` 10.2; the schema is unchanged (#437).
- The frontend is built with Vite 8 and `laravel-vite-plugin` 3 (#434). The default browser targets rise to Chrome and Edge 111, Firefox 114 and Safari 16.4. Building from source still needs Node.js 20.19+ or 22.12+.
- Dependency refresh within the existing constraints, including Laravel 13.43, Sanctum 4.5 and Inertia 3.7 (#432). Development only: PHPUnit 13 (#439) and concurrently 10 (#433).

### Security

- Two-factor sessions are bound to the user who passed the challenge, and every staff sign-in clears the marker, so a session that passed two-factor for one account no longer lets another account skip it (#354). The session id is renewed after the challenge, a recovery code, and enabling two-factor (#412). Sessions verified before the upgrade are asked for a code once more.
- Two-factor codes can be used only once: a second sign-in with the same code is refused with "This code was already used; wait for the next one." (#371). After 5 wrong codes in 15 minutes an account's authenticator codes are locked for the rest of that window (the API answers 429); a valid recovery code still works and lifts the lock. The new `users.two_factor_last_used_timestep` column stores the last accepted code's timestep. The lockout uses the default cache store, so several app servers need a shared cache.
- Changing your email, enabling two-factor and creating an API token in Settings ask for your current password (disabling two-factor already did) (#391). A changed email is stored lowercase and marked unverified.
- An emailed password reset, or an administrator setting another user's password, revokes that user's API tokens. Changing your own password while signed in does not (#387).
- The forgot-password page gives the same answer for every email, and the API login takes the same time for unknown emails, so neither reveals whether a staff account exists (#386).
- A sole administrator can no longer delete their own account from the profile page (#412).
- The web installer asks for a one-time setup token before any step after the welcome page (#385): `INVENTOROS_SETUP_TOKEN` in `.env` (generated by the Linux installer and the Coolify template), or a random token written to `storage/app/private/setup-token` on the first visit and deleted when setup completes. Installer requests are rate limited, the connection test no longer returns the database driver's error, and database hosts and names containing DSN separators are rejected. Installed instances are unaffected.
- Seeders that create accounts with published passwords (E2E, screenshot and demo data) refuse any environment other than `local` and `testing` (#357).
- A personal access token's abilities also limit role assignment, user management, permission sets and report data sources, not only the route it calls (#360). Managing administrators or managers needs a full-access token; see UPGRADE.md.
- Delegated role managers cannot delete a role that grants permissions they do not hold (#389). Built-in roles are recognised only as system roles, never by an organization role that happens to share the slug, and new role slugs are unique across organizations instead of failing with a server error (#392).
- Global search returns only the groups (products, orders, customers, suppliers, purchase orders) the user may view (#352). The settings page and role list no longer send the organization's member list; the role list now shows the correct member counts (#358).
- Payment fields are left out of pages for users without `view_payments`, and their invoice download leaves out the payment section (#373). The order form's customer lookup needs `create_orders`, `edit_orders` or `view_customers`, and the product and order exports also need `view_products` and `view_orders` (#377).
- The product import needs `create_products` or `edit_products` as well as `import_data`, checks them per row, and applies `manage_stock`, stock adjustment approvals and warehouse assignments to stock changes; a refused stock change is skipped with a row warning and the rest of the row is imported (#383, #397). XLSX uploads are refused when they would inflate beyond 1000 entries, 256 MiB or a 100:1 ratio (`IMPORT_XLSX_*`) (#376).
- SKU generation and GraphQL id validation only see the caller's organization (#378, #390). GraphQL list sorting is limited to the same columns as REST, REST accepts `sort_dir` in any case, and `id` is sortable on both (#364).
- GraphQL mutations sent with `GET` are refused (`GET supports only query operation`) instead of running, so their arguments no longer end up in URLs, server logs or caches. Queries over `GET` and everything over `POST` work as before. A mutation request may hold at most 10 root fields (`GRAPHQL_MUTATION_MAX_ROOT_FIELDS`), and orders at most 500 lines on REST and GraphQL (#374).
- A zero, negative or non-numeric page size on REST lists and MCP list tools gives the default page instead of an unbounded list (#356). Purchase order lines are capped at 500 on REST and the MCP `receive_purchase_order` tool, and `GET /api/v1/reports` is paginated (#393).
- Warehouse assignments now apply to work orders (#359), completing an undispatched transfer (needs source access) (#361), stock reservations (#363), cycle count schedules (#367), approving or rejecting an order from the order page or REST (#368), and product opening stock and location moves (#370). A restricted user can no longer remove their own last warehouse assignment, or a colleague's, by editing assignments or deleting the warehouse, while unassigned users see every warehouse (#366, #395).
- Order statuses only move forward on every surface (#353): a cancelled or delivered order cannot change status, and a shipped order can only become delivered. Goods that come back go through a return. A shipped or delivered order can no longer be cancelled or have its lines changed.
- With order approval on, editing the terms of an approved order with no shipment yet sends it back for approval (#355), and the user who made the change cannot decide it (`orders.approval_requested_by`) unless administrators may self-approve (#388). With stock adjustment approvals on, every stock audit requires variance review (#351), and a new variant's opening stock needs `manage_stock` and follows the approval rules (#375).
- Voiding a refund that would leave an order paid more than its total needs Allow overpayment (#372). Cancelling, editing and sending a purchase order re-check its state under a row lock, so overlapping requests cannot cancel a received order or send one that needs approval (#362, #365).
- Organizations other than the administrator organization can only use SMTP hosts with public addresses, or hosts listed in `INVENTOROS_SMTP_ALLOWED_HOSTS` (#369). The test email shows transport errors to the administrator organization only, and is limited to 6 a minute.
- Webhook deliveries also carry `X-Webhook-Timestamp` and `X-Webhook-Signature-V2`, an HMAC-SHA256 of `{timestamp}.{body}`, so receivers can refuse replays; `X-Webhook-Signature` is unchanged (#412). Send test delivers only to the webhook being tested (#380). Webhook URLs with a trailing-dot hostname or a NAT64 address embedding a private IPv4 address are refused (#382). Carrier label downloads are limited to public hosts, no redirects and 10 MiB, and carrier label and tracking URLs must be http(s) (#381). Supplier websites must be http(s) links (#412).
- MCP tools email invoices only to the order's customer, its contacts or users of the organization, and purchase orders only to the supplier; a customer email typed into an order created through MCP does not count (#384, #449). Free text that other people can edit is returned to MCP clients inside `<untrusted-data>` tags.
- The in-app updater refuses a release that is not newer than the installed version (#379), checks download URLs after parsing them (#412), and writes backups and database dumps readable by their owner only (#412).
- The production Docker image keeps application code owned by root, so the web process cannot change it; the development Compose stack publishes Mailpit, PostgreSQL and Redis on 127.0.0.1 only (`DEV_SERVICES_BIND`) (#409).
- Exchange rate lookups for the purchase order form are limited to supported currencies and to dates from 1999-01-04 (`EXCHANGE_RATES_EARLIEST_DATE`) up to today, and throttled to 60 a minute per user. On every surface (form, REST, GraphQL, MCP, sync) an unsupported code, a code the provider does not list, or a date before the floor is never sent to the provider, and a request the provider has refused is not repeated for a day.
- The purchase order form no longer receives the provider's error message, only a generic one. Provider error messages are redacted (URL user info, query strings, and values that look like keys or tokens) before they are logged, stored as the last sync error or shown on Settings > Exchange rates.
- A plugin exchange rate provider that declares itself shareable but has settings (such as a base URL or an API key) is treated as not shareable: its rates are stored per organization, so one organization's settings can no longer supply rates to the others.

### Fixed

- Stock audits measure each line against the stock on hand when it is counted, not when the audit started, so stock that moved during a long count is no longer booked twice (#408). Completion is refused with `stock_moved_since_count` instead of taking stock below zero; recounting the line clears it.
- The updater removes its download and extracted files on every exit, including failed and rolled-back updates, and leftovers older than a day are swept when an update or backup starts and nightly (#419, #422). Backups leave out `storage/app/temp` and the framework cache, session and compiled view folders, so they no longer grow with every failed update.
- Restoring a backup takes the update lock, so `php artisan update:clean-temp`, an update or another restore cannot run during it. The temp sweep also keeps any restore folder started in the last six hours, even after an update lock has expired under a long restore.
- An exchange rate provider that throws anything other than `ExchangeRateException` (plugins can supply providers) no longer stops the sync for every organization or returns an error page on the purchase order form. The failure is logged and recorded for that provider and organization like an outage, retried with back-off, and the form shows no rate; drafts still save without one.
- A numeric search term sent as a JSON number to the REST API or an MCP list tool no longer fails with a server error (#448).
- The order edit form no longer counts imported line taxes twice when the order is saved (#425).
- Saved report exports no longer fail when the report name contains a slash (#394).
- The in-app updater checks that it can write the application files and the web root before it enables maintenance mode, and stops with a message when it cannot. Inside the Docker image, where the code is owned by root, an update used to fail halfway, fail to roll back for the same reason and leave the site in maintenance mode (#451).

## [2.5.0] - 2026-11-13

### Added

- Printable order pick lists and price-free packing slips per shipment, including manual and partial shipments, available in the free core.
- Optional receiving-bin selection for each purchase-order receipt line across the web form, REST, GraphQL and MCP. Partial receipts retain their planned destinations and enforce active-bin and warehouse access checks.

### Fixed

- Purchase-order receiving rejects unavailable products or variants and rolls back the delivery instead of reporting skipped lines as successfully received.
- The Linux installer runs on Bash 3.2 and later instead of requiring Bash 4, so macOS users reach its Docker Desktop guidance, and no longer stops on systems whose `hostname` lacks `-I`.
- The interface font loads in every region: Figtree is bundled with the app instead of fetched from Bunny Fonts, whose stylesheet now points some regions at a CDN the Content Security Policy blocks.

### Security

- Existing shipment rate requests, label purchases, dispatch, cancellations and web label downloads enforce ship-from warehouse assignments before carrier calls or changes.
- Pages make no third-party font or stylesheet requests; the Content Security Policy allows fonts and styles only from the application's own origin.

### Changed

- The README is rebuilt around screenshots, a feature grid and the one-command install, with long-form content moved to `docs/`. Release screenshots are captured with a demo company instead of the E2E fixtures.

## [2.4.0] - 2026-11-08

### Added

- A one-command Linux installer that provisions the Docker stack, generates secrets, supports HTTPS and upgrades, and waits for a healthy application. The installer is attached to each release.
- Coolify and cloud-init deployment templates, with Linux and cloud installation documentation.

### Security

- Production Docker and cPanel packages exclude development demo seeders. Both demo entry points refuse production execution, including forced seeding, before changing installation state or creating accounts.
- Installation checks fail closed during database outages. Completed new installations retain an environment marker that keeps setup closed when the database is unavailable.
- Password-reset and invitation emails use the configured `APP_URL`, including signed customer portal links and subdirectory installations.
- Sales creation, edits and restocking enforce warehouse assignments across browser, REST, GraphQL and MCP requests. Ambiguous tracked stock movements and reversals require unrestricted staff.
- Shared system roles are read-only. Delegated role managers cannot grant permissions beyond their own; permission-set assignments and role member lists are scoped to the active organization.
- GraphQL prevents negative limits from removing query caps, disables operation batching, bounds object collections to 100 records and enforces a separate 50,000-node response budget.
- Webhook delivery stops responses exceeding 1 MiB of decoded data and retains at most 5,000 bytes of diagnostic body text.
- Reconciled all 58 stale GitHub dependency alerts against the committed lockfile: patched or removed dependencies account for every alert, and both all-dependency audits are clean. GitHub dependency graph scanning must be enabled to refresh its inventory.

### Changed

- `LICENSE` contains the unmodified AGPL-3.0 text for automatic license detection; attribution and additional notices are retained in `NOTICE`.
- Corrected the web installer's PHP requirement and license copy in all supported languages.

## [2.3.0] - 2026-11-05

### Added

- Hungarian Forint (HUF) and Russian Ruble (RUB) currencies.

### Fixed

- Generated product and variant SKUs retain non-ASCII prefixes consistently.
- A minimum stock of zero no longer produces low-stock warnings at zero stock.

### Security

- Updated Symfony dependencies for published advisories. Full changes since 2.1.0 are recorded in the [2.3.0 release notes](docs/releases/2.3.0.md).

## [2.1.0] - 2026-11-03

### Added

- Optional supervisor review of stock-audit variances, revision-bound approvals, recount requests and immutable review evidence. A new count invalidates the previous decision; completing an audit checks all outstanding reviews.
- Paginated large-audit counting with whole-audit barcode lookup, progress totals and off-page offline draft synchronization. Completion streams lines in bounded batches while retaining the transaction, review gates and stock ledger.
- Explicit variant replenishment targets per warehouse, with supplier-currency costs, minimum quantities and pack multiples. Manual or opt-in daily planning creates draft POs, counts existing inbound stock and retains the selected receiving destination.
- Immutable accepted-count and recount history, including original quantities, notes, actors and count sequences; mobile history shows count quantities and variances directly.
- An administrator stock-reset preview with password, reason and typed confirmation, a dedicated durable queue and result page. The worker rechecks authorization and the approved stock snapshot before an atomic, audited write-off; catalog and transaction history are retained.
- Configurable country tax billing profiles and retained invoice PDFs, including an India domestic GST profile and variant size-matrix grouping. Tax configuration and invoice issuing have separate organization permissions.

- External file storage for uploads, including S3-compatible services, with configuration examples and an installation-admin connection check that verifies writing, reading and deleting a temporary private object. Existing files retain their original storage disks.

- Stock by warehouse screen with sortable product/variant SKU and location balances, reserved and available quantities, incoming transfers, search, warehouse filters and CSV export. The same warehouse-scoped query backs REST stock-balances and MCP list_stock_balances.
- Prepared warehouse transfers reserve source-bin stock, shipping removes it from on-hand, and receiving credits the destination. Transfer lines can name variants. Web, REST, GraphQL and MCP transitions share the same checks; existing in-transit transfers retain their original completion behavior.
- Stock audits count individual variant SKUs. Select a whole warehouse to count each location separately, including variants held away from their parent product's primary location; discrepancies adjust only the counted bins. Scheduled warehouse cycle counts use the same scope.
- Variant stock per location and warehouse: opening balances, adjustments, sales, receipts, returns and production keep variant bins in step with variant totals. Product pages show variant location balances; warehouse thresholds use active variant balances.
- Stock reservations (available to promise). Plugins and core can hold on-hand stock against a product total, a location bin, a variant, a serial or part of a batch (`StockReservationService`), and every path that takes stock out (orders on every surface, order edits, adjustments, bin moves, transfers, serial and batch allocation, work orders, approvals, inter-company transfers) now checks against on hand less active holds. Recounts and damage or loss write-offs are never refused; when one leaves fewer units than are held, `reservation_shortfall` fires. Products show on hand, reserved and available, the REST, GraphQL and MCP product payloads carry `reserved_stock` and `available_stock`, and a Reservations page lists holds and lets a stock manager release one. Expired holds are released every five minutes, and a plugin's holds are released when it is uninstalled. With no holds nothing changes.
- Organization settings support a company logo in the desktop and mobile workspace header. Inventoros branding remains in the footer. PNG, JPEG and WebP uploads are limited to 2 MB and 2048 × 2048 pixels.
- User details show searchable effective permission grants from the user's base and custom roles, including plugin permissions.
- `TRUSTED_PROXIES` names the reverse proxies (nginx, Traefik, Caddy, a load balancer) whose `X-Forwarded-*` headers are believed, so the app builds https URLs and Secure cookies behind a TLS-terminating proxy. No proxy is trusted unless configured; the Docker image and compose files default to `private_ranges`.
- Order and purchase order forms have an optional tax rate (%) beside the tax amount, which fills the amount in from the subtotal after discounts. Only the amount is saved, as before.
- Queued exports now expire after `EXPORT_RETENTION_DAYS` (default 7): the download link says the export has expired, and a nightly `exports:prune` deletes the file and its record.
- Inter-company transfers move serial- and batch-tracked stock and kits. Serial lines name the serials: the source keeps them with the new status `transferred` and the destination gets the same serial numbers (a clash fails the whole transfer). Batch lines name the source batches and quantities: the destination gets the same lot number and dates. A kit moves as its components, matched to the destination kit's by SKU. Each moved serial and batch is linked to its transfer line.
- Plugins: `ActiveOrganization::membersIn($organizationId, $permissions)` returns an organization's members (home users and members added from other organizations), each loaded into it and holding the given permissions there. `User::query()->memberOf($organizationId)` is the same set as a query, and the `App\Rules\OrganizationMember` rule validates a picked user id.
- Work orders handle variants, serial and batch tracking and virtual kits, which 2.0.0 refused. A work order names the variant it produces and the variant of each component stocked by variant; completing consumes the serials or batch quantities you pick (or the oldest serials and earliest-expiring batches), marks consumed serials `consumed`, and books a serial-tracked output as new serials or a batch-tracked output into a named batch. A kit in the bill of materials is exploded into its components when the work order is created; a kit can never be produced. The new `work_order_allocations` and `work_order_outputs` tables record which serials, batches and variants each work order consumed and produced. REST: `product_variant_id` and `component_variants` on create, `allocations` and `output` on complete, `items.*.allocations` and `outputs` on show. See the new Work Orders docs section.

### Changed

- Operational tables fill the available workspace, with fixed controls and pagination while only table content scrolls. A shared full-table view works across all application tables; legal links sit on one line beneath the table controls.
- Refined dashboard hierarchy, navigation, typography, spacing and light/dark surfaces, preserving the Inventoros identity. Dialog focus, keyboard navigation, responsive forms, permission recovery and error feedback are consistent across the application.
- All 14 supported UI languages cover core and bundled plugin interfaces, with reactive language switching, Arabic direction, regional date/number formatting and translated tax validation. Other languages load on demand instead of being downloaded at startup, reducing compressed initial application JavaScript by about 73%.
- Measured list-query index improvements and redundant-index cleanup support both MySQL and PostgreSQL. Tenant, warehouse, relationship and ordering access paths are covered by query-plan and database regression checks.
- Creating and starting a stock audit takes a fixed number of queries however many products it covers. The lines are seeded with one `INSERT ... SELECT` and re-snapshotted on start with one `UPDATE`, instead of a save per product; a 20,000-product count went from about 20,000 queries and 7 to 10 seconds per step to under 10 queries and well under a second (SQLite benchmark). Snapshot values and the start lock are unchanged. Scheduled cycle counts use the same path. Benchmark: `php artisan test --group=performance`.
- Members added from other organizations now receive the organization's notifications (low and out of stock, variant and per-warehouse stock alerts, new orders, portal return requests, approval requests, account activity alerts), can be scheduled report recipients, and appear in the cycle count assignee, warehouse assignment, stock adjustment and activity log user pickers. A withdrawn member stops receiving them and leaves the pickers. Permissions are those held in the organization concerned (stock and new order alerts still need a role assigned there that grants `manage_stock` or `view_orders`; the base role alone does not count), and the Users screens still list home users only.
- Creating, starting, completing and cancelling a work order run through one service for the web, REST API and MCP `start_work_order`, which until now checked stock on its own without locking the work order.
- A serial consumed by a work order cannot have its status changed from the serial list or `PUT /products/{id}/serials/{serial}` (409 `consumed`).
- The GraphQL `createStockAdjustment` mutation refuses to take stock below zero, like the web, REST and MCP adjustments.

### Fixed

- Notification dropdowns read the actual Inertia response, retain usable content after failures and offer retry feedback. Marking messages read and following their links no longer starts competing navigation requests.
- Rejected delete and approval actions keep their dialog open, announce the reason and preserve review notes. Permission-sensitive actions and self-deletion affordances match existing server restrictions.
- Release packages exclude all QA seeders and Playwright configurations, including the application-wide audit harness, while retaining production seeders.
- Update follow-redirects to 1.16.2 to address [GHSA-mrwp-f3q8-3g9p](https://github.com/advisories/GHSA-mrwp-f3q8-3g9p) in sensitive-header handling across redirects.
- Update Symfony Mime to 8.1.10 to address [CVE-2026-45070](https://symfony.com/cve-2026-45070), which affects MIME header parameter-name validation.
- Restored the Log Out button in the authenticated sidebar, including the mobile navigation drawer and accounts with restricted permissions.
- Customer, supplier and purchase order forms default to the saved organization currency. Currency selectors also include all supported currencies and preserve existing record currencies; customer and supplier creation through the API and imports use the organization default when no currency is supplied.
- The work order page showed no components, number or creator, and the create form never showed the component preview or warehouse picker.
- Docker: behind a reverse proxy the page loaded its scripts over http and the browser blocked them, leaving a blank page (#261).
- Docker: the development stack's worker and scheduler were always reported unhealthy, and the production image's health check failed whenever `SERVER_NAME` was changed (#261).
- Docker: the production compose file forced Secure session cookies, so every form answered 419 when the app was opened over plain http. The cookie now follows the request scheme (#261).
- Docker: `APP_URL` defaults to the published `APP_PORT`.

## [2.0.0] - 2026-10-06

Upgrading from 1.0.x: read [UPGRADE.md](UPGRADE.md) first. Every 1.0.x install must be upgraded by hand once: the in-app updater in 1.0.8 and earlier refuses the redirect GitHub uses for release downloads, so it cannot install any release. From 2.0.0 on, the updater works.

Before upgrading: take a database backup you have checked, run `php artisan optimize:clear` before migrating (stale 1.0.x caches fail with `Auth guard [customer] is not defined`), and on MySQL or PostgreSQL preview with `php artisan migrate --pretend --force` (without `--force` it waits at a production confirmation prompt). The 1.0.x backup silently leaves the database out when `mysqldump` or `pg_dump` is missing, so take your own dump.

### Breaking

- Work orders now refuse serial/batch-tracked products, variants and virtual kits, including existing work orders, because their individual stock records are not yet supported by production allocation. Installation-wide updates and backups require an administrator of the installation owner organization (`INVENTOROS_PLUGIN_ADMIN_ORG`, or the first organization).

- MCP tools are named in snake_case (`list_orders`) instead of the kebab-case class names (`list-orders-tool`). Client configurations and allow-lists that name tools must be updated.
- Published plugin UI assets moved from `public/plugins/{slug}` to `public/plugin-assets/{slug}`. cPanel installs must replace `public_html/index.php`.
- The API reference at `/docs/api` requires a signed-in user outside the `local` environment. Set `API_DOCS_PUBLIC=true` to make it public.
- `/api/v1` accepts bearer tokens only; browser sessions are no longer accepted there.
- Inventoros is licensed under AGPL-3.0-only. Releases up to and including 1.0.8 remain MIT.
- PHP 8.4.1 or newer is required (8.4 and 8.5 are supported). The 1.0.8 package already needed 8.4.1, so most hosts are unaffected. Building assets needs Node.js 20.19+ or 22.12+.
- The `schedule:run` cron entry is required. It also processes the database queue every minute, so shared hosting needs no separate worker; VPS and Docker installs should run one.
- Users with warehouse assignments on Member or custom roles are limited to those warehouses for locations, stock adjustments, audits, transfers, returns, purchase order receiving, shipments and the matching approvals and per-location reports, unless the role has the new `access_all_warehouses` permission. The order list, customers, purchase orders and other reports are not filtered by warehouse.
- Orders created before 2.0.0 show the payment status "Not tracked" and are left out of receivables, the portal balance and the invoice balance line; users with `record_payments` can mark them paid in bulk (Orders > Mark older orders paid).
- Purchase order, invoice and shipment emails show "Queued" until they are delivered. `sent_at`, `invoice_sent_at` and `customer_notified_at` are set on delivery, not when queued; the new `*_queued_at` columns record the queueing.

### Added

- Plugins: `product_updated`, `product_deleted` and the new `variant_created`, `variant_updated`, `variant_deleted`, `order_deleted`, `purchase_order_updated`, `purchase_order_deleted` and `stock_changed` actions fire from every surface (web, bulk actions, REST, GraphQL, MCP, imports and commands), once per record per transaction and only after it commits.
- Plugins: `plugin_licence($slug)` reports a paid plugin's runtime licence (`valid`, `expired`, `missing` or `unknown`) from entitlements the marketplace signs for each organization, refreshed daily in the background (`marketplace:refresh-entitlements`), verified with the marketplace public key, and honoured for 14 days past expiry while offline (`INVENTOROS_MARKETPLACE_ENTITLEMENT_GRACE_DAYS`).
- Plugins: `register_mcp_tool()` adds tools to the MCP server, named after the plugin slug and listed and callable only for users and tokens that hold the tool's permission.
- Plugins: page slots on customers, warehouses, stock audits, cycle counts, stock transfers, returns and work orders (`header`, `footer`, and `actions` on detail pages), an `actions` slot on the product, order and purchase order pages, and `header`, `sections` and `footer` on the settings hub. All are permission-gated on the server.
- Plugins: `register_webhook_event()` adds `{slug}.{event}` events to the webhook event picker, and `dispatch_webhook_event()` sends them after commit through the signed, retried webhook delivery.
- Plugins: new `category_created/_updated/_deleted`, `location_created/_updated/_deleted` and `warehouse_created/_updated/_deleted` actions, fired from every surface after commit.
- Plugins: a `stock_audit_completing` filter can refuse (or hold) the completion of a stock audit with a reason; the audit page shows it and the API answers 422 `completion_vetoed`.
- Plugins: menu items, submenu items and dashboard widgets take a `label_key` / `title_key` under `plugins.{slug}.`, shown in the user's language from the plugin's own messages, with the plain label as the fallback.
- Plugins: activation refuses a plugin whose pages or routes collide with an application route (same name, same method and URI, or inside a URI prefix the application uses) and says which route; plugin routes are namespaced `plg.{slug}.*` under `/p/{slug}/`.
- `OrderService::cancel()`, `restockForDeletion()` and `replaceItems()` take an optional `$actor` for the restock ledger rows, so queued jobs, commands and plugin syncs can cancel or edit orders without a signed-in user.
- `ReturnOrderService::receive()` takes an optional `$actor`: a queued job, command or plugin sync can receive a return without a signed-in user, and the restock ledger rows record that actor (else the signed-in user, else whoever approved the return).
- Plugins: a documented core PHP API ("Core PHP API" in the plugin guide): the `StockAdjustment`, order, return, shipment, stock audit, location stock, tracked stock, scan lookup and reorder methods plugins may call are tagged `@api` and guarded by a contract test, so they only gain trailing optional parameters between releases.
- Plugins: new `shipment_shipped` action, fired once after commit when a shipment first leaves the warehouse (marked shipped on any surface, or a carrier tracking update), and `shipment_cancelled`, fired after commit when a shipment is cancelled on its own or with its order.
- Organization memberships: a user can belong to several organizations, with a base role, custom roles and warehouse assignments in each, and works in one at a time. Members of two or more organizations get an organization switcher in the top bar; switching renews the session and CSRF token and opens the dashboard of the chosen organization. Every check (pages, REST, GraphQL, MCP, permissions, exports, notifications) follows the active organization. Users of one organization see no change. See `docs/plans/2026-10-05-multi-company-and-3pl-design.md`.
- API tokens work in the organization they were created in, whatever the browser later switches to, and stop working when that membership is withdrawn. `POST /api/v1/login` takes an optional `organization_id`, and `GET /api/v1/user` lists the user's `organizations`.
- Inter-company transfers: `InterCompanyTransferService::transfer()` moves stock from one organization to another as one atomic operation, booking an `inter_company_out` adjustment in the source and an `inter_company_in` adjustment in the destination that both reference the transfer. The actor needs `transfer_stock` and warehouse access in both organizations; records of the wrong organization, tracked products and kits are refused; an idempotency key makes retries safe. Fires `inter_company_transfer_completed`.
- Plugins: `OrganizationMembershipService` (`add()`, `changeRole()`, `remove()`, `createOrganization()`, `members()`, `organizationsFor()`) and `ActiveOrganization` (`userIn()`, `runAs()`, `authorize()`) join the core PHP API, with the new `organization_switched`, `organization_member_added` and `organization_member_removed` actions. See "Organizations and memberships" in the plugin guide.

- Shipping and fulfilment: several shipments per order, EasyPost rates, labels, tracking and voids, manual shipments, and an optional shipment email to the customer.
- Customer portal at `/portal/{org-slug}` where invited customer contacts see orders, shipments, payments and invoices, and request returns.
- Approval workflows for purchase orders, stock adjustments and stock transfers, each off by default, with a Pending approvals page.
- Line and order discounts, payments and refunds, order payment status, and an Outstanding Balances (receivables aging) report.
- Reports: dead stock, inventory turnover, profit margin, sales by location and ABC analysis; CSV, Excel and PDF export for every report; scheduled report emails.
- Plugin marketplace: browse, install and update signed plugins from inventoros.com. Plugins can ship runtime UI (pages, dashboard widgets, menu items and tabs).
- Per-warehouse reorder points, warehouse and location capacity, fulfilment priority, and enforced warehouse access.
- Scheduled cycle counts, keyboard-wedge and camera scanning, more barcode symbologies and QR codes.
- Purchasing: send POs by email with the PDF, supplier links on products, supplier price history and ratings, quick reorder.
- Invoices with per-organisation numbers, emailed to the customer.
- Order, user and multi-currency product imports; import results row by row.
- Security events in the activity log, user activity alert emails, and Settings > API tokens.
- REST, GraphQL, MCP and webhook coverage for customers, returns, transfers, users, approvals, shipments and payments.
- Production Docker image on GHCR; PostgreSQL and SQLite backups in the updater.
- The cPanel package carries a `release.json` manifest (version, layout, supported PHP range) that the updater checks before it takes the site down. `deploy/cpanel/build-release.php` builds and verifies the package in CI and locally.
- The scheduler works the database queue every minute on shared hosting (`QUEUE_RUN_VIA_SCHEDULER`), and the admin dashboard warns when the scheduler or queue is stuck.
- `APP_PUBLIC_PATH` gives command-line tasks the web root of a split (cPanel) install; the installer and updater set it.
- A plain "requires PHP 8.4.1" message from `index.php` and `artisan` on older PHP.

### Changed

- Role assignments belong to one organization: a custom role, or the Administrator system role, held in one organization grants nothing in another. Existing assignments and API tokens belong to the user's organization after upgrading.
- A write sent from a browser tab still showing another organization (after switching in a second tab) is refused instead of being saved in the active organization.
- Changing the email or password of, or deleting, a user who also belongs to other organizations needs an administrator of each of them, and a delegated user manager may only manage users who hold no admin, manager or extra permission in any organization. Approval decisions, activity log entries and settings follow the organization the work happened in.
- A queued order or product import, and a scheduled report, run as the user in the organization they were started in, and are refused once that user is no longer a member of it.

- `supplier_created`, `supplier_updated`, `supplier_before_delete` and `supplier_deleted` fire from every surface (web, REST, GraphQL), after commit, instead of only from the web screens.
- A stock adjustment without a location keeps the location bins in step: a decrease drains the bins in fulfilment order and an increase lands in the product's primary location (before, the total moved and the bins did not). `StockAdjustment::adjust()` takes `syncBins: false` for callers that move the bins themselves.
- An order that names a warehouse draws its units from that warehouse's location bins first, then falls back to the other bins by warehouse priority; before, the bins drained by priority whatever the order's warehouse. `ProductLocationStockService::consume()` takes an optional preferred warehouse.
- A location-scoped stock audit counts the audited location only: it lists the products stocked there, snapshots what that location holds, and books each difference into it.
- `product_created`, `order_updated`, `purchase_order_created` and the customer hooks fire once per record per transaction, after commit; `order_updated` no longer fires while an order is being created, and `product_created` now runs after the product's options and variants are saved. The `product.updated` and `product.deleted` webhooks now fire for changes made through REST, GraphQL, imports and bulk actions too.
- Products saved as USD only because none was given (API, GraphQL, MCP and products import in 1.0.x) move to their organization's currency when upgrading, and new products without a currency take the organization's. See [UPGRADE.md](UPGRADE.md#currencies-and-money).
- Orders default to the organization's currency on every surface, and an order line without a unit price is priced in the order's currency or rejected when the product has no price in it.
- Money amounts accept at most two decimal places everywhere, and calculated amounts round half up to the cent instead of truncating.
- Outstanding Balances, dead stock, inventory valuation and category performance reports and the dashboard show totals per currency instead of adding currencies together; their exports carry a Currency column.

### Fixed

- Stale transfer, return, work-order and stock-audit requests can no longer reopen completed operations or change completed count evidence; transitions lock and recheck current state.
- Queue reservations outlast the 600-second import/export/report job timeout, preventing overlapping execution. Worker shutdown grace periods allow those jobs to finish.
- The updater takes its rollback backup after entering maintenance and leaves the application in maintenance if restoration fails. Successful updates/restores restart queue workers.
- Docker persists plugin code and UI assets in volumes shared by web, worker and scheduler containers.
- Low-stock report rows are capped before hydration, summaries retain full totals and warehouse stock is fetched in a batch.
- Cycle counts work in organizations with only guest members, and location-scoped drafts snapshot the selected bin.
- Inter-company variant adjustment webhooks include the product from the correct organization.
- The README logo links to inventoros.com and the license includes Inventoros project information.

- Completing a stock audit lowered or raised on-hand stock without touching the location bins, so after a shortfall the locations claimed more than was on hand. Recount adjustments now move the bins with the total, and so do tracked-stock reconciliation and manual adjustments made without a location.
- Completing a stock audit outside a web request (a queued job or a plugin) failed because the recount adjustments had no user; they are attributed to the user completing the audit.
- Order restocks from a queued job or command failed for want of a signed-in user; they fall back to the order's creator.
- Receiving a return outside a web request (a queued job, command or plugin) failed because the restock ledger rows had no user.
- A plugin page was silently left out when any route, of any method, used its URI (for example a page under `/cycle-counts/` hidden by `PUT /cycle-counts/{id}`); only routes answering GET count now, and activation reports real conflicts.
- Order, return, transfer, purchase order and work order numbers kept repeating after the 9,999th of the day, so every further create failed until midnight.
- An order import on MySQL could fail with "Failed to allocate a unique sequence number" when another order took the same number at the same moment.
- A failing row in an import no longer aborts the rest of the file on PostgreSQL.

- Server-side validation, sign-in, password reset and pagination messages were always English. Laravel's messages now ship in `lang/` for all 14 languages, and the user's language (then the language cookie, then the default) applies to web and REST responses.
- Low-stock and out-of-stock alerts never fired for products sold by variant. A variant with its own minimum alerts when it crosses it; otherwise the product alerts when the sum of its active variants crosses the product's minimum. Low-stock alert emails and the `product.low_stock` webhook report that summed stock.
- A completed stock transfer showed "Transferred By: -". The transfer page shows who created it and who completed it; the new `stock_transfers.completed_by` column records the completer (REST `completed_by`), empty for transfers completed before upgrading.
- Users without a permission no longer see buttons and links that only lead to a 403 (new order, add product, the categories and locations tiles, edit and delete icons on orders, products, purchase orders, customers and suppliers, supplier links, new audit and more). Pages check the same permissions as the routes (`resources/js/lib/routePermissions.js`, kept in step by a test).
- The web order form had no currency choice. It has a Currency select (the organization's currency, or a chosen customer's), prefills line prices from the catalogue in that currency and shows totals in it.
- Sales Analysis added orders in different currencies together (revenue, average order value, the daily and status rows, outstanding and the exports). Its figures are in the organization's currency with the others listed beside them, top products carry their currency, and the exports have a Currency column with one line per currency.
- Products sold by variant showed 0 stock, "Out of Stock", a value of 0 and a low-stock alert while their variants held stock. Their stock is now the sum of their active variants' stock on the product list and page, the dashboard, the low stock, valuation, category and dead stock reports, reorder suggestions, the products export and the MCP `list_low_stock` tool; each variant is valued at its own price and cost.
- About 288 success and error flash messages that never reached the page.
- Sidebar items that were hidden from everyone, the discarded language cookie, and several routes that returned 500.
- Fresh installs on MySQL and PostgreSQL, and the web installer's database step.
- The web installer's database step migrating into a new `database/database.sqlite` instead of the MySQL or PostgreSQL database it was given (the shipped `.env.example` says `DB_CONNECTION=sqlite`), reporting success and then failing on the admin step with "Table 'users' doesn't exist". It now switches to the chosen connection before migrating and checks the tables exist there afterwards.
- A web-installed site stayed in debug mode (`APP_ENV=local`, `APP_DEBUG=true` from `.env.example`) and showed stack traces on errors. Finishing the installer sets `APP_ENV=production` and `APP_DEBUG=false`.
- The dashboard's Recent products showed Qty 0 for products sold by variant; it shows their summed variant stock.
- Sales Analysis and the dashboard's revenue this month counted cancelled orders, while the payment position and the analytics reports did not. Cancelled orders are left out of orders, revenue, items sold, average order value, top products, the daily trend and the period comparison; Sales by status still lists them.
- Validation messages named fields by their raw keys in every language ("customer name", "items.0.quantity") and ended with an English "(and 2 more errors)". The order, product and purchase order form fields are named in all 14 languages and the suffix is translated.
- The web installer's database step lifts PHP's time limit while migrating, and after an attempt that stopped part-way ("Table already exists") offers to reset the database and install again.
- The web installer failing with 419 over plain HTTP: `.env.example` no longer forces `SESSION_SECURE_COOKIE=true`; the installer sets it to `true` for HTTPS installs and `false` otherwise. Installer messages are shown in the user's language.
- `/install` and `/` answering 500 on a fresh install with the shipped `.env.example`: sessions and the cache use files until installation completes, since their database tables do not exist yet.
- Dates shown one day early for users west of UTC.
- Batch, serial and variant stock calls that returned 401 in the browser, and variant decrease adjustments that added stock.
- The in-app updater: it follows GitHub's download redirect (one allowlisted https hop at a time, size-capped), installs the cPanel package by its exact name instead of the first ZIP, puts `inventoros/` and `public_html/` in the right places (including `vendor/` and the web root), keeps a SQLite database in `database/`, runs cache and migration commands in a fresh PHP process, and rolls back files, `vendor/`, the web root and the database on failure.
- Plugin pages 404ing (or staying reachable after deactivation) when routes are cached, including every plugin page after `php artisan route:cache` or `optimize`: plugin main files now run once per application instead of once per PHP process, and may return a registration closure.
- Rolling back the purchase order variant migration on SQLite.
- Cancelling an order whose product or variant was deleted afterwards now puts the units back on that product instead of losing them.
- A rolled-back update reports "Update failed" once instead of "Update failed: Update failed and the previous version was restored".
- `php artisan db:seed` on a release install (no dev dependencies) no longer fails, and never creates the development test login in production. The cPanel package no longer ships the end-to-end test and screenshot seeders.

### Security

- Tenant administrators cannot operate installation-wide updates, restores or backups outside the installation owner organization.
- Queued scheduled reports recheck recipient membership, permissions, email and schedule activity at delivery.
- Plugin query guards constrain all OR branches and reject unsafe union builders.
- Vue 3.5.43 and source-map-js 1.2.2 address production dependency advisories; a scoped shell-quote 1.12.0 override addresses the critical development-tool advisory. Remaining Tailwind 3 development-only findings are documented in the release audit.
- Published cPanel packages require a signing key matching the public key distributed to installations, plus matching version and release notes.

- Dashboard figures, GraphQL and MCP check the real permission for each screen and token.
- Stored mail and EasyPost secrets are never sent to the browser.
- XLSX exports cannot contain formulas.
- Marketplace packages are verified against a pinned Ed25519 key and a sha256, with SSRF and zip-slip protection.
- The example plugin ZIP attached to releases is no longer signed with the core update key, so it can never pass the updater's signature check. The release package is checked for `.env` files, tests, dev dependencies and other files that must not ship.
- A user administrator who is not an admin can no longer edit, reset the password of, or delete an admin, a manager, or anyone holding permissions they lack.
- Each organization's mail goes through its own mailer, so a queue worker never sends one organization's mail through another's SMTP. Password-reset and invitation mail always uses the instance mailer (`MAIL_*` in `.env`).
- API tokens: `POST /api/v1/tokens` never mints a token broader than the calling token and the user's permissions. GraphQL approvals and every approval listing honour token abilities.
- Scheduled reports only go to users who may view the report's data. Report files are no longer stored in the queue tables.
- Emailing purchase orders and invoices is rate limited per user and per organization (`DOCUMENT_EMAILS_*`); over the limit the API returns 429 `rate_limited`.
- Order creators cannot approve their own orders unless they are an admin and admins may self-approve (422 `self_approval`).
- Export downloads are limited to the user who requested them and admins. A portal password change signs the contact out of their other portal sessions. The portal invoice no longer shows payment references.
- Purchase order totals are recomputed on every edit, so a shipping- or tax-only REST or GraphQL edit can no longer push a PO past the approval threshold without approval.
- Marketplace signatures cover each package's slug, version and sha256, `plugin.json` must declare the signed version, and updates must be newer, so an older signed package cannot be replayed as an update. The marketplace only updates plugins it installed.
- Plugins are administered by one organization per installation (`INVENTOROS_PLUGIN_ADMIN_ORG`, default the first organization); other organizations' admins can browse plugins only.
- Plugin pages always require sign-in, cannot claim reserved or existing URIs, and plugin links must be http(s).
- Marketplace downloads are streamed to disk and stopped at the size cap.
- Laravel Excel 4.0.3 and PhpSpreadsheet 5.10.0 (CVE-2026-59933, CVE-2026-59932, CVE-2026-59931, CVE-2026-84374). Imports pick their reader from the detected file type.
- Shipment creation checks access to the ship-from warehouse.
- Creating, editing and deleting warehouses in the web app needs `create_warehouses`, `edit_warehouses` and `delete_warehouses`; `view_warehouses` alone used to allow all three.
- Database errors are no longer shown to users. Receiving a purchase order, stock audits, transfers, work orders, order and return actions, imports and the REST and GraphQL equivalents used to put the raw SQL error in the message; they now show the standard error page (HTTP 500) and the error is logged. Business rule refusals (wrong status, not enough stock) are still shown as before.
- Dependency updates clearing every known advisory in the shipped packages: laravel/framework 13.34.0 (debug page XSS, CVE-2026-102279), guzzlehttp/guzzle 7.15.5 and guzzlehttp/psr7 2.13.1 (noncanonical host bypass CVE-2026-69246, host confusion CVE-2026-59882, CRLF injection CVE-2026-55766, cookie scope, proxy and Referer issues), dompdf/dompdf 3.1.6 (SVG local file read CVE-2026-56722, chroot bypass CVE-2026-55554, file existence oracles, image DoS), league/commonmark 2.10.3 (DoS and XSS advisories) and league/flysystem 3.36.0. On the JavaScript side: axios 1.20.0, postcss 8.5.28, nanoid 3.3.19, brace-expansion 2.1.7, browserslist 4.29.3, shell-quote 1.9.0 and vite 7.3.6 with esbuild 0.28.2. `composer audit` and `npm audit --omit=dev` report nothing.
- The updater and the marketplace client refuse URLs whose host is not written in canonical form (userinfo, backslashes, percent-escapes, non-ASCII lookalikes, empty labels, trailing dots), so a host the HTTP client would read differently can no longer pass the download allowlist. Internationalised marketplace hosts must be configured in punycode.
- Names in Markdown mail (the account invitation) are shown as text: a user or organization name written as a Markdown link no longer becomes a link in the email.
- CI audits production Composer and npm dependencies on every change and weekly, and fails on high or critical advisories.
- Build-only npm packages are no longer listed as production dependencies. `tailwindcss-animate` (a Tailwind plugin) pulled Tailwind CSS 3 and its file watcher into the production tree, bringing braces (GHSA-vfj7-8cjw-p6xm, no patched release); it is now a dev dependency, and the libraries bundled into the app (Vue, Inertia, axios) are listed as dependencies. `npm audit --omit=dev` reports nothing. braces remains in the build toolchain only, where it reads the project's own fixed globs; it never ships, because releases contain the compiled assets and no `node_modules`.

## [1.0.x]

Releases 1.0.0 to 1.0.8 are described on [GitHub Releases](https://github.com/Inventoros/Inventoros/releases?q=v1.0).

[Unreleased]: https://github.com/Inventoros/Inventoros/compare/v3.2.0...HEAD
[3.2.0]: https://github.com/Inventoros/Inventoros/compare/v3.1.5...v3.2.0
[3.1.5]: https://github.com/Inventoros/Inventoros/compare/v3.1.4...v3.1.5
[3.1.4]: https://github.com/Inventoros/Inventoros/compare/v3.1.3...v3.1.4
[3.1.3]: https://github.com/Inventoros/Inventoros/compare/v3.1.2...v3.1.3
[3.1.2]: https://github.com/Inventoros/Inventoros/compare/v3.1.1...v3.1.2
[3.1.1]: https://github.com/Inventoros/Inventoros/compare/v3.1.0...v3.1.1
[3.1.0]: https://github.com/Inventoros/Inventoros/compare/v3.0.2...v3.1.0
[3.0.2]: https://github.com/Inventoros/Inventoros/compare/v3.0.1...v3.0.2
[3.0.1]: https://github.com/Inventoros/Inventoros/compare/v3.0.0...v3.0.1
[3.0.0]: https://github.com/Inventoros/Inventoros/compare/v2.9.1...v3.0.0
[2.9.1]: https://github.com/Inventoros/Inventoros/compare/v2.9.0...v2.9.1
[2.9.0]: https://github.com/Inventoros/Inventoros/compare/v2.8.0...v2.9.0
[2.7.0]: https://github.com/Inventoros/Inventoros/compare/v2.6.2...v2.7.0
[2.6.2]: https://github.com/Inventoros/Inventoros/compare/v2.6.1...v2.6.2
[2.6.1]: https://github.com/Inventoros/Inventoros/compare/v2.6.0...v2.6.1
[2.6.0]: https://github.com/Inventoros/Inventoros/compare/v2.5.0...v2.6.0
[2.5.0]: https://github.com/Inventoros/Inventoros/compare/v2.4.0...v2.5.0
[2.4.0]: https://github.com/Inventoros/Inventoros/compare/v2.3.0...v2.4.0
[2.3.0]: https://github.com/Inventoros/Inventoros/compare/v2.1.0...v2.3.0
[2.1.0]: https://github.com/Inventoros/Inventoros/compare/v2.0.0...v2.1.0
[2.0.0]: https://github.com/Inventoros/Inventoros/compare/v1.0.8...v2.0.0
[1.0.x]: https://github.com/Inventoros/Inventoros/releases?q=v1.0
