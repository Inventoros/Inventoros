# Inventoros: an open-source alternative to inFlow

inFlow Inventory costs $99 to $699 a month, billed annually, for two to 20 team members, with lot numbers, serial numbers and the API sold as add-ons on the lower plans. Inventoros is free, open-source inventory and warehouse software that you install on your own server, with all of those included. We make Inventoros; every inFlow fact below comes from inFlow's own pages, listed under Sources.

## Who inFlow is for

inFlow says it serves businesses from solo entrepreneurs to teams of 50, and it has use-case pages for wholesale and warehouse work. It sells three products: inFlow Inventory (Lite, Core, Pro and Max plans), inFlow Manufacturing, which adds bills of materials and manufacture orders, and inFlow Stockroom, a scan-in, scan-out app. inFlow runs in the cloud. Its older Windows product, inFlow On-Premise, stopped development in 2018 and reached end of support on July 31, 2024.

## Side by side

| | Inventoros | inFlow |
|---|---|---|
| Hosting | Your own server (Docker, a one-command Linux installer, Composer or cPanel). Managed hosting is offered by Artifact Brands. | Cloud, stored on Microsoft Azure. The on-premise edition is no longer sold or supported. |
| Pricing model | Free under AGPL-3.0, with no user, item or warehouse limits. You pay for the server. | inFlow Inventory per month, billed annually: Lite $99 (2 team members, 1 location), Core $299 (5, 5 locations), Pro $499 (10, unlimited locations), Max $699 (20, unlimited). Extra team members are $29 each a month. Products, sales and purchases are unlimited. |
| Multi-warehouse | Warehouses down to aisle, shelf and bin, transfers between sites, staff limited to their warehouses | Locations and sublocations with stock transfers and access by location, within the plan's location limit |
| Barcode scanning | Browser scan station for receiving, moving, adjusting, picking, verifying and counting, with a USB scanner or phone camera. No native mobile app. | Android and iOS apps with barcode scanning; inFlow also sells a rugged scanner phone |
| Serial and lot tracking | Lots with expiry dates and serial numbers on every install | Add-ons at $39 a month each, included on Max |
| Purchase orders | Emailed to suppliers, received into a chosen bin; reorder points draft them; optional approval thresholds | Purchase orders, one-click reordering and purchase approvals |
| Orders and fulfilment | Sales orders with payments and invoices, pick lists, packing slips, partial shipments, EasyPost labels | Pick, pack and ship with pick lists and mailing labels |
| Returns | Returns and exchanges (RMA) that put stock back | Returns in fulfilment and receiving |
| B2B portal | Included: customers see orders, shipments, payments, balance and invoices | Showroom B2B portal, a $39 add-on, included on Pro and Max |
| Integrations | Free plugins for Shopify, WooCommerce, Amazon, ShipStation, Slack and Microsoft Teams; EasyPost built in | Over 95 integrations on every plan, including QuickBooks Online, Xero, Shopify, Amazon, WooCommerce, ShipStation and carriers through EasyPost |
| API | REST and GraphQL APIs, signed webhooks and an MCP server | API and MCP, a $49 add-on on Lite and Core, included on Pro and Max |
| Open source | Yes, AGPL-3.0 | No |

## Where inFlow is stronger

- Accounting and store connections. inFlow connects to QuickBooks Online and Xero and a long list of e-commerce platforms on every plan. Inventoros has no accounting integration.
- Mobile apps for Android and iOS, plus scanning hardware sold by inFlow.
- Manufacturing as a separate product line, for shops that build to order.
- inFlow runs the servers, so there's nothing to install, update or back up.

## Where Inventoros fits better

- Team size doesn't set the price. inFlow's plans include two to 20 team members, with more at $29 each a month; Inventoros has no seat limit.
- Lot numbers, serial numbers, the API and the B2B portal come with every install.
- Locations are unlimited from the start, down to aisle, shelf and bin.
- You want to run it on your own hardware. inFlow's on-premise edition is retired; Inventoros is built to be self-hosted.
- You need to change how it works. The code is open and plugins can add pages and hooks.

## Moving from inFlow

1. Export your products and open sales orders from inFlow in whatever format it gives you.
2. In Inventoros, open **Workspace > Import / Export** and download the product template. Product rows need name, SKU, price and stock; optional columns cover supplier cost, tax rate and tracking type (none, batch or serial).
3. Import a few rows first. The import reports every error and warning by row number.
4. Bring order history across with the order import. Tick **Historical import** for orders that have already shipped, so they don't take stock a second time. Customers are matched by email or created from the order rows.
5. Count a sample of locations with a stock audit before you switch over.

Files can be CSV, XLSX or XLS, up to 10 MB. Details are in the [import and export guide](../features/import-export.md).

## Sources

inFlow:
- Pricing: https://www.inflowinventory.com/pricing
- Features: https://www.inflowinventory.com/features
- Home page: https://www.inflowinventory.com/
- Integrations: https://www.inflowinventory.com/integrations
- inFlow On-Premise end of support: https://onpremise.inflowinventory.com/home/

Inventoros:
- [Feature overview](../feature-overview.md)
- [Warehouses](../features/warehouses.md) and [scan station](../site/sections/scan-station.md)
- [Customer portal](../site/sections/customer-portal.md)
- [Import and export](../features/import-export.md)
- Plugins: https://github.com/Inventoros
- Pricing and managed hosting: https://inventoros.com/pricing

*Last checked: 2026-12-29. inFlow prices are in USD per month on annual billing, as published on that date.*
