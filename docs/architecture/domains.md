# Domains

From 3.0 the code is grouped by what it does for a business instead of by the kind
of class it is. Everything about orders is in one place, whether it is a model, a
job or an email.

```
app/
  Domains/<Domain>/    Models, Services, Actions, Enums, Policies, Observers,
                       Exports, Imports, Exceptions, Support ...
  Jobs/ Mail/ Notifications/    What goes through the queue (see below).
  Http/ GraphQL/ Mcp/ Console/    Ways in. They check the request and call a domain.
  Compatibility/       Keeps the 2.x class names working.
  Support/             Helpers with no business meaning.
  Services/Update*     The updater (see below).
```

It is still one application with one database. Domains share transactions, and
models stay plain Eloquent.

## The domains

| Domain | Owns |
|---|---|
| **Organizations** | Organizations, members, invitations, users, roles, tokens, tenancy |
| **Platform** | Plugins, hooks, marketplace, settings, files, activity log |
| **Currency** | Currencies, money, line tax arithmetic, exchange rates |
| **Catalog** | Products, variants, categories, kits, barcodes, product import and export |
| **Stock** | Warehouses, locations, bins, adjustments, reservations, transfers, audits, serials and batches |
| **Purchasing** | Suppliers, purchase orders, reordering, replenishment |
| **Sales** | Customers, orders, payments, returns, backorders, customer portal |
| **Fulfillment** | Shipments, carriers, packing slips and pick lists |
| **Manufacturing** | Work orders |
| **Approvals** | Approval rules and decisions |
| **Notifications** | In-app and email notifications, webhooks |
| **Documents** | PDF documents and who they are sent to |
| **Scanning** | The scan station: scan sessions, session lines and the scan history, command barcodes, and which core permission each scan workflow needs |
| **Reporting** | Reports, saved and scheduled reports, data exports, organization overview |

## Rules

1. **A rule lives in one place.** An operation that changes data is one service
   method or one action in the domain that owns the data. Web, REST, GraphQL and
   MCP all call it. They may word the answer differently, but not decide it.
2. **Domains never depend on the ways in** (`Http`, `GraphQL`, `Mcp`, `Console`).
3. **Dependencies point one way.** `DomainBoundariesTest` holds the list of what a
   domain may use. Organizations, Platform and Currency are foundations that every
   other domain may use.
4. **Nothing gets worse.** Dependencies that break rule 2 or 3 today are listed in
   `tests/Feature/Architecture/domain-dependencies.json`. Adding one fails the
   build, and so does leaving one in the list after it is gone.

Hooks and events are the way to react across a boundary that may not be crossed.
A domain announces what happened, and the interested domain listens.

## Backwards compatibility

3.0 moves classes. It does not break what was written against 2.x:

| What | How it keeps working |
|---|---|
| `use App\Models\Order\Order;` in a plugin, its type hints, `instanceof`, `catch` | The 2.x name is an alias of the class, declared as soon as the class is loaded |
| `app(\App\Services\OrderService::class)`, `bind`, `extend`, `instance`, `unset($app[...])`, a deferred provider's `provides()` | The container treats both names as one binding |
| `Event::listen('eloquent.created: App\Models\...')`, `Event::forget()`, `Event::hasListeners()` | Event names are translated. A wildcard such as `eloquent.saved: App\Models\Inventory\*` matches both the new and the 2.x name of each event |
| `remove_action()` / `remove_filter()` with `[\App\Listeners\...::class, 'method']` | A callback is matched under either class name |
| `$user->can('create', \App\Models\Order\Order::class)`, `Gate::policy()` | The gate looks a policy up under either name |
| Class names in the database (activity log, stock adjustments, tokens) | Unchanged. They are still written and returned with the 2.x name, so no rows are migrated and API responses do not change |
| Jobs, mails and notifications queued before the update | Their classes did not move, and what they carry unserializes to the moved classes |
| Routes, REST, GraphQL, MCP, hooks, database, `.env` | Unchanged |

`ClassNamesTest` checks these, and the rest of the test suite is kept on the 2.x
names on purpose. There is no plan to remove the 2.x names.

Two things to know when writing a plugin:

- Compare a stored class name with `$model->getMorphClass()` or the 2.x name, not
  with the new name.
- `$object::class` and `get_class()` return the new name. Use `instanceof` to compare.
- `class_uses_recursive()` and `class_implements()` return the new names. Compare with
  `ClassNames::current()` of the 2.x name, or with both names.
- A wildcard listener (`Event::listen('eloquent.*', ...)`) receives the event name with
  the new class name.

Going **back** from 3.0 to 2.x, let the queue empty first. Jobs name their models the
2.x way, but a queued email can carry a whole model, which 2.x cannot read.

New code should use the new names. `App\Compatibility\ClassNames::current()` and
`previous()` translate between them.

## What did not move

Names that are kept or compared **as text** stay where they are, because an alias
cannot help there:

- `App\Jobs`, `App\Mail` and `App\Notifications`. The queue stores them by name, and
  Laravel's fakes (`Queue::fake()` and the like) compare them by name.
- `App\Models\Scopes\OrganizationScope`. `withoutGlobalScope(OrganizationScope::class)`
  finds the scope by its name.

`App\Services\UpdateService`, `App\Services\Update\*` and what they use in
`App\Support` stay where they were in 2.x. During an in-app update the **old** code
is still running after the files were replaced, and it looks for its classes at the
old paths.

Migrations keep the 2.x names too. They describe what was stored at the time.

## Adding code

- A new operation: a class in `Domains/<Domain>/Actions` with one public method, or a
  method on the service that already owns it.
- A new model: `Domains/<Domain>/Models`. It has no 2.x name, so it needs nothing in
  `class-names.php`.
- A job, mail or notification: `App\Jobs`, `App\Mail` or `App\Notifications`.
- A class that moves again: change its current name in `class-names.php`.
