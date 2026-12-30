# Inventoros: an open-source alternative to ShipHero

ShipHero prices its warehouse management system by yearly shipment and order volume, and its Core plan starts at $15,000 a year with 15,000 direct-to-consumer shipments included. Inventoros is free, open-source inventory and warehouse software that you install on your own server. We make Inventoros; every ShipHero fact below comes from ShipHero's own pages, listed under Sources.

## Who ShipHero is for

ShipHero sells two versions of its WMS, one for brands that run their own warehouse and one for third-party logistics (3PL) warehouses that ship for clients. Its pricing is built around shipment volume, store connections and warehouse hardware such as pick-to-light carts and pack stations, which suits operations shipping thousands of e-commerce orders a month.

## Side by side

| | Inventoros | ShipHero |
|---|---|---|
| Hosting | Your own server (Docker, a one-command Linux installer, Composer or cPanel). Managed hosting is offered by Artifact Brands. | Platform run by ShipHero. No self-hosted version is listed. |
| Pricing model | Free under AGPL-3.0, with no user, item or warehouse limits. You pay for the server. | Annual plan set by shipment and order volume. Core starts at $15,000 a year; Growth and Enterprise are quoted. Onboarding is a one-time fee. |
| Users, SKUs, warehouses | Unlimited | Unlimited on all plans |
| Multi-warehouse | Warehouses down to aisle, shelf and bin, transfers between sites, staff limited to their warehouses | Stock per warehouse, with transfers between buildings |
| Barcode scanning | Browser scan station for receiving, moving, adjusting, picking, verifying and counting, with a USB scanner or phone camera. No native mobile app. | Mobile app for receiving, picking and packing by scan, with GS1 barcode support |
| Serial and lot tracking | Lots with expiry dates and serial numbers, captured at pick | Lot and expiration tracking with first-expired, first-out picking; serial numbers recorded at packing |
| Purchase orders | Emailed to suppliers, received into a chosen bin; reorder points draft them | Receiving against purchase orders, on mobile |
| Orders and fulfilment | Sales orders with payments and invoices, pick lists, packing slips, partial shipments, EasyPost labels | Direct-to-consumer and wholesale orders; wave picking and path optimisation are an add-on below Enterprise |
| Returns | Returns and exchanges (RMA) that put stock back | RMA records linked to the order; only units marked for restock go back on hand |
| 3PL work | One organization per client, each with its own stock, warehouses and B2B customer portal. No client billing. | Automated billing per client activity and a white-label client portal |
| Integrations | Free plugins for Shopify, WooCommerce, Amazon, ShipStation, Slack and Microsoft Teams; EasyPost built in | Shopify, Magento 2, BigCommerce, Walmart, eBay, TikTok Shop, NetSuite, Brightpearl, QuickBooks Online, Loop Returns and carriers including UPS, USPS, FedEx and DHL; 10 store connections included |
| API | REST and GraphQL APIs, signed webhooks and an MCP server | API on all plans; Enterprise gets more API capacity |
| Open source | Yes, AGPL-3.0 | No |

## Where ShipHero is stronger

- High-volume e-commerce warehouses. ShipHero's plans, add-ons and hardware are built for shipping large order volumes, with pick-to-light carts, pack stations and wave picking.
- 3PL billing. ShipHero tracks billable work and invoices each client automatically. Inventoros keeps clients apart as separate organizations but does not bill them.
- A native mobile app for warehouse staff.
- More integrations out of the box, including NetSuite, Brightpearl, QuickBooks Online and marketplaces such as Walmart and TikTok Shop. Inventoros has no accounting integration.
- Someone else runs it. ShipHero handles the servers, updates and onboarding.

## Where Inventoros fits better

- Your volume doesn't justify a five-figure yearly contract. Inventoros costs the same at 50 orders a month as at 50,000; what grows is the server.
- You sell wholesale or B2B as much as direct-to-consumer, and want invoices, payments, accounts-receivable aging and a customer portal in the same system as stock.
- You want the data in your own database, where you can query it, back it up and keep it after you stop paying anyone.
- You need to change how it works. The code is open, plugins can add pages and hooks, and the API covers products, orders, shipments, returns and transfers.
- You run a small 3PL and need separate stock per client more than automated billing.

## Moving from ShipHero

1. Export your products and open orders from ShipHero in whatever format it gives you.
2. In Inventoros, open **Workspace > Import / Export** and download the product template. Product rows need name, SKU, price and stock; optional columns cover supplier cost, tax rate and tracking type (none, batch or serial).
3. Import a few rows first. The import reports every error and warning by row number, so mapping mistakes show up before you load everything.
4. Bring order history across with the order import. Tick **Historical import** for orders that have already shipped, so they don't take stock a second time.
5. Count a sample of bins with a stock audit before you switch over.

Files can be CSV, XLSX or XLS, up to 10 MB. Details are in the [import and export guide](../features/import-export.md).

## Sources

ShipHero:
- Pricing: https://www.shiphero.com/pricing
- Inventory features: https://www.shiphero.com/software/inventory
- WMS for 3PLs: https://www.shiphero.com/warehouse-management-software-for-3pls
- Returns management: https://www.shiphero.com/software-features/returns-management
- Mobile app guide: https://software-help.shiphero.com/hc/en-us/articles/4419336206349-How-to-Use-the-ShipHero-Mobile-App
- GS1 barcode support: https://software-help.shiphero.com/hc/en-us/articles/38582412303629-Overview-GS1-Barcode-Support-in-ShipHero

Inventoros:
- [Feature overview](../feature-overview.md)
- [Scan station](../site/sections/scan-station.md) and [barcode scanning](../features/barcode-scanning.md)
- [Organizations and members](../site/sections/organizations.md) and [customer portal](../site/sections/customer-portal.md)
- [Shipping](../site/sections/shipping.md)
- [Import and export](../features/import-export.md)
- Plugins: https://github.com/Inventoros
- Pricing and managed hosting: https://inventoros.com/pricing

*Last checked: 2026-12-29. ShipHero prices are the published starting rates on that date.*
