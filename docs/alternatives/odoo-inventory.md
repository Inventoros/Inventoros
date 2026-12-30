# Inventoros: an open-source alternative to Odoo Inventory

Odoo Inventory is one app in the Odoo business suite, and on Odoo's paid plans the price is set per user per month. Odoo also publishes an open-source Community edition. Inventoros is a separate open-source project that does inventory and warehouse work only, licensed AGPL-3.0, with no per-user pricing. We make Inventoros; every Odoo fact below comes from Odoo's own pages and its public code repository, listed under Sources.

## Who Odoo Inventory is for

Odoo suits companies that want one system for sales, purchasing, accounting, manufacturing and inventory, with the apps sharing one database. Odoo Inventory handles stock across several warehouses or companies, serial numbers, lots, cycle counts and automatic purchase orders, and it connects to Odoo's Sales, Purchase, Manufacturing and Accounting apps.

Odoo comes in two editions. Odoo Community is open source under the LGPLv3 and its code is public. Odoo Enterprise is licensed. Odoo's pricing page lists three plans: One App Free, Standard and Custom.

## Side by side

| | Inventoros | Odoo |
|---|---|---|
| Hosting | Your own server (Docker, a one-command Linux installer, Composer or cPanel). Managed hosting is offered by Artifact Brands. | Standard plan: Odoo Online, run by Odoo. Custom plan: also Odoo.sh or on-premise. Community edition: the code is public, so you can run it yourself. |
| Pricing model | Free under AGPL-3.0, with no user, item or warehouse limits. You pay for the server. | Enterprise plans are priced per user per month. One App Free covers one app with unlimited users on Odoo Online. Community is free to download. |
| Scope | Inventory, warehouses, purchasing, sales orders, shipping, returns and reports | A full business suite; inventory is one of many apps |
| Multi-warehouse | Warehouses down to aisle, shelf and bin, transfers between sites, staff limited to their warehouses | Multiple warehouses and multiple companies |
| Barcode scanning | Browser scan station for receiving, moving, adjusting, picking, verifying and counting, with a USB scanner or phone camera, in the open-source core | Barcode, QR and GS1 support. The Barcode app module is not in the public Community repository. |
| Serial and lot tracking | Lots with expiry dates and serial numbers | Serial numbers and lots |
| Purchase orders | Emailed to suppliers, received into a chosen bin; reorder points draft them | Proposed or triggered automatically by the Purchase app |
| Orders and fulfilment | Sales orders with payments and invoices, pick lists, packing slips, partial shipments, EasyPost labels | Through the Sales app; shipping labels through carrier integrations |
| Accounting | No accounting integration | Odoo Accounting, with automated inventory valuation |
| Integrations | Free plugins for Shopify, WooCommerce, Amazon, ShipStation, Slack and Microsoft Teams; EasyPost built in | Odoo's own apps, carrier integrations, and third-party modules on the Odoo Apps store |
| API | REST and GraphQL APIs, signed webhooks and an MCP server on every install | External API access is listed on the Custom plan, not on One App Free or Standard |
| Open source | Yes, AGPL-3.0 | Community edition yes, LGPLv3; Enterprise no |

## Where Odoo is stronger

- One system for the whole business. If you also want accounting, sales and manufacturing from the same vendor, Odoo covers them and Inventoros does not.
- Accounting and stock valuation in the same database.
- Third-party modules on the Odoo Apps store for needs the core apps don't cover.
- Hosted plans run by Odoo, for teams that don't want to run a server.

## Where Inventoros fits better

- You want inventory and warehouse software without adopting an ERP. Inventoros is one application with one purpose, and it fits next to whatever accounting software you already use.
- Users don't add cost. Odoo's paid plans are per user; Inventoros has no seat pricing.
- The scan station, warehouse bins, approvals, a B2B customer portal and the REST and GraphQL APIs are all in the open-source core.
- Setup is small. One command installs it on a Linux server, and every feature ships in that one install.
- Extending it is plain PHP: plugins use WordPress-style hooks and filters and can add pages without rebuilding the app.

## Moving from Odoo

1. Export your products and open sales orders from Odoo in whatever format it gives you.
2. In Inventoros, open **Workspace > Import / Export** and download the product template. Product rows need name, SKU, price and stock; optional columns cover supplier cost, tax rate and tracking type (none, batch or serial).
3. Import a few rows first. The import reports every error and warning by row number.
4. Bring order history across with the order import. Tick **Historical import** for orders that have already shipped, so they don't take stock a second time. Customers are matched by email or created from the order rows.
5. Count a sample of locations with a stock audit before you switch over.

Files can be CSV, XLSX or XLS, up to 10 MB. Details are in the [import and export guide](../features/import-export.md).

## Sources

Odoo:
- Pricing: https://www.odoo.com/pricing (the page showed Canadian dollars, so prices are left out here)
- Editions: https://www.odoo.com/page/editions
- Inventory app: https://www.odoo.com/app/inventory
- Community code and licence (LGPLv3): https://github.com/odoo/odoo and https://github.com/odoo/odoo/blob/20.0/LICENSE
- Community modules (branch 20.0): https://github.com/odoo/odoo/tree/20.0/addons
- Odoo Apps store: https://apps.odoo.com/

Inventoros:
- [Feature overview](../feature-overview.md)
- [Scan station](../site/sections/scan-station.md) and [warehouses](../features/warehouses.md)
- [Plugins](../site/sections/plugins.md) and [plugin development](../PLUGIN_DEVELOPMENT.md)
- [Linux installation](../site/sections/installation-linux.md)
- [Import and export](../features/import-export.md)
- Plugins: https://github.com/Inventoros
- Pricing and managed hosting: https://inventoros.com/pricing

*Last checked: 2026-12-29.*
