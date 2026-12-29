# Multi-company and 3PL: core design

> Original design for this feature, kept as background for the code that cites it. Where it and the code differ, the code and the published docs (`docs/site/`) are current.


Core provides memberships and switching (#257), inter-company stock transfers (#258, extended to tracked units and kits in 2.1), and the organization creation, staffing and overview screens. The Multi-Company (`multi-company`) and 3PL Management (`3pl`) plugins build on these services.

## Why

The organization is Inventoros's tenant boundary. Every tenant row carries `organization_id`, `OrganizationScope` constrains every query on a tenant model to the signed-in user's organization, and hundreds of controllers, services, policies, GraphQL resolvers and MCP tools compare a record's `organization_id` with `$user->organization_id`. A user belonged to exactly one organization (`users.organization_id`).

Two paid plugins need more:

- **Multi-Company** groups organizations that one business runs (a holding company and its subsidiaries). The same people work in several of them, and stock moves between them as a controlled, audited operation.
- **3PL Management** stores and ships inventory that belongs to its clients. Each client's stock, orders and bills must be isolated from every other client's, and the 3PL's staff work across all of them.

Neither can be built safely in a plugin alone: who the user is "working as" is decided by core on every request, on every surface, before any plugin code runs.

## Constraints

1. An installation can operate with a single organization. Staff with `manage_members` can use Members there. Creating another organization is an installation-level decision.
2. The organization stays the isolation boundary. No change may let a query, a write, a token, a job or a cached value reach an organization the user is not a member of.
3. Minimal and generic: core gains "a user can belong to several organizations and works in one at a time", plus a way for core services to work inside an organization the actor has been authorized for. Grouping, consolidated reporting, inter-company pricing, client billing and the like stay in the plugins.

## Decision 1: the active organization is `$user->organization_id`, resolved per request

### Options considered

| Option | Verdict |
|--------|---------|
| A. Replace every `$user->organization_id` read with a tenancy service call | Rejected. 275 files read it; a missed one is a cross-tenant hole that no test would name. |
| B. Persist the chosen organization on the user row when switching | Rejected. The row is shared by every browser session and every API token of the user: switching in one tab would move the user's tokens and other sessions into another organization. |
| C. One user account per organization | Rejected. Duplicate credentials, two-factor secrets and audit identities; no switching. |
| **D. Keep `users.organization_id` as the home organization, and make the attribute mean "the active organization" on the authenticated instance only** | **Chosen.** Every existing check applies unchanged to whichever organization is active; the choice of organization is made once, in one place, per request. |

### How the active organization is resolved

`App\Services\Organizations\ActiveOrganization` sets it in memory, never on the row (`User::useOrganization()`, which syncs the attribute's original value so a later `save()` of other fields never writes it, and refuses to save a changed `organization_id`/`role` on a switched instance).

| Context | Active organization |
|---------|--------------------|
| Browser session | Home organization, until the user switches. The choice is stored in the session as `{user_id, organization_id}`, re-checked against the user's memberships every time the user is resolved (`Authenticated` event), dropped when it no longer matches (membership withdrawn, organization disabled or deleted, a different user) and cleared at every staff sign-in (`Login` event). Customer portal sign-ins (the `customer` guard) are ignored. |
| API token (REST, GraphQL, MCP) | The organization the token was created in (`personal_access_tokens.organization_id`, stamped by `User::createToken()`). `User::withAccessToken()` applies it; `Sanctum::authenticateAccessTokensUsing()` refuses a token whose membership is gone. The browser's choice never reaches a token request. Legacy tokens without an organization work in the home organization. |
| Queued job, command, scheduler | No signed-in user, so no scope (unchanged). A job that acts for a user records the organization at dispatch and loads the user into it with `ActiveOrganization::userIn($userId, $organizationId)`, which returns null when they are no longer a member (`ProcessOrderImportJob`, `ProcessProductImportJob`, `ScheduledReportRunner` do this now). |
| Core service working in a second organization | `ActiveOrganization::runAs($user, $organizationId, $permissions, $callback)`: checks the membership and the permissions there, then runs the callback inside `OrganizationContext::run()`, which narrows `OrganizationScope` and the `organization_id` stamped on new tenant rows to that organization for the callback only. `OrganizationContext` is a scoped binding, so an override never outlives its request or job. |

### Data model

| Table | Change |
|-------|--------|
| `organization_user` (new) | `organization_id`, `user_id`, `role` (admin, manager, member: the base role in that organization), unique per pair. Every existing user gets a row for their home organization; `User` keeps that row in step with `users.organization_id` / `users.role`. Infrastructure like `users` and `roles`: no `OrganizationScope`. |
| `role_user.organization_id` (new) | Custom and system role assignments belong to one organization. Backfilled with the user's home organization. `User::roles()` reads, attaches, syncs and detaches within the active organization, so the Administrator system role held in one organization grants nothing in another. The unique index becomes `(role_id, user_id, organization_id)`. Eager loading (`User::with('roles')`, used by user lists) matches each user's home organization. |
| `personal_access_tokens.organization_id` (new) | The organization the token works in. Backfilled with the token owner's home organization. |
| `organization_invitations` | Holds the inviting organization, inviter, recipient email, proposed access, token hash, expiry and acceptance or revocation. A new account is created on acceptance. |

### Permissions

All checks read the active organization: the base role is the membership's role, custom roles are those assigned in that organization, warehouse assignments are filtered by the warehouses' organization (as they already were), and `auth.permissions`, `api.permission`, the web `permission` middleware, GraphQL and MCP gates follow. A user who is an administrator at home and a plain member elsewhere is a plain member there.

The home organization owns the account. Its administrators edit, reset and delete the user on the existing Users screens, which keep listing home users only, with two limits once the account also works elsewhere (`RoleAssignmentGuard`):

- A non-admin (a delegated user manager) may manage a user only if that user holds no admin or manager role, and no permission the manager lacks, in ANY organization they belong to. Without this, a user manager could reset the password of a home user who administers another organization and sign in there.
- Changing the email or password of, or deleting, an account that belongs to other organizations needs an administrator of each of them (an organization's last administrator is never deleted). The name and the home base role stay editable by home administrators. The user changes their own email and password from their profile as before.

**Members** lists home and added members in the active organization. The web and REST controllers use `MemberManagementService` for member changes and `OrganizationInvitationService` for invitations. Both require `manage_members`. Delegated role grants are bounded by the actor's permissions, and warehouse grants also require `manage_warehouse_users` and access to the warehouse. Direct additions are limited to colleagues in another organization the actor manages. An invitation gives access on acceptance.

`OrganizationMembershipService` protects the home membership and the last administrator. Withdrawal removes the member's local role assignments, warehouse assignments and bound tokens, records the change in that organization's security log and fires `organization_member_removed`. If an organization is disabled or deleted, its bound tokens stop authenticating. A session that loses access falls back to an available membership or shows **No active organization**.

### Sessions and the browser

- When the active organization changes, `POST /organizations/switch` checks the membership, stores the choice, clears `active_warehouse_id`, renews the session ID and CSRF token, and fires `organization_switched`. It records the switch in the destination and, when present, the previous organization. The default destination is the dashboard. The overview can also request Members or Organization Settings, where the destination's permission checks apply.
- The switcher appears for users with multiple active organizations, permission to create one, or a pending invitation for their verified email. The first two groups also have access to the searchable overview. Its deferred figures are computed per organization inside `runAs()`.
- A switch applies to the whole session, so a second tab opened earlier still shows the previous organization's forms. Every Inertia visit and axios request carries the organization its page was rendered for (`X-Inventoros-Organization`); `EnsureActiveOrganizationMatches` refuses a write whose header names another organization (409 for JSON, otherwise back to the dashboard with a warning) instead of letting it land in the active one. Switching and signing out work from any tab.

### Known limits (deliberate, for the plugins to extend)

- Organization-wide notifications (low stock, new orders, returns, approval requests, account activity alerts), scheduled report recipients and the user pickers (cycle count assignee, warehouse assignments, stock adjustment and activity log filters) address the organization's members: its home users and the members added from other organizations (`User::scopeMemberOf()`, `ActiveOrganization::membersIn()`, the `OrganizationMember` validation rule). Each recipient is loaded into that organization first, so permission filters use the roles held there (stock and new order alerts, as before, only count roles assigned there, not the base role), notifications are created there and emails use its mail settings and the member's current address. A withdrawn member stops receiving them and leaves the pickers at once. The Users screens still list home users only, since the home organization owns the account.
- After-commit listeners may run after the `runAs()` context ends. Use the organization ID passed to the hook or carried by its record. The organization model itself carries `id`, and inter-company transfers identify both sides.
- Core owns the overview, creation, Members and invitation screens. `INVENTOROS_ORGANIZATION_CREATION` governs the web creation flow. Plugins calling `createOrganization()` authorize their own callers. Changing `is_active` through the model or deleting the model fires `organization_status_changed`. A plugin can use this to follow a client's status.
- Plugins can follow `organization_created`, `organization_member_added`, `organization_member_removed`, `organization_member_role_changed`, `organization_member_access_changed` and the `organization_invitation_sent`, `organization_invitation_accepted` and `organization_invitation_revoked` actions. For receiving charges, `purchase_order_receipt_recorded` supplies every booked delivery, including successive partials. The overview exposes `organization_overview_metrics` for per-client figures. See [Building on organizations](../PLUGIN_DEVELOPMENT.md#building-on-organizations) for payloads, counts and page slots.
- Activity log entries belong to the organization of their subject (a user account's entries to its home organization; work done inside `runAs()` to that organization), not to the organization the actor happened to have active.
- A request already in flight when the user switches in another tab finishes in the organization it started in, and with the array, file or database session drivers it may write the old session data back after the switch (Laravel saves the whole session at the end of each request). The stored choice is re-checked against the memberships on the next request, so this can never reach an organization the user does not belong to; at worst the next page shows the previous organization again.
- The stale-tab guard compares the header with the active organization. After an Inertia reload the tab adopts the new organization and its header with it, so a form re-submitted from that page is sent to the new organization; its records then answer 404 there (they belong to the previous one) rather than being changed. The guard is a safety net for writes, not an isolation boundary: the boundary is the scope and the membership checks.

### Isolation test inventory

`tests/Feature/Organizations/` (every test signs in once and resolves the user from the session again on each request, as a browser does):

| Surface | Test |
|---------|------|
| Web pages, reads | `OrganizationSwitchingTest::test_switching_confines_every_page_to_the_chosen_organization` (index, show of the other organization's record: 404) |
| Web writes | same test: update and delete of the other organization's record 404 and change nothing; a new record lands in the active organization |
| Shared props, regional settings | same test (`auth.organization`, `auth.user.organization_id`, `regional.currency`) |
| Session fixation and renewal | `test_switching_renews_the_session_and_csrf_token_and_forgets_the_warehouse`, `test_the_session_from_before_the_switch_no_longer_signs_anyone_in`, `test_signing_in_always_starts_in_the_home_organization`, `test_an_active_organization_stored_for_another_user_is_ignored`, `test_a_user_cannot_switch_into_an_organization_they_do_not_belong_to` |
| Membership changes mid-session | `test_a_withdrawn_membership_ends_on_the_next_request`, `test_a_disabled_organization_ends_the_session_there_on_the_next_request`, `test_disabled_and_deleted_organizations_cannot_be_switched_to` |
| Permissions per organization | `test_permissions_are_those_held_in_the_active_organization`; `OrganizationMembershipTest::test_roles_are_held_per_organization` (custom role, Administrator system role, a relation eager-loaded for home) |
| Stale browser tab | `test_a_write_from_a_tab_still_showing_the_previous_organization_is_refused` |
| Notifications | `test_notifications_of_another_organization_stay_in_it` |
| Recipients and pickers | `MemberRecipientsTest` (each organization-wide notification, approval requests, account alerts, scheduled report options, validation and delivery, cycle count, warehouse and filter pickers: members from another organization included, withdrawn members and other organizations' users left out, permissions evaluated in the target organization, Users screen unchanged) |
| Exports | `test_an_export_made_in_another_organization_cannot_be_downloaded` |
| Warehouses | `test_the_active_warehouse_must_belong_to_the_active_organization` |
| Cache keys | `test_cached_settings_follow_the_active_organization` (settings are cached per organization id) |
| REST | `TokenOrganizationBindingTest::test_rest_requests_work_in_the_token_organization_only`, `test_the_browser_session_organization_does_not_reach_token_requests`, `test_permissions_are_those_held_in_the_token_organization` |
| Token binding | `test_a_token_is_bound_to_the_organization_it_was_created_in`, `test_a_token_of_a_withdrawn_membership_stops_authenticating`, `test_a_token_of_a_disabled_organization_stops_authenticating`, `test_a_legacy_token_without_an_organization_works_in_the_home_organization`, `test_signing_in_over_the_api_*`, `test_tokens_are_listed_and_revoked_per_organization`, `test_tokens_minted_over_the_api_stay_in_the_calling_organization` |
| GraphQL | `test_graphql_works_in_the_token_organization_only` (list, single record, mutation) |
| MCP | `test_mcp_works_in_the_token_organization_only` (`who_am_i`, `list_products`, `get_product`, `adjust_stock`) |
| Customer portal | `PortalOrganizationIsolationTest` (a staff switch and a portal sign-in in the same browser do not affect each other) |
| Queued jobs | `BackgroundOrganizationContextTest::test_a_queued_order_import_runs_in_the_organization_it_was_started_in`, `..._fails_once_the_membership_is_withdrawn` |
| Scheduled reports | `test_a_scheduled_report_runs_as_its_owner_in_the_schedule_organization`, `..._is_skipped_once_its_owner_left_the_organization` |
| Service context | `test_run_as_confines_scoped_queries_and_new_rows_to_the_organization`, `..._restores_the_scope_when_the_callback_throws`, `..._scopes_queued_work_that_has_no_signed_in_user`, `..._refuses_non_members_and_missing_permissions`, `test_the_context_override_is_per_request_and_job` |
| Account integrity | `OrganizationMembershipTest` (home membership sync, switched instance never writes the home row, one assignment per role, user and organization, backfill) |
| Account takeover across organizations | `CrossOrganizationAccountTest` (user manager vs an admin elsewhere, on web and REST; permissions held elsewhere; home administrator vs credentials, email and deletion; administrator of every organization may; another organization's last administrator) |
| Disabled organizations | `OrganizationSwitchingTest::test_a_disabled_home_organization_holds_no_data_for_its_users`, `TokenOrganizationBindingTest::test_tokens_of_a_disabled_home_organization_stop_authenticating` |
| Logs, settings, licences, approvals | `BackgroundOrganizationContextTest::test_work_inside_run_as_is_logged_and_configured_in_that_organization`, `test_changes_to_a_user_account_are_logged_in_its_home_organization`, `test_an_approval_decision_reaches_the_requester_in_the_request_organization`, `test_a_queued_product_import_fails_once_the_membership_is_withdrawn` |
| Broadcasts | Not applicable: core registers no broadcast channels. Notifications are database rows, covered above. |

## Decision 2: inter-company transfers are a paired, audited core operation

Moving stock between two organizations must be atomic (both sides or neither), checked in both organizations, and visible in both ledgers. A plugin cannot do that safely from outside: it would have to reach into the second organization's rows past `OrganizationScope`.

`App\Services\Organizations\InterCompanyTransferService::transfer($actor, $from, $to, $lines, $notes, $idempotencyKey)`, tested in `tests/Feature/Organizations/InterCompanyTransferServiceTest.php` (both ledgers, bins, variants, all-or-nothing, membership and `transfer_stock` on each side, wrong-organization records, warehouse access, idempotency, a request in either organization, webhooks of both organizations) and `InterCompanyTrackedTransferTest.php` (serials, batches, kits):

- Authorizes the actor in BOTH organizations (membership plus `transfer_stock` in each, and warehouse access to the named locations in each; a user restricted to some warehouses must name accessible locations on both sides, so variant stock, which has no locations, is out of reach for them), checks every product, variant, location, serial and batch belongs to the organization named for it, and that both sides of a line are the same kind of product (tracked the same way, kit into kit).
- Locks every product (kit components included) and variant involved in ascending id order, then the serials and batches of both organizations in ascending id order (the order order fulfilment uses), then, in one transaction, books an `inter_company_out` adjustment in the source organization (inside `runAs($from)`, never below zero) and an `inter_company_in` adjustment in the destination (inside `runAs($to)`). Both adjustments reference the same `inter_company_transfers` row, which records both organizations, the actor, the lines and both adjustment ids. Bins move with the totals, as for any adjustment.
- An optional idempotency key makes a retried call return the first transfer instead of moving stock twice.
- Fires `inter_company_transfer_completed` after commit, with the lines' serials and batches loaded.

### Tracked units and kits

The units of a tracked product are tenant rows (`product_serials`, `product_batches`, each with `organization_id`, serial numbers unique per organization), so they cannot simply change hands: each side keeps its own rows, and the transfer links them.

| Kind | Caller names | Source | Destination | Linked in |
|------|--------------|--------|-------------|-----------|
| Serial tracked | `serials`: serial numbers of the source product's `available` serials | Each serial stays, with the new status `transferred` (kept for history, no longer counted as stock by the reconciliation, and refused by the serial API's status changes) | A serial with the same number on the destination product, `available`. If the destination organization already has that number the whole transfer fails, unless that row is `transferred` (the unit left it earlier and is coming back), in which case that row is revived on the destination product. | `inter_company_transfer_serials` (line, serial number, `from_serial_id`, `to_serial_id`) |
| Batch tracked | `batches`: `{batch_id, quantity}` of the source product's batches | Each batch's quantity is decremented (several lines drawing on one batch count together; more than it holds is `InsufficientStockException`) | The destination product's batch with the same lot number and expiry date is topped up, or one is created with the same lot number, manufacture and expiry dates. Whether two lot numbers are the same is decided by the database, as for the unique index: under a case- or accent-insensitive collation (MySQL's default) `LOT-A` tops up `lot-a`. A destination lot with that number and another expiry date fails the transfer, as does one lot number arriving with two expiry dates; a lot added to the destination product by a concurrent request is a validation error, not a server error. | `inter_company_transfer_batches` (line, lot number, dates, quantity, `from_batch_id`, `to_batch_id`) |

`quantity` may be left out of a tracked line; when given it must equal the units named. Batches are named, never picked first-expiry-first-out: FEFO allocation consults `batch_allocatable_quantity` with an order line, which a transfer does not have, and moving a held (quarantined, recalled) lot to another company by accident is worse than asking the caller to choose. Tracked units move by product, not variant (serial and batch rows carry no variant).

The product totals still move through the `inter_company_out` / `inter_company_in` adjustments, so after a transfer each side's tracking records and recorded stock agree exactly as well as they did before it.

**Kits.** A virtual kit holds no stock of its own (its availability is derived from its components). A kit line is exploded server-side into one line per component: the source kit's bill of materials is matched, by component SKU, to the destination kit's, which must list the same SKUs in the same per-kit quantities. Each component line moves quantity x per-kit quantity units (whole units only; a fractional result is refused), is checked like any other line (organizations, warehouse access, bins) and records `from_kit_product_id`, `to_kit_product_id` and `kit_quantity`. Components that are serial or batch tracked, sold by variant or kits themselves are refused rather than guessed: the caller transfers them as their own lines. The bills of materials are read before the products are locked and compared again after, so a kit edited mid-transfer fails instead of moving the wrong components.

Options rejected for kits: moving the kit as a unit (it has no stock to move); letting the caller map each component (more surface, and a wrong map moves the wrong stock); matching components by position (BOM order is cosmetic).

The Multi-Company plugin builds its documents (inter-company sale, purchase, in transit, pricing) on top and calls the service for the stock movement.

## Decision 3: 3PL clients are organizations

### The two models

**A. Ownership dimension inside one organization.** The 3PL is one organization; each client is a "party", and an `owner_party_id` is added to stock (on `product_location_stocks`, or a separate ownership ledger like Consignment's `plg_consignment_ownership_ledger`).

**B. One organization per client.** Each client is an organization holding the client's products, stock, orders, customers and documents. The 3PL's staff are members of every client organization (Decision 1); the 3PL operator's own organization holds the plugin's configuration, rate cards and billing.

### Evaluation

| Concern | A. Owner dimension | B. Organization per client |
|---------|--------------------|----------------------------|
| Isolation between clients | A new, second scope that every core read, write, report, export, search, webhook, REST, GraphQL and MCP path would have to honour. Each path missed is a leak between clients, and there are hundreds. | The existing organization boundary, the most tested part of core, plus this design's membership checks. Nothing new to miss. |
| Core risk | High: changes the stock model every module reads. | None beyond Decision 1. |
| SKUs | Two clients using the same SKU collide (SKUs are unique per organization). | Each client keeps its own SKUs. |
| Valuation, reports | Core reports would value client-owned stock as the 3PL's own; every report needs an owner filter. | Correct by construction: each client's reports cover its own stock. |
| Client-facing access | Needs per-party filtering of every screen. | A client's own users are home users of their organization with whatever role the 3PL gives them, so the whole application works for them already, isolated. The customer portal (G16) remains available per organization. |
| Billing per client | Aggregate per party across shared tables. | Natural: per organization. |
| Shared physical warehouse | Natural: one set of bins. | Each client organization has its own warehouse and location rows describing the same building and bins. Physical capacity and occupancy across clients is the plugin's map (below). |
| Operator views across clients | Natural. | The plugin aggregates per client organization through `runAs()`, which checks the operator's membership and permissions in each. |

### Decision

**B.** It has the strongest isolation (the boundary core already enforces everywhere) and adds no core risk beyond Decision 1. The costs (per-client warehouse and bin rows, aggregation across organizations) are plugin work, contained in plugin tables, and every cross-client read goes through a membership check.

Consequently there is **no core ownership primitive** (no `owner_party` column, no core ownership ledger). Consignment keeps its own ownership ledger: consignment is ownership inside one business, which does not need a tenant boundary, while 3PL clients do.

### What the 3PL plugin must do, in its own tables

- `plg_3pl_clients`: client account, its `organization_id` (created with `OrganizationMembershipService::createOrganization()`), status, contract, SLA settings. The operator's staff are added to each client organization with `add()`; client users are created as home users of the client organization by its administrators (the 3PL operator or the client).
- `plg_3pl_sites` and `plg_3pl_bins`: the physical building and bins, owned by the operator organization, with `plg_3pl_bin_locations` mapping each physical bin to the per-client `product_locations.id` that represents it in each client organization. Capacity, occupancy and putaway across clients are computed here, by reading each client organization through `runAs()`.
- Receiving (ASNs), pick, pack, ship and returns run as core documents in the client's organization (`runAs($operator, $clientOrg, ...)` calling the core services with the member the callback receives), so client stock, orders and shipments stay in the client's ledgers.
- `plg_3pl_rate_cards` (versioned), `plg_3pl_billing_events` (immutable, each referencing its source record, client organization and rate card version, reproducible by re-running), `plg_3pl_storage_snapshots` (daily, per client organization and physical bin), `plg_3pl_invoices`, `plg_3pl_sla_events`: all keyed by client `organization_id`, written by the operator organization's jobs, which record the organization they act in.
- Holds on client stock for outbound orders wait for the reservations design (G4, `2026-10-05-stock-reservations-design.md`).
- Tests: a client user and an operator user, across REST, GraphQL, MCP, web, portal and jobs, never reaching another client's organization.

### What the Multi-Company plugin must do

- Maintain `plg_multi_company_groups` and the organizations in each group. Direct operators to the core Create organization and Members screens for company creation, invitations and staff access.
- Consolidated, read-only reporting that reads each company through `runAs()` with the viewer's permissions there, never with `withoutGlobalScope()`.
- Inter-company documents and pricing on top of `InterCompanyTransferService`.
