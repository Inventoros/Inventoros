# Inventoros: an open-source alternative to Katana

Katana's free plan stops at 30 SKUs, and its paid plan, Katana Advantage, has no fixed price: it is quoted as one annual contract. Inventoros is free, open-source inventory and warehouse software that you install on your own server, with no SKU limit. We make Inventoros; every Katana fact below comes from Katana's own pages, listed under Sources.

## Who Katana is for

Katana is cloud inventory software for product businesses, and manufacturing is at its centre: it ties production to stock, with routings, planning, forecasting and replenishment, and a shop floor app that shows operators their next task and logs time. It also handles wholesale and B2B orders and warehouse work by scanning.

## Side by side

| | Inventoros | Katana |
|---|---|---|
| Hosting | Your own server (Docker, a one-command Linux installer, Composer or cPanel). Managed hosting is offered by Artifact Brands. | Cloud. No self-hosted version is listed. |
| Pricing model | Free under AGPL-3.0, with no user, item or warehouse limits. You pay for the server. | Free plan up to 30 SKUs. Katana Advantage is quoted to each customer as one annual contract. Users are unlimited on both. |
| Manufacturing | Bills of materials and work orders that consume components and add finished goods, including partial production | Manufacturing management with routings, planning and forecasting, and a shop floor app (the app is part of Advantage) |
| Multi-warehouse | Warehouses down to aisle, shelf and bin, transfers between sites, staff limited to their warehouses | Multiple locations, with bin locations in warehouse management |
| Barcode scanning | Browser scan station for receiving, moving, adjusting, picking, verifying and counting, with a USB scanner or phone camera. No native mobile app. | Pick, pack, receive and count by scanning, on both plans |
| Serial and lot tracking | Lots with expiry dates and serial numbers | Batch and serial number traceability on both plans |
| Purchase orders | Emailed to suppliers, received into a chosen bin; reorder points draft them | Purchase orders on both plans |
| Orders and fulfilment | Sales orders with payments and invoices, pick lists, packing slips, partial shipments, EasyPost labels | Wholesale and B2B orders with partial shipments and backorders; pick and pack |
| Returns | Returns and exchanges (RMA) that put stock back | Returns on sales orders, restocked as a separate step |
| Integrations | Free plugins for Shopify, WooCommerce, Amazon, ShipStation, Slack and Microsoft Teams; EasyPost built in | Xero, QuickBooks, Shopify, WooCommerce, BigCommerce, Amazon, eBay, TikTok, ShipStation, Shippo, Salesforce, HubSpot, Zapier and others. Shopify is the only e-commerce integration on the free plan. |
| API | REST and GraphQL APIs, signed webhooks and an MCP server | Open API on both plans; an MCP server on Advantage |
| Open source | Yes, AGPL-3.0 | No |

## Where Katana is stronger

- Manufacturing. Routings, planning, forecasting and a shop floor app go well beyond Inventoros, which has bills of materials and work orders but no production scheduling or shop floor screens.
- Accounting with Xero and QuickBooks. Inventoros has no accounting integration.
- More integrations, including CRMs and Zapier.
- Katana runs the servers, so there's nothing to install or update.

## Where Inventoros fits better

- You resell or distribute more than you make, and need a warehouse system more than a production planner.
- Your catalogue is past 30 SKUs and you'd rather not negotiate a contract. Inventoros has no SKU limit and no price to quote.
- You sell B2B on account and want payments, invoices, accounts-receivable aging and a customer portal in the same system as stock.
- You want to own the database and the code, and change how it works with plugins.

## Moving from Katana

1. Export your products, materials and open sales orders from Katana in whatever format it gives you.
2. In Inventoros, open **Workspace > Import / Export** and download the product template. Product rows need name, SKU, price and stock; optional columns cover supplier cost, tax rate and tracking type (none, batch or serial).
3. Import a few rows first. The import reports every error and warning by row number.
4. Set up assemblies and their bills of materials for the products you build, then create work orders for production.
5. Bring order history across with the order import. Tick **Historical import** for orders that have already shipped, so they don't take stock a second time.
6. Count a sample of locations with a stock audit before you switch over.

Files can be CSV, XLSX or XLS, up to 10 MB. Details are in the [import and export guide](../features/import-export.md) and the [work orders guide](../site/sections/work-orders.md).

## Sources

Katana:
- Pricing: https://katanamrp.com/pricing/
- Home page: https://katanamrp.com/
- Integrations: https://katanamrp.com/integrations/
- Returns overview: https://support.katanamrp.com/en/articles/11094886-returns-overview

Inventoros:
- [Feature overview](../feature-overview.md)
- [Work orders](../site/sections/work-orders.md)
- [Scan station](../site/sections/scan-station.md) and [tracked stock](../features/tracked-stock.md)
- [Customer portal](../site/sections/customer-portal.md)
- [Import and export](../features/import-export.md)
- Plugins: https://github.com/Inventoros
- Pricing and managed hosting: https://inventoros.com/pricing

*Last checked: 2026-12-29.*
