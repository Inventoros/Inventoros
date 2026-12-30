# Inventoros: an open-source alternative to Zoho Inventory

Zoho Inventory's free plan covers 50 orders a month, one user and one location, and each paid plan raises those three limits. Inventoros is free, open-source inventory and warehouse software that you install on your own server, with none of those limits. We make Inventoros; every Zoho fact below comes from Zoho's own pages, listed under Sources.

## Who Zoho Inventory is for

Zoho Inventory is an online inventory app for businesses selling through marketplaces such as Amazon, Etsy and eBay or a Shopify store, and it connects to Zoho Books for accounting. The Plus plan adds an online store builder. Plans are priced per organization, from a free plan through Standard, Premium, Plus and Enterprise.

## Side by side

| | Inventoros | Zoho Inventory |
|---|---|---|
| Hosting | Your own server (Docker, a one-command Linux installer, Composer or cPanel). Managed hosting is offered by Artifact Brands. | Run by Zoho, with web and mobile apps. No self-hosted version is listed. |
| Pricing model | Free under AGPL-3.0, with no user, order or warehouse limits. You pay for the server. | Per organization per month, billed annually. Each plan caps orders a month, users and locations. Extra users, orders and locations are sold as add-ons. |
| Multi-warehouse | Warehouses down to aisle, shelf and bin, transfers between sites, staff limited to their warehouses | Multiple locations with transfers between warehouses; the number of locations and bins depends on the plan |
| Barcode scanning | Browser scan station for receiving, moving, adjusting, picking, verifying and counting, with a USB scanner or phone camera. No native mobile app. | Barcode scanning to fill in item details; barcode generation listed from Premium |
| Serial and lot tracking | Lots with expiry dates and serial numbers on every install | Serial number and batch tracking listed from Premium |
| Purchase orders | Emailed to suppliers, received into a chosen bin; reorder points draft them | Purchase orders and bills |
| Orders and fulfilment | Sales orders with payments and invoices, pick lists, packing slips, partial shipments, EasyPost labels | Sales orders with shipping through carriers such as UPS and FedEx |
| Returns | Returns and exchanges (RMA) that put stock back | Sales returns with refunds or credits |
| Customer portal | Included | Listed from Standard; a vendor portal is listed from Premium |
| Integrations | Free plugins for Shopify, WooCommerce, Amazon, ShipStation, Slack and Microsoft Teams; EasyPost built in | Amazon, Shopify, Etsy and eBay; Zoho Books for accounting |
| API | REST and GraphQL APIs, signed webhooks and an MCP server | Developer APIs |
| Open source | Yes, AGPL-3.0 | No |

## Where Zoho Inventory is stronger

- A free hosted plan. For a business with a few dozen orders a month and one person, Zoho's free plan costs nothing and needs no server.
- Accounting. Zoho Inventory works with Zoho Books. Inventoros has no accounting integration.
- Marketplaces such as Etsy and eBay, which Inventoros has no plugin for.
- Mobile apps, and no servers or updates to look after.

## Where Inventoros fits better

- Growth doesn't move you up a plan. Zoho's plans cap orders a month, users and locations; Inventoros has no caps.
- Serial numbers, lots and barcode printing come with every install.
- Warehouses go down to aisle, shelf and bin, with a scan station for receiving, picking and counting.
- You want the data in your own database, with REST, GraphQL and webhooks to connect your own tools.
- You need to change how it works. The code is open and plugins can add pages and hooks.

## Moving from Zoho Inventory

1. Export your items and open sales orders from Zoho Inventory in whatever format it gives you.
2. In Inventoros, open **Workspace > Import / Export** and download the product template. Product rows need name, SKU, price and stock; optional columns cover supplier cost, tax rate and tracking type (none, batch or serial).
3. Import a few rows first. The import reports every error and warning by row number.
4. Bring order history across with the order import. Tick **Historical import** for orders that have already shipped, so they don't take stock a second time. Customers are matched by email or created from the order rows.
5. Count a sample of locations with a stock audit before you switch over.

Files can be CSV, XLSX or XLS, up to 10 MB. Details are in the [import and export guide](../features/import-export.md).

## Sources

Zoho Inventory:
- Pricing: https://www.zoho.com/inventory/pricing/ (the page showed the Canadian edition, in Canadian dollars, so prices are left out here; plan limits may differ by region)
- Features: https://www.zoho.com/inventory/features/

Inventoros:
- [Feature overview](../feature-overview.md)
- [Warehouses](../features/warehouses.md) and [scan station](../site/sections/scan-station.md)
- [Customer portal](../site/sections/customer-portal.md)
- [Import and export](../features/import-export.md)
- Plugins: https://github.com/Inventoros
- Pricing and managed hosting: https://inventoros.com/pricing

*Last checked: 2026-12-29.*
