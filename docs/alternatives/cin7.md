# Inventoros: an open-source alternative to Cin7

Cin7 Core costs $349 a month for five users and 6,000 sale orders a year, rising to $1,199 a month for 15 users and 120,000 orders. Inventoros is free, open-source inventory and warehouse software that you install on your own server, with no user or order limit. We make Inventoros; every Cin7 fact below comes from Cin7's own pages, listed under Sources.

## Who Cin7 is for

Cin7 sells cloud-based inventory software to product sellers working across several sales channels, with a long list of e-commerce, marketplace, accounting and EDI connections. It has two products: Cin7 Core, with published Standard, Pro and Advanced plans, and Cin7 Omni, a quoted product for larger companies.

## Side by side

| | Inventoros | Cin7 |
|---|---|---|
| Hosting | Your own server (Docker, a one-command Linux installer, Composer or cPanel). Managed hosting is offered by Artifact Brands. | Cloud-based. No self-hosted version is listed. |
| Pricing model | Free under AGPL-3.0, with no user, order or warehouse limits. You pay for the server. | Cin7 Core per month: Standard $349 (5 users, 6,000 sale orders a year, 2 integrations), Pro $599 (10 users, 24,000 orders, 4 integrations), Advanced $1,199 (15 users, 120,000 orders, 6 integrations). Extra users and orders are sold separately. Omni is quoted. |
| Multi-warehouse | Warehouses down to aisle, shelf and bin, transfers between sites, staff limited to their warehouses | Advanced warehouse management for multiple locations is an add-on on Pro and included on Advanced |
| Barcode scanning | Browser scan station for receiving, moving, adjusting, picking, verifying and counting, with a USB scanner or phone camera. No native mobile app. | Included on all plans |
| Serial and lot tracking | Lots with expiry dates and serial numbers | Serial numbers, batches and expiry dates on all plans |
| Purchase orders | Emailed to suppliers, received into a chosen bin; reorder points draft them | Included on all plans |
| Orders and fulfilment | Sales orders with payments and invoices, pick lists, packing slips, partial shipments, EasyPost labels | Sales orders across channels, with ShipStation, EasyPost and Starshipit among the shipping connections |
| Returns | Returns and exchanges (RMA) that put stock back | Credit notes with a separate restock step, and an RMA module |
| B2B portal | Included: customers see orders, shipments, payments, balance and invoices | Add-on on all plans |
| Point of sale | None | Add-on on all plans |
| Integrations | Free plugins for Shopify, WooCommerce, Amazon, ShipStation, Slack and Microsoft Teams; EasyPost built in | QuickBooks, Xero, Avalara, Shopify, Amazon, Walmart, BigCommerce, WooCommerce, eBay and others; accounting integrations on all plans; EDI through partners such as SPS Commerce |
| API | REST and GraphQL APIs, signed webhooks and an MCP server | Add-on on all plans |
| Open source | Yes, AGPL-3.0 | No |

## Where Cin7 is stronger

- Breadth of connections. Cin7 lists over 700 app partners, with accounting and tax integrations on every plan. Inventoros has no accounting integration.
- EDI with retailers and point of sale, both available as add-ons or through partners.
- Cin7 runs the servers and the updates, so nobody on your team has to.

## Where Inventoros fits better

- Order and user counts don't set the price. Cin7 Core plans cap sale orders a year and users; Inventoros has neither cap.
- The API, multiple warehouses and the B2B customer portal come with every install rather than as add-ons or higher plans.
- You want to self-host and own the database.
- You need to change how it works. The code is open, and plugins can add pages, menu items and hooks without a fork.
- Your sales go through one or two channels, such as Shopify or WooCommerce, and a large integration catalogue isn't worth the monthly cost.

## Moving from Cin7

1. Export your products and open sales from Cin7 in whatever format it gives you.
2. In Inventoros, open **Workspace > Import / Export** and download the product template. Product rows need name, SKU, price and stock; optional columns cover supplier cost, tax rate and tracking type (none, batch or serial).
3. Import a few rows first. The import reports every error and warning by row number.
4. Bring order history across with the order import. Tick **Historical import** for orders that have already shipped, so they don't take stock a second time. Customers are matched by email or created from the order rows.
5. If you sell on Shopify, WooCommerce or Amazon, install the free plugin for that channel, then count a sample of locations with a stock audit before you switch over.

Files can be CSV, XLSX or XLS, up to 10 MB. Details are in the [import and export guide](../features/import-export.md).

## Sources

Cin7:
- Pricing: https://www.cin7.com/pricing/
- Home page: https://www.cin7.com/
- Integrations: https://www.cin7.com/integrations/
- Customer credit notes and refunds: https://help.core.cin7.com/hc/en-us/articles/9034480981007-Customer-Credit-Notes-and-Refunds

Inventoros:
- [Feature overview](../feature-overview.md)
- [Scan station](../site/sections/scan-station.md) and [tracked stock](../features/tracked-stock.md)
- [Customer portal](../site/sections/customer-portal.md)
- [Plugin development](../PLUGIN_DEVELOPMENT.md)
- [Import and export](../features/import-export.md)
- Plugins: https://github.com/Inventoros
- Pricing and managed hosting: https://inventoros.com/pricing

*Last checked: 2026-12-29. Cin7 prices are the monthly prices for new customers in USD, excluding tax, published on that date.*
