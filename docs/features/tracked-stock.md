# Serial and batch records and stock

A product's stock and its serial or batch records are kept separately. The
records are the serial numbers (each available serial is one unit) or the
batches (their quantities add up) on the product page. Some ways of booking
stock add units without records:

- creating a `serial` or `batch` product with opening stock (the product form,
  the CSV import, the REST API, GraphQL and MCP);
- receiving a purchase order.

Adding a serial or a batch on the product page does not change stock, so it
fills in the records for units already on hand. Work orders and inter-company
transfers book stock and records together.

Units with no record are allowed. The product form and the CSV import warn
when a new tracked product starts with them, and the product page shows how
many units have no serial or batch record. With
`INVENTORY_STRICT_TRACKED_STOCK=true`, orders cannot use units that have no
record.

## Reconciling stock with the records

`php artisan inventory:reconcile-tracked-stock` lists the batch- and
serial-tracked products whose stock differs from their records. It changes
nothing.

- `--fix` corrects stock through audited recount adjustments, but only raises
  it: a product whose records show more units than its stock is booked up to
  the record count.
- A product with more stock than records is left as it is, and the command
  prints a line such as `CAM-1 (Camera): would lower stock from 10 to 0. Pass
  --allow-decrease to lower it.` Those units are usually real stock with no
  records yet, such as opening stock.
- `--fix --allow-decrease` also lowers stock to the record count.
- `--org=<id>` limits the run to one organization, and `--user=<id>` sets who
  the adjustments are attributed to (the organization's first user by
  default).

## Batch numbers

A batch number names one lot of one product. A product cannot have two
batches with the same number: adding one on the product page or through
`POST /api/v1/products/{id}/batches` is refused with a validation error.
Another product may use the same number, so a supplier lot code can appear on
several products, and an inter-company transfer keeps the source lot number on
the destination product.

When no number is entered, one is generated: `BATCH-YYYYMMDD-0001`, then
`-0002` and so on through the day for the whole organization. Past `-9999` the
counter carries on to `-10000`. Work orders that produce a batch-tracked
product generate a number the same way when none is given.

The database enforces this with a unique index on (organization, product,
batch number). An install that already had duplicate numbers on a product
when it upgraded to 3.2.2 keeps working: the upgrade skips the index, renames
nothing, and writes a warning to the log that lists each duplicate
(organization, product and batch number). New duplicates are still refused.
To add the index:

1. Rename the duplicate batches so each number is used once per product.
2. Run `php artisan inventoros:batches:ensure-unique-index`.

The command lists any duplicates that remain and exits with an error until
there are none. Then it adds the index. Running it again when the index
exists changes nothing.
