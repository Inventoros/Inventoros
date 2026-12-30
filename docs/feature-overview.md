# Features

## Features

### Inventory & Product Management
- Full product CRUD with SKU, pricing, stock levels, categories, locations, and barcodes
- **Product variants** with options (size, color, material) and variant-specific SKUs, pricing, and stock
- **Kitting & bundling** -- create virtual kit products with auto-calculated stock from components, and see which component limits each kit and how many more units one more kit needs
- **Assembly & work orders** -- production workflow that consumes components and produces finished goods
- **Batch tracking** with lot numbers, expiry dates, and manufacturing dates
- **Serial number tracking** with individual status management, and a reconcile command for stock that drifts from its serial or batch records ([guide](features/tracked-stock.md))
- Barcodes in Code 128, EAN-13, UPC-A, EAN-8 and Code 39, QR codes for products and locations, bulk printing, and keyboard-wedge or camera scanning
- **Scan station** for receiving, moving, adjusting, picking, verifying and counting with a handheld scanner and printed command barcodes, with serial and lot capture at pick ([guide](features/barcode-scanning.md))
- Configurable SKU patterns with auto-generation
- CSV import/export for products, orders and users, with row-by-row results
- Scheduled cycle counts and stock audits

### Multi-Warehouse Management
- **Multiple warehouses** with addresses, contacts, and per-warehouse settings
- **Warehouse-level user access control** -- restrict staff to specific warehouses
- **Global warehouse switcher** in the header to filter all views
- **Inter-warehouse stock transfers** with shipping method, tracking number, and transit status
- Default warehouse per organization with manual override on orders
- Per-warehouse reorder points, warehouse and location capacity, and fulfilment priority
- Locations nested within warehouses (Warehouse > Aisle > Shelf > Bin)

### Order & Supply Chain
- Full order lifecycle with automatic inventory adjustments and row locking
- Order approval workflow (pending, approved, rejected)
- **Line and order discounts, payments and refunds**, order payment status, and an accounts-receivable aging report
- **Invoices** with per-organization numbering, emailed to the customer as a PDF
- **Returns & exchanges (RMA)** -- full return lifecycle with automatic stock restoration
- Purchase orders emailed to suppliers with the PDF, item receiving, supplier price history and ratings
- Choose a receiving bin per delivery line, with warehouse access checks and planned destinations preserved ([guide](features/purchase-order-receiving.md))
- Customer management with order history
- Automated reorder points with supplier-grouped PO generation

### Shipping & Fulfilment
- Printable order pick lists and price-free, shipment-specific packing slips, including partial and manual shipments ([guide](features/fulfillment-documents.md))
- **Shipments** per order, including partial shipments; orders move to shipped and delivered as they go
- **EasyPost** rates, label purchase, tracking and voids, or manual shipments with your own tracking
- Tracking updates by webhook with a polling backstop, and an optional shipment email to the customer

### Customer Portal
- A B2B portal per organization at `/portal/{org-slug}` for invited customer contacts
- Customers see their orders, shipments, payments, balance and invoice PDFs, and request returns

### Approval Workflows
- Optional approval for purchase orders, manual stock adjustments and stock transfers, with thresholds
- Approving a move held at the scan station also books it
- A Pending approvals page with a count in the sidebar (and a dot on the Workspace rail icon when that section is closed); all workflows are off by default

### Reports & Analytics
- Valuation, stock movement, sales analysis, low stock, dead stock, inventory turnover, profit margin, sales by location and ABC analysis
- **Custom report builder** over 6 data sources with columns, filters, sorting and shared templates. Product, order and purchase order amounts are shown in their own currency, not converted, and exports add a Currency column beside them. A date filter such as "Created = 2026-12-01" means that day in the organization's time zone; the order date of an order or purchase order is a calendar day and is compared as it is
- Export any report to CSV, Excel or PDF, and email saved reports on a daily, weekly or monthly schedule

### User & Access Management
- Staff can switch organizations and see activity figures for each one according to their permissions. Authorized administrators can create an organization with an optional first warehouse. See [Organizations and members](site/sections/organizations.md).
- Staff with `manage_members` can add colleagues, invite people by email and manage roles and warehouse assignments per organization. Members can leave an organization they joined from Account Settings.
- Role-based access control with 30+ granular permissions
- Custom roles with reusable permission set templates
- New passwords (sign-up, reset, invitations, account settings, users set by an administrator and the installer's administrator) need at least 12 characters and must not appear in a known data breach. The breach check sends only the first five characters of the password's SHA-1 hash to Have I Been Pwned; if the service cannot be reached within five seconds the password is accepted, and `PASSWORD_CHECK_BREACHED=false` turns the check off. Existing passwords are not rechecked and keep working until they are changed
- Sign-in is limited per client address and per account. After 20 wrong passwords for one email within an hour (web and API together, from any address), sign-in for that email is refused, even with the right password, until the hour is up. Each attempt is counted before its password is checked, so many requests sent at once cannot get past either limit. This stops password guessing from many addresses, but it also means someone who knows an email can hold that account: so a browser that has signed in to the account since 3.1.5, through the sign-in form or its "Remember me" cookie, is not held by this limit (the browser keeps one cookie for the ten accounts that signed in on it most recently; each account's entry only works for that account and stops working when its password or sign-in email changes, except in the browser where the user changed their own password or email), completing a password reset clears it, and an operator can clear it with `php artisan inventoros:unlock-sign-in user@example.com`. The API has no such cookie and stays limited
- Customer portal sign-in has the same per-account limit, kept separately for each organization's portal: 20 wrong passwords for one contact email at one organization within an hour pause portal sign-in for that contact, whatever the address, without touching a staff account or another organization's contact with the same email. A browser that has signed in to that portal account before (with the sign-in form or by accepting the invitation; the portal uses its own cookie, apart from the staff one) is not held by it, completing a portal password reset clears it, and staff who can edit customers can clear it with Clear sign-in limit in the customer's Portal access card (recorded in the activity log as `portal.sign_in_unlocked`), or an operator with `php artisan inventoros:unlock-sign-in contact@example.com --portal --organization=<id or slug>`. A portal lockout is recorded once per account every five minutes as `portal.lockout`; as with staff sign-in, attempts refused by the limit add no row of their own
- Two-factor authentication (TOTP with setup wizard, QR code, and recovery codes)
- Changing your password or sign-in email, creating an API token, turning two-factor on or off, deleting your account, resetting stock to zero and confirming your password ask for the current password. After five wrong passwords these checks pause for 15 minutes for that account (signing in is not affected), and each wrong password is recorded in the activity log as a security event (`auth.password_check_failed`). The first request refused by the pause is recorded as `auth.password_check_locked` (with the route and IP address, never the passwords typed); the account holder then gets an email saying wrong passwords were entered in their signed-in session, whatever their email preferences, and administrators with user activity alerts turned on get the repeated failed sign-in alert marked "while signed in", each at most once every 15 minutes. The session is not signed out, so someone who mistypes is not thrown out; choosing a new password (with "Forgot your password?", or set by an administrator) signs out the account's other browser sessions
- A changed password, whether you changed it or an administrator set it, is recorded in the activity log as `user.password_changed` with who made the change (never the password), and the account gets an email saying so. A changed sign-in email is recorded as `user.email_changed` with the old and new address, and the old address gets an email saying so. A completed password reset is recorded as `auth.password_reset` instead
- API token management (create, list, revoke)

### REST & GraphQL APIs
- **REST API v1** covering products, orders, payments, shipments, approvals, customers, returns, transfers, users and more
- **GraphQL API** with queries and mutations, permission checks, and query depth/complexity limits
- **MCP server** at `/mcp` so AI clients can read and act on inventory with a user's token ([docs/mcp/README.md](mcp/README.md))
- OpenAPI spec in [docs/api/openapi.yaml](api/openapi.yaml), also served by a running install at `/docs/api`
- Sanctum token authentication with scoped abilities

### Plugin System
- WordPress-style hooks and filters
- Runtime plugin UI: pages, dashboard widgets, menu items and tabs, loaded without rebuilding the app
- **Plugin marketplace**: install and update signed plugins from inventoros.com
- Sample plugin with documentation

### Notifications & Integrations
- Email notifications with multi-provider support (SMTP, Mailgun, SendGrid)
- Customizable templates with per-user preferences
- Webhook system with HMAC-SHA256 signing, exponential backoff retry, and delivery logs

### System & DevOps
- Multi-tenant architecture with organization-based data isolation
- Installer wizard with database validation and admin creation
- Update manager with automatic backups (UI + CLI)
- Activity logging with filtering and export
- Dark mode with persistent preferences
- Global search command palette (Ctrl+K / Cmd+K)
- Automated screenshot generation via GitHub Actions
- 1000+ tests with comprehensive coverage
