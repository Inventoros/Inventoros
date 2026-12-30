The scan station is one screen for a handheld or keyboard-wedge scanner. Receiving, moving, adjusting, picking, verifying and counting are all done by scan, without a mouse. Open it from **Stock > Scan station**, or go to `/scan`. The page needs `view_products`.

The scan field keeps focus, so a scanner can type a code and press Enter at any time. The **Camera** button scans with the device camera instead. Choose a workflow by scanning its mode barcode, such as `CMD:MODE:PICK`, or by typing its number in the menu and pressing Enter.

## Workflows and permissions

The workflows have no permissions of their own (the station's only one is `verify_without_serial`, below). Resolving a scan needs `view_products`, and each workflow needs the core permissions that guard the same change on the other screens. The menu shows only the workflows you may run, and the server checks again on every request.

| Workflow | What it does | Permissions |
|---|---|---|
| Identify | Shows a product, variant, batch or serial with its stock per location | `view_products` |
| Locate | Shows what is stored in a location | `view_products` |
| Receive | Receives against a purchase order | `receive_purchase_orders` |
| Receive | Receives without a purchase order into a scanned location | `manage_stock` |
| Move | Moves stock from one location to another | `transfer_stock` |
| Adjust | Adds or removes stock with a reason | `manage_stock` |
| Pick | Picks an order, then hands the picked units to a new shipment | `view_orders` and `create_shipments` |
| Verify | Checks an order by scan | `view_orders` |
| Verify | Checks a shipment by scan | `view_orders` and `view_shipments` |
| Count | Records counts into a stock audit that is in progress | `manage_stock_audits` |

Every change goes through the same core service as the other screens, so approvals, warehouse access, the stock ledger and plugin hooks apply as usual. A blind receipt or an adjustment can be held for approval, and so can a move. Approving a held move also completes it, since the goods have already moved; if it cannot be completed then, the approval is refused with the reason and the move keeps waiting. When the organization sets stock transfer approvals to **Review after the move**, a station move is booked at once instead and raised for review; only station moves work this way, and adjustments, blind receipts and transfers made anywhere else still wait for approval first. Approving a review acknowledges the move. Rejecting it moves the goods back with a second transfer, booked as the approver and never held for approval; if the goods have left the destination bin, or the approver has no access to its warehouse, the rejection is refused with the reason and the review stays open. A move already undone at the station cannot be rejected either, since its goods are back; acknowledge it. Nothing is cancelled or deleted. On **Pending approvals** a review carries a *Review* badge and offers **Acknowledge** and **Reject and reverse**, and the transfer page links to the reversing transfer. Variants keep their own stock in each bin: scan the variant's barcode and the station moves, adjusts or receives that variant, in the bins scanned, under the same warehouse rules. Picking and verifying never change stock. When a pick is finished, the station creates a pending manual shipment with the picked units; pack, label and ship it from the order.

## Keys and command barcodes

- **Enter** or `CMD:CONFIRM` confirms the pending scan. **Esc** or `CMD:CANCEL` drops it, never the session. To discard an open pick, verify or count session, scan `CMD:ABANDON` twice.
- **F8** or `CMD:UNDO` undoes the last scan of the session, where that is safe.
- **F9** or `CMD:DONE` finishes the session. `CMD:HOME` goes back to the workflow menu.
- Type `x12` or `*12`, or scan `CMD:QTY:12`, to set the quantity. When adjusting, `+5` and `-3` set the quantity and direction, and `CMD:ADD` and `CMD:REMOVE` set the direction.
- `CMD:REASON:DAMAGE` sets the adjustment type. The types are `MANUAL`, `RECOUNT`, `DAMAGE`, `LOSS`, `RETURN` and `CORRECTION`.
- `CMD:RECOUNT` starts the next counted line again from zero.
- `CMD:UNREADABLE`, right after Verify asks for a serial, verifies that unit without it (needs `verify_without_serial`). Print the command sheet again if yours does not have it.

**Command barcodes** (`/scan/commands`) prints every command as a barcode to keep at the station.

Each scan carries its own id, so a code the scanner sends twice, or a request the network retries, is applied once.

## Undo

Only the person who scanned, or an admin, can undo a scan. An adjustment is reversed with a correction adjustment, which goes through approval like any other. A move is moved back, or cancelled if it is still waiting for approval. A pick or verify scan is taken off the session. A count goes back to the previous count; the first count of a line cannot be undone, so recount it instead. Receipts against a purchase order, and changes still waiting for approval, cannot be undone at the station. F8 always acts on the newest scan and says why when it cannot undo it. When the reversal itself needs approval, the scan shows "undo pending" until it is decided; if it is rejected, you can undo the scan again.

## Picking serials and lots

On an order line for a serial-tracked product, each unit is picked by scanning its serial, one at a time. On a line for a batch-tracked product, scan the batch number and set the quantity. You can scan the product first, or scan the serial or batch number on its own. Variant and kit lines hold no serials or batches in core and pick as before.

Nothing changes in core while you pick. The station records the units on the session, and the changes apply only when the pick is finished. Undoing a scan or abandoning the session leaves core unchanged.

When the pick is finished, every scanned unit is checked again and written to its order line:

- A serial or batch that core already assigned to the line is confirmed, and nothing changes.
- A different free serial replaces one the line holds, and the replaced serial goes back to available.
- Units of a different batch move onto the line, and the line's other batches get the same number back: batches with no expiry date first, then the latest expiry.
- A line holding fewer units than it fulfilled is filled from the scanned unit.

A plain confirm needs no extra permission. Swapping in, assigning or moving a serial or lot needs `edit_products`. A warehouse-restricted user also needs access to the product's home location and every location holding it. Otherwise the scan is refused. When core has assigned units to the line, the refusal names them so you can scan one of those. On a line partly shipped by a shipment made outside the station, serials cannot be swapped and batch units cannot be moved, because core cannot tell which units left in that shipment.

A scanned serial must be available and not held by a reservation. A scanned batch must not be expired and must have enough free units, except that a batch the line already holds enough of is confirmed even if it has expired. A line holds serials and batch units only for the quantity it fulfilled, less units that received returns restocked, so a restocked return does not reopen room on the line, and backordered units never get a serial or lot.

The same serial cannot be picked in two open sessions for the same order. If any unit fails the final check, nothing is written, no shipment is created, and the station lists the units to undo and scan again.

Verify asks for the serial too. On a line of the order or shipment for a serial-tracked product, scanning the product's own barcode is refused with "Scan the serial number of ...". To accept the plain barcode for a product, set **Serial scan at Verify** to Optional on the product (shown when its tracking is serial numbers). Variant lines, and products that are not on the document, are verified by barcode as before.

A serial scanned at Verify that the order does not hold, but that is free (available, not reserved, not held by an open pick), is shown as "Not allocated, can be recorded". **Done** changes nothing. **Record scanned serials**, next to it, finishes the session and first writes each free serial to its order line, in place of a serial the line holds that was not scanned; a serial scanned in the session is never replaced. It needs `edit_products` and access to every warehouse holding the product, and it is refused on a shipment a station pick created, on a line partly shipped outside the station, and, where it would replace an assigned serial, on a line not every unit of which was scanned by its serial (an assigned serial that was not scanned, or one verified as Unreadable or by its plain barcode, may still be in the box). Serials refused for those reasons stay mismatches with the reason shown, and the others are still recorded. If a serial fails the final check under lock, nothing is written and the station lists why. Turn it on or off under **Settings > Organization > Scan station**: it is off for organizations that existed before 3.2.6.

If a unit's serial label cannot be read, a user with `verify_without_serial` (Administrators and Managers have it) can press **Unreadable** or scan `CMD:UNREADABLE` right after the refusal. The unit is verified without its serial, and the activity log records who did it, in which session and for which product. Undoing that scan adds a second entry saying who undid it; the first one stays as it was. Others are refused with "You may not verify without the serial." When the session is done, its summary lists how many units of each line were verified without their serial.

If the serial of such a unit turns up after the session is finished, a user with `verify_without_serial` and `edit_products` can record it from **History**: **Record serial** on that scan. A serial the line already holds is confirmed. Another free serial is recorded on the line by the rules of Record scanned serials, so a swap is refused while another unit of the same line is still without its serial. It is also refused on a cancelled order or shipment and on a line with a return. The activity log gets a `serial_unreadable_resolved` entry that points at the original one, and the session summary no longer counts the unit.

## Lookups outside the station

The REST endpoint `GET /api/v1/barcode/{code}` and the MCP tool `lookup_barcode` resolve codes the same way as the in-app scanner. They now also find batch and serial numbers and return the product with `batch` or `serial` filled in. They never match document numbers. A code that matched a product before still matches the same product.

Core does not parse GS1 itself. A plugin can parse labels such as GS1-128 with the `scan_lookup.parse` filter. It receives `$parsedOrNull`, `$code` and `$organizationId`, and runs only when nothing else matched, so it never changes what an existing code means. It returns an array with `gtin` and, optionally, `lot`, `serial`, `expiry` (`Y-m-d`) and `quantity`. `gtin` is required for a match: core looks it up as a product or variant code. `lot` and `serial` are read only together with it, within that product. Core does not use `expiry` or `quantity`; the station passes the whole array through as `parsed`. Filters are explained in [Plugin Development](plugins).

## History and cleanup

**History** (`/scan/history`) shows the latest 200 scans: an admin sees everyone's, and other users see their own. An admin also sees open sessions and can cancel one that someone left open, which frees the units an open pick session holds. Cancelling only closes the session.

The scheduler runs `scan:prune-history` daily at 04:20. It deletes scans and finished or cancelled sessions older than 180 days; set `SCAN_HISTORY_DAYS` in `.env` to keep a different number of days (the scheduled run and a run without `--days` both use it), or pass `--days` when running it by hand. Open sessions are always kept, and so is a finished pick whose order has not shipped yet, or is marked shipped while its shipment has not left the warehouse. The adjustments, transfers, shipments and counts the scans made are never deleted.
