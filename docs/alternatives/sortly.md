# Inventoros: an open-source alternative to Sortly

Sortly's plans are capped by items and users: 100 items and one user on the free plan, then 500 and two, 2,000 and five, and 5,000 and eight on the paid plans. Inventoros is free, open-source inventory and warehouse software that you install on your own server, with no item or user caps. We make Inventoros; every Sortly fact below comes from Sortly's own pages, listed under Sources.

## Who Sortly is for

Sortly is a web and mobile app for tracking physical items, supplies and assets across job sites, trucks and warehouses. Its listed industries include construction, medical, electrical, field service and property management. Items are organised in nested folders, and the app keeps working offline and syncs when it reconnects.

## Side by side

| | Inventoros | Sortly |
|---|---|---|
| Hosting | Your own server (Docker, a one-command Linux installer, Composer or cPanel). Managed hosting is offered by Artifact Brands. | Run by Sortly, with iOS and Android apps. No self-hosted version is listed. |
| Pricing model | Free under AGPL-3.0, with no item, user or warehouse limits. You pay for the server. | Free (100 items, 1 user), Advanced $49 a month (500 items, 2 users), Ultra $149 (2,000 items, 5 users), Premium $299 (5,000 items, 8 users), Enterprise quoted (10,000+ items, 12+ users). Yearly billing is discounted, with a larger discount in the first year. |
| Organising stock | Products with variants and categories, in warehouses down to aisle, shelf and bin | Nested folders, tags and custom fields (1 to 20 custom fields by plan, unlimited on Enterprise) |
| Barcode scanning | Browser scan station for receiving, moving, adjusting, picking, verifying and counting, with a USB scanner or phone camera. No native mobile app. | In-app barcode and QR scanning; QR label creation from Advanced, barcode labels from Ultra |
| Purchase orders | Emailed to suppliers, received into a chosen bin; reorder points draft them | From Ultra |
| Alerts | Low-stock alerts from minimum levels, and email notifications | Low-stock and date-based alerts |
| Integrations | Free plugins for Shopify, WooCommerce, Amazon, ShipStation, Slack and Microsoft Teams; EasyPost built in | QuickBooks Online from Premium; Slack and single sign-on listed among integrations |
| API and webhooks | REST and GraphQL APIs, signed webhooks and an MCP server on every install | Enterprise only |
| Open source | Yes, AGPL-3.0 | No |

## Where Sortly is stronger

- Nobody has to run a server. Sign up and start counting.
- The work happens on a phone in a van or on a job site. Sortly has native apps that work offline; Inventoros runs in a phone's browser and needs a connection to the server for most work (stock audit counts can be entered offline in an open tab and sent later).
- Asset and supply tracking, where items move between people and places and there is no stream of sales orders.
- Small catalogues. Under 100 items and one user, Sortly's free plan costs nothing.
- QuickBooks Online, on Premium and above. Inventoros has no accounting integration.

## Where Inventoros fits better

- You've hit an item or user cap. Inventoros has neither.
- You need more than a list: sales orders, purchase orders, receiving into bins, returns, shipments and several warehouses with transfers.
- You track lots with expiry dates and serial numbers, and want them on every install.
- You want an API or webhooks without an enterprise quote.
- You want to own the database and the code.

## Moving from Sortly

1. Export your items from Sortly in whatever format it gives you.
2. In Inventoros, open **Workspace > Import / Export** and download the product template. Map Sortly's columns to it: name, SKU, price and stock are required, and folders usually become categories or locations.
3. Clean up duplicate SKUs and blank values before importing. Products are matched by SKU.
4. Import a few rows first. The import reports every error and warning by row number.
5. Count a sample of items with a stock audit before you switch over, and keep the Sortly export until a full count matches.

Files can be CSV, XLSX or XLS, up to 10 MB. Details are in the [import and export guide](../features/import-export.md).

## Sources

Sortly:
- Pricing: https://www.sortly.com/pricing/
- Home page: https://www.sortly.com/

Inventoros:
- [Feature overview](../feature-overview.md)
- [Warehouses](../features/warehouses.md) and [scan station](../site/sections/scan-station.md)
- [Email notifications](../features/email-notifications.md)
- [Import and export](../features/import-export.md)
- Plugins: https://github.com/Inventoros
- Pricing and managed hosting: https://inventoros.com/pricing

*Last checked: 2026-12-29. Sortly prices are the USD monthly list prices published on that date.*
