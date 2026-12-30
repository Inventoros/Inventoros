# Barcode scanning

Inventoros reads barcodes in two places. Most screens that take a product have a scan button and accept a keyboard-wedge scanner. The scan station is one screen built for a handheld scanner, where receiving, moving, adjusting, picking, verifying and counting are all done by scan.

Every lookup is scoped to the signed-in user's organization.

## What a code can match

Scan surfaces try a code in this order:

1. A product's own barcode or SKU.
2. A variant's barcode or SKU. The result names the variant.
3. A product barcode or SKU that differs from the code only in letter case. Exact matches in steps 1 and 2 come first.
4. A product link printed in a product QR code.
5. A location QR code (`LOC:<code>` or `LOC:#<id>`) or a plain location code.
6. A batch number. It matches only when the batch number belongs to exactly one product. At the station's pick and verify, it is matched among the order's products first, so two products can share a batch number.
7. A serial number.
8. At the scan station only: an order number, purchase order number, stock audit number, shipment tracking number or a shipment code (`SHP:<id>`). The REST, browser and MCP lookups never match documents.
9. The `scan_lookup.parse` filter, described below.

Batch numbers, serial numbers, documents and the parse filter are tried only when nothing before them matched, so a code that found a product before the scan station existed finds the same product now.

The station changes the order in one case. While it waits for a document (the first scan of a pick, verify or count, and every scan while receiving), it tries that document type first: an order for pick and verify, a stock audit for count, a purchase order for receive. A code that is both an order number and a SKU then opens the order. Every other code goes through the list above.

Document matches at the station depend on the user's permissions:

| Document | Matched for a user with |
|---|---|
| Purchase order | `receive_purchase_orders` or `view_purchase_orders` |
| Order | `view_orders` |
| Shipment | `view_shipments` |
| Stock audit | `manage_stock_audits` or `view_stock_audits` |

Orders, shipments and stock audits in a warehouse the user cannot access are skipped as well. A document the user may not see is never tried, so it cannot hide a product with the same code.

## Scanning on other screens

A scan button opens the camera scanner, which also has a manual entry field. Camera scanning needs the browser's camera permission. When the browser provides a built-in barcode reader that reads every symbology the app prints, the scanner uses it on the whole camera frame. Otherwise it decodes most of the view with the html5-qrcode library. The built-in reader looks for Code 128, Code 39, Code 93, Codabar, ITF, EAN-13, EAN-8, UPC-A, UPC-E, QR and Data Matrix codes, as far as the browser supports them; html5-qrcode reads every symbology it knows. Either way the scanner asks the camera for continuous autofocus when the camera offers it.

- **Product create and edit:** the scan button beside the barcode field puts the scanned or typed code in the field. Nothing is looked up, so it works for codes no product has yet.
- **Products:** the scan button, or `Ctrl+B` (`Cmd+B` on a Mac), opens the scanner. A product opens its page; a location opens the products stored there.
- **Stock adjustments, stock transfers, stock audits, purchase orders (create and receive) and new orders:** a scan fills in the matching product or line. Order creation, stock transfers and stock audits also accept a keyboard-wedge scanner without opening the scanner.

These screens look codes up at `GET /barcode/lookup?code=...` with the browser session. It needs `view_products`, as well as the permission for the screen itself.

## The scan station

Open **Stock > Scan station** (`/scan`). The page needs `view_products`. It is made for a handheld or keyboard-wedge scanner: the scan field keeps focus, and every step can be done with scans and keys alone. The **Camera** button scans with the device camera instead.

Choose a workflow by scanning its mode barcode (`CMD:MODE:PICK`, for example) or by typing its number in the menu and pressing Enter.

### Workflows and permissions

The workflows grant nothing of their own. Resolving a scan needs `view_products`, and each workflow needs the core permissions that guard the same change on the other screens. The one permission that only the station uses is `verify_without_serial` (see [Verifying](#verifying)):

| Workflow | What it does | Permissions |
|---|---|---|
| Identify | Shows a scanned product, variant, batch or serial with its stock per location, batches and variants | `view_products` |
| Locate | Shows what is stored in a scanned location | `view_products` |
| Receive | Receives against a purchase order | `receive_purchase_orders` |
| Receive | Receives without a purchase order (blind) into a scanned location | `manage_stock` |
| Move | Moves stock from one location to another | `transfer_stock` |
| Adjust | Adds or removes stock with a reason | `manage_stock` |
| Pick | Picks an order, then hands the picked units to a new shipment | `view_orders` and `create_shipments` |
| Verify | Checks an order by scan | `view_orders` |
| Verify | Checks a shipment by scan | `view_orders` and `view_shipments` |
| Count | Records counts into a stock audit that is in progress | `manage_stock_audits` |

The menu shows only the workflows the user may run, and the server checks the permissions again on every request. Warehouse restrictions apply as they do elsewhere:

- A restricted user cannot find or open an order, shipment or audit in a warehouse they cannot access, or an order or shipment with no warehouse (as core's pick lists and shipment API refuse them).
- The check runs again on every use of an open session: if a user loses access to the session's warehouse or audit, or the workflow's permission, the session can no longer be shown, scanned into or finished. It can still be cancelled from the tab that has it open, or by an admin from History.
- A location in such a warehouse answers like an unknown code, as it does in the REST and MCP lookups. The exception is the move workflow: core lets a user with `transfer_stock` send stock to any location, so there every location resolves. The location stock is taken from must still be in one of the user's warehouses.
- The warehouse rules of the adjustment and transfer screens apply to adjusting and moving.
- Identify lists only the bins the user can see. Stock in other warehouses' bins is shown as one "In other warehouses" total, and "Unassigned" is only stock that is in no bin. For a variant, both use the variant's own bins and stock.

Each change goes through the core service that owns it, so approvals, ledger rows, row locks and plugin hooks behave as they do on the other screens:

- **Receive** against a purchase order records a normal purchase order receipt. A blind receipt is a manual stock adjustment, held for approval when the approval rules say so.
- **Adjust** submits a stock adjustment, held for approval when the rules say so.
- **Move** creates and completes a stock transfer, or leaves it waiting for approval. The goods have already moved, so approving a held move completes the transfer, booked as the approver. If it cannot be completed then (the approver has no access to the source warehouse, or the source bin no longer holds the stock), the approval is refused with the reason and the transfer keeps waiting; reject it instead. The approver needs `approve_stock_transfers` and access to the source warehouse, not `transfer_stock`: the approval itself books the move. On **Pending approvals** such a move says that approving it books the transfer, and approval items carry `complete_on_approval: true` in the REST API, GraphQL and MCP. A transfer created on the stock transfer screen is still only approved, not completed.
- **Review after the move.** Under **Settings > Organization > Approvals**, stock transfer approvals can be set to *Review after the move (scan station moves only)* (`approvals.stock_transfers_mode = review_after`; the default is `before`). A station move is then completed at once, as the scanner, and raised for review in the same transaction: the transfer is `completed` with `approval_status` `pending` and `approval_kind` `review`, and the scan says it is waiting for review. Undo moves it back as usual, and that transfer is reviewed too. Adjustments, blind receipts, purchase orders, orders and transfers made on the stock transfer screen or through the API keep "approve before": their thresholds are a shrink and fraud control.
- **Deciding a review.** Approving a review acknowledges the move; nothing else changes. Rejecting it creates a second transfer from the destination back to the source with the same lines, completed as the approver in the same transaction and never held for approval, and the original transfer stays `completed`, becomes `rejected` and records the reversal in `reversal_transfer_id`. If the destination bin no longer holds the goods, or the approver has no access to the destination warehouse, the rejection is refused with the reason and the review stays pending, so a rejected move is never left standing; acknowledge it instead. A scan whose move was reversed this way cannot be undone again at the station. The other way round, a move undone at the station records its undo transfer on the reviewed transfer (`undo_transfer_id`), and rejecting that review is refused ("already undone at the scan station; acknowledge it instead") while the undo stands, so the goods are never moved back twice; a held undo that is later rejected or cancelled no longer counts.
- **Reviews on every surface.** On **Pending approvals** a review has a *Review* badge with **Acknowledge** and **Reject and reverse**; the transfer page says it was booked at the station and links to the reversing transfer. Approval items in the REST API, GraphQL and MCP carry `kind` (`approval` or `review`) and `reversal_transfer`, and a review has `complete_on_approval: false`. A decision answers "Review acknowledged" or "Rejected and reversed by transfer ST-…". Approvers are notified with "Review needed", the person who moved the goods hears the outcome, and the `approval_requested` and `approval_decided` hooks carry `kind` and `reversal_transfer`.
- **Variants** keep their own stock in each bin, as on the stock transfer and adjustment screens. Scan the variant's barcode or SKU and the station moves, adjusts or receives that variant's bins, never the product's. A product sold by variant cannot be moved by its own barcode; scan the variant. A blind receipt of a variant needs a location like any other, unless the variant has no bins and its product no location to start one. Then it raises the variant's total only, which a warehouse-restricted user may not do, as on the adjustment screen.
- **Count** records the count on the audit line. The audit must be started on its own page first.
- **Pick** and **verify** never change stock. Core took the stock out when the order was created. When a pick is finished, the station creates a pending manual shipment with the picked units. Packing, labels and shipping stay on the order's shipment screens.

### Keys and command barcodes

| Key | Command barcode | Effect |
|---|---|---|
| Enter | `CMD:CONFIRM` | Confirm the pending scan |
| Esc | `CMD:CANCEL` | Drop the pending scan. It never discards a session: with nothing pending in an open pick, verify or count session it only says so |
| F8 | `CMD:UNDO` | Undo the last scan of the session, where that is safe |
| F9 | `CMD:DONE` | Finish the session |
| | `CMD:ABANDON` | Discard an open pick, verify or count session. Scan it twice: the first scan says how many scanned units would be lost, the second discards the session. Any other scan or key keeps it (Esc says "Kept."). The Abandon button works the same way |
| | `CMD:HOME` | Back to the workflow menu |
| `x12` or `*12` | `CMD:QTY:12` | Set the quantity of the pending scan |
| `+5`, `-3` | | Set the quantity and direction of an adjustment |
| | `CMD:ADD`, `CMD:REMOVE` | Set the direction of an adjustment |
| | `CMD:REASON:<type>` | Set the adjustment type: `MANUAL`, `RECOUNT`, `DAMAGE`, `LOSS`, `RETURN` or `CORRECTION` |
| | `CMD:RECOUNT` | Start the next counted line again from zero |
| | `CMD:UNREADABLE` | Right after Verify asks for a serial: verify that unit without it. Needs `verify_without_serial` |
| | `CMD:MODE:<workflow>` | Switch workflow |

**Command barcodes** (`/scan/commands`) prints every command as a Code 128 barcode, to keep at the station. `CMD:QTY:<n>` accepts 1 to 9999; the sheet prints the common quantities. A sheet printed before `CMD:UNREADABLE` was added does not have it: print the sheet again to scan it.

Each scan carries its own id. If the scanner sends a code twice or the network retries a request, the scan is applied once and the second request gets the first result.

### Undo

F8 undoes the newest scan of the session that changed or recorded something. If that scan cannot be undone, the station says why; it never reaches past it to an older scan. Only the person who scanned it, or an admin, can undo a scan.

- An adjustment or blind receipt is reversed with a correction adjustment, which goes through approval like any other.
- A move is moved back, including a held move that has been approved since. A move still waiting for approval is cancelled instead.
- A pick or verify scan is taken off the session.
- A count goes back to the previous count. The first count of a line cannot be undone; use `CMD:RECOUNT` and scan the right quantity.
- A receipt against a purchase order, and a change still waiting for approval, cannot be undone at the station. Correct a receipt with a stock adjustment.
- When the reversal itself needs approval, the scan shows "undo pending" until the request is decided. Approved, the scan shows as undone: approving a held reverse move completes it. Rejected, it can be undone again.

### Picking

Scan the order, then the location you are picking from, then each item. The order must be pending or processing, not waiting for approval, not on backorder and not holding preorder items before their release date, the same holds that stop core from shipping it. The holds are checked when the pick opens and on every scan, so a picker never pulls an order that cannot ship. Scanning an order that is now held while you have a pick open on it returns that session and says why it is held, so you can abandon it. Each line can be picked up to the units still to ship, less units picked in other open pick sessions for the same order, so two pickers never pick the same units. F9 or `CMD:DONE` creates the shipment. Cancelling the session hands nothing off.

While a pick session is open, the order's lines cannot be edited and the order cannot be deleted. Finish or cancel the pick first. Edits that change only the order's details still go through.

### Verifying

Scan an order or a shipment, then each item. A cancelled or delivered order or shipment, or a shipment of a cancelled order, cannot be verified. When the session is finished, the result lists lines that are short, lines with too many, items that are not on the document, scanned serials or batches that are not allocated to the order, serials scanned on a shipment that a station pick put into another shipment, and batches scanned more often than the document records them. Verifying changes nothing, unless you finish with **Record scanned serials** (see below).

The result is checked against the document as it is when the session is finished. If the order was edited in the meantime, the result says so, and units scanned for a product still on the order count toward its current line. If the order or shipment was cancelled or delivered in the meantime, the result is a mismatch and says why.

For a shipment created by a station pick, the batches that pick recorded are the shipment's batches. A shipment created elsewhere does not record its batches, so its batches are checked against the whole order.

When verifying a shipment, a serial of the order is a mismatch if a station pick put it into another shipment of the same order that is not cancelled; the result names that shipment. Any other serial allocated to the order is accepted. A shipment created outside the station does not record its serials: a serial that left in one passes when it is scanned for another shipment of the order, and a serial scanned for one passes unless a station pick put it into another shipment. Verifying an order checks serials against the whole order, as before.

On a line of the order or shipment for a serial-tracked product, Verify asks for each unit's serial: scanning the product's own barcode is refused with "Scan the serial number of ...". To accept the plain barcode for a product, set **Serial scan at Verify** to Optional on the product (shown when its tracking is serial numbers; `verify_serial_scan` in the API). Variant lines, and products that are not on the document, are verified by barcode as before. The refused scan carries `refusal_code: "serial_required"` in the station's JSON.

The serial scanned must be one the order holds. When an order is created, its serial-tracked lines are given the oldest available serials. A pick at the station swaps the serials it picks onto the order; picking any other way (a paper list, the shipment screen) does not, so verifying the unit actually packed reports "Serial ... is not allocated to ..." and a mismatch. When that serial is free, Verify can record it on the order line instead (next paragraphs). Otherwise, if you pick those products outside the station, set **Serial scan at Verify** to Optional on them, or pick them at the station.

**Recording free serials at Verify.** A serial scanned at Verify that is allocated to no line of the order is a *free serial* when it is available, of the line's product, not held by a stock reservation, and not held by an open pick session of any order. The scan says "Serial ... is not allocated to .... It is free: record it on Done.", and the summary lists it as "Not allocated, can be recorded" (`kind: "free"` in `mismatched_units`). Nothing changes yet. **Done** (F9, `CMD:DONE`) still changes nothing and reports the free serial as a mismatch. Next to it, **Record scanned serials** finishes the session and first writes each free serial to its order line (`record_serials: true` on the complete request; the station's session state has `record_serials.free` and `record_serials.allowed` to say when to offer it):

- the free serial replaces a serial the line holds that was not scanned in this session and that no pick holds (the replaced serial goes back to available), or fills the line when it holds fewer serials than it fulfilled. A serial scanned in the session is never replaced, whatever order it was scanned in;
- each change writes the same `scanned_serial_swapped` or `scanned_serial_assigned` activity entry as a pick, and the summary lists what was recorded (`recorded_serials`, each with `serial`, `replaced` and `label`);
- the result is then compared as usual, so a box whose only difference was the free serial ends as a match.

It runs under the same row locks, in the same order, as finishing a pick: the order, then the session, then products, then serials. Serials that cannot be recorded for a reason the station already knows (the refusals listed below) are skipped: they stay mismatches, the scan and the summary give the reason, and the other free serials are still recorded. If nothing can be recorded, the request is refused with that reason. Everything is checked again under the locks. If a serial that could be recorded fails that check (for example, every serial on its line was scanned, or a pick took it meanwhile), nothing is written, the session stays open, and the station lists the serials and why. Undo those scans, or press **Done** to finish without recording.

Record scanned serials needs `edit_products` and the same warehouse rule as swapping at pick: a warehouse-restricted user may do it only when the product's home location and every location holding it are in their warehouses. The button is not offered to a user these rules refuse. It is refused:

- on a shipment created by a station pick: "SHP:... was picked at the scan station, so its serials cannot be changed at Verify. A serial that is not allocated to it was packed by mistake." There a free serial is a packing mistake, and the picked unit may be in a tote rather than its bin. A free serial scanned there is reported as plain "not allocated";
- on a line part of which was shipped by a shipment made outside the station, other than the shipment being verified: "Part of ... was shipped outside the scan station, so it cannot be recorded here." Core cannot tell which serials left in that shipment. The scan and the summary give the same reason;
- for a free serial that would replace an assigned serial on a line not every unit of which was scanned in the session: "Scan every unit of ... before recording its serials." An assigned serial that was not scanned may still be in the box, so it is released only once the line is complete;
- for the same, on a line with a unit counted without its serial (**Unreadable**, or the plain barcode of a product whose **Serial scan at Verify** is Optional): "A unit of ... was verified without its serial, so its serials cannot be recorded here." That unit may be an assigned serial. Filling a line that holds fewer serials than it fulfilled releases nothing and is allowed. The scan and the summary give the same reason, and other, complete lines are still recorded;
- when the organization turns it off (below), and to users without `edit_products`.

Units that are not free serials (sold to another order, damaged, of another product, batches) are left as they are: they stay mismatches and do not block recording the free ones.

The organization setting **Record free serials scanned at Verify** (`verify_serial_substitution`, in **Settings > Organization > Scan station**) turns this on or off. It is on for organizations created from 3.2.6 on, and off for organizations that existed before, so Verify there keeps changing nothing until an administrator turns it on. With it off, free serials are reported as plain "not allocated" and the button is not offered.

When a unit's serial label cannot be read, a user with `verify_without_serial` (the built-in Administrator and Manager roles have it) can verify that unit without its serial: after the refusal, press **Unreadable** or scan `CMD:UNREADABLE`. The station sends the refused scan again with `serial_unreadable: true`, under a new client id (a resend under the refused scan's id gets the same refusal back). The unit is counted on its line at product level, with no serial attached, and the message says ":item verified without its serial (unreadable)." Each override covers one unit: a scan with a quantity other than 1 is refused with "Scan serials one at a time.", and the button is not offered for it. Each such scan writes a `serial_unreadable` entry to the activity log naming the session, the document, the product and the user. The button is shown only right after a `serial_required` refusal, and only to users with the permission; anyone else who sends the flag is refused with "You may not verify without the serial." The flag changes nothing when the scan names a serial or the product does not ask for one. An Unreadable scan is undone like any other verify scan. Its `serial_unreadable` entry is never changed; the undo writes a second entry, `serial_unreadable_undone`, naming who undid it, the undone scan (`undo_of_scan_id`), the entry it reverses (`reverses_activity_id`), who verified the unit without its serial (`overridden_by`), and the session, document, product and quantity. Cancelling a session undoes nothing: its Unreadable scans and their entries stay, and no `serial_unreadable_undone` entry is written. Units verified this way do not turn the result into a mismatch, but the summary on **Done** lists them per line as "Verified without serial" with their count (`without_serial` in the session summary), leaving out any that were undone.

**Recording the serial of an Unreadable unit later.** When the serial of a unit verified as Unreadable turns up after the session is finished, it can be recorded against that scan: in **History**, the scan offers **Record serial** (`POST /scan/sessions/{session}/unreadable/{scan}/serial` with `serial_id`, or `serial` for the serial number, and a `client_id`). It needs `verify_without_serial` and `edit_products`, besides the verify workflow's permissions and access to the document's warehouse. Any such user may do it, not only the one who verified. **History** offers it on the scans it lists, so a user who is not an admin sees the button only on their own scans; for someone else's, an admin records it or the endpoint is called directly. It runs under the order, scan, session, product and serial locks, in that order:

- when the unit's order line already holds the serial, it is confirmed and core is unchanged. This works with **Record free serials scanned at Verify** (above) turned off;
- otherwise the serial is recorded on the line by the rules of **Record scanned serials**: it must be free, the setting must be on, the same warehouse rule applies, and a swap needs every unit of the line to be known by its serial. So a swap is refused while another unit of the same line is still verified without its serial ("A unit of ... was verified without its serial, so its serials cannot be recorded here."): that unit may be the assigned serial the swap would release. Record the units whose serials the line already holds first. When two units of one line both carry serials the line does not hold, neither can be recorded here;
- from then on the unit counts as scanned by that serial, so a later recording never swaps it out.

It is refused while the session is still open (undo the scan and scan the serial instead), on a cancelled session, on a cancelled order or shipment, on a line named by a return that was not rejected (core releases a returned line's serials without knowing which units came back), for a serial already scanned in the session, and, on a shipment, for a serial a station pick put into another shipment. Each unit is recorded once.

The record is appended, never edited. The session gets a new scan (`action: "resolve_serial"`), and the activity log gets a `serial_unreadable_resolved` entry naming the serial, the outcome (`confirm`, `assign` or `swap`), the serial replaced, the Unreadable scan (`resolves_scan_id`), the override's entry (`reverses_activity_id`), who verified the unit (`overridden_by`), and the session, document and product. The `serial_unreadable` entry is not changed. The session summary's `without_serial` count drops by one, and `resolved_serials` lists what was recorded. A swap or assignment also writes the usual `scanned_serial_swapped` or `scanned_serial_assigned` entry. That entry, like the ones Record scanned serials writes, names the scan session (`scan_session_id` and `document`).

Each Unreadable scan keeps the id of its `serial_unreadable` entry (`undo_data.activity_id`), which undo and Record serial read. For scans made before 3.2.6, they find the entry by the scan id it names.

## Serial and lot capture at pick

On an order line for a serial-tracked product, each unit is picked by scanning its serial, one at a time. On a line for a batch-tracked product, the picker scans the batch number and sets the quantity. A picker can scan the product and then the serial or batch, or scan the serial or batch number on its own. Variant and kit lines never hold serials or batches in core, so they are picked as before.

While picking, the station only records the scanned units on the session. Core changes nothing until the pick is finished. Undoing a scan or abandoning the session leaves core unchanged.

When the pick is finished, every scanned unit is checked again under row locks and written to its order line:

- **Confirm:** core already assigned this serial, or this many units of this batch, to the line. Nothing changes.
- **Swap** (serial): the scanned serial replaces one the line holds, and the replaced serial goes back to available.
- **Move** (batch): units move to the scanned batch from the line's other batches, which get them back. Batches with no expiry date give units back first, then batches with the latest expiry.
- **Assign:** the line holds fewer serials or batch units than it fulfilled, for example because the tracked records were short when the order was created, so the scanned unit fills the gap.

A scanned serial must be available, of the line's product, and not held by a stock reservation. A scanned batch must not be expired and must have enough free units. A batch the line already holds enough units of is confirmed even if it has expired, because nothing changes. A serial or batch that another pick already took for the same order cannot be swapped or moved out.

A plain confirm needs no extra permission. Swapping in, assigning or moving a serial or lot needs `edit_products` and warehouse access: a warehouse-restricted user may do it only when the product's home location and every location holding it are in their warehouses. Otherwise the station refuses the scan. When core has assigned units to the line, the refusal names them, so the picker can scan one of those instead. On a line partly shipped by a shipment made outside the station, serials cannot be swapped and batch units cannot be moved, because core cannot tell which units left in that shipment.

A line can hold serials and batch units for the quantity it fulfilled, less units that received returns restocked. A restocked return does not reopen room on the line. Backordered units never get a serial or lot at the station.

The same serial cannot be picked in two open sessions for the same order: the second scan is refused. If a race lets both through, the first session to finish keeps the serial and the second finish is refused. If any unit fails the check at the finish, nothing is written and no shipment is created. The station lists the units to undo and scan again.

Each swap, move or assignment is recorded in the activity log on the order line as `scanned_serial_swapped`, `scanned_serial_assigned`, `scanned_batch_moved` or `scanned_batch_assigned`.

## History

**History** (`/scan/history`) shows the latest 200 scans in the organization: an admin sees everyone's, and other users see their own. It can be filtered by workflow. A unit verified as Unreadable on a finished verification shows **Record serial** to users who may record its serial (see Verifying).

An admin also sees the open sessions in the organization and can cancel any of them. An open pick session holds its order's units until it ends, so cancelling one that someone left open lets others pick the order. Cancelling only closes the session: changes its scans already applied stay as they are. Other users can cancel only their own sessions.

The scheduler runs `scan:prune-history` every day at 04:20. It deletes scans and finished or cancelled sessions older than 180 days. Set `SCAN_HISTORY_DAYS` in `.env` to keep a different number of days (the nightly run and a run without `--days` use it), or run `php artisan scan:prune-history --days=90` by hand. Open sessions and their scans are always kept, and so is a finished pick whose order is still pending or processing and whose shipment has not been cancelled, because it records which units the station handed to that order's shipment. A pick whose order is marked shipped is also kept while its shipment has not left the warehouse, so an order marked shipped by mistake can still be moved back to processing and picked as before. The stock adjustments, transfers, shipments and audit counts the scans made are core records and are never pruned.

## Lookups over the API and MCP

- **REST:** `GET /api/v1/barcode/{code}` with a Sanctum token and `view_products`.
- **Browser session:** `GET /barcode/lookup?code=...`, for codes that contain `/`.
- **MCP:** the `lookup_barcode` tool, with `view_products`.

All three resolve codes as listed at the top of this page, including batch and serial numbers. A batch or serial match returns its product with `batch` or `serial` filled in; both are `null` for other matches. They never look up document numbers, so a document number answers as an unknown code unless the `scan_lookup.parse` filter decodes it. A location in a warehouse the user cannot access also answers as an unknown code.

## Parsing labels in a plugin

Core does not parse GS1 itself. A plugin can parse labels such as GS1-128 through the `scan_lookup.parse` filter:

```php
add_filter('scan_lookup.parse', function ($parsed, $code, $organizationId) {
    if ($parsed !== null || ! str_starts_with($code, '01')) {
        return $parsed; // not a code this plugin reads
    }

    // Decode the label, then return what it holds, for example:
    return ['gtin' => '09506000134352', 'lot' => 'L4521', 'expiry' => '2027-03-31'];
});
```

The filter runs only when nothing else matched, so it never changes what an existing code means. Return an array with `gtin` and, optionally, `lot`, `serial`, `expiry` (`Y-m-d`) and `quantity`:

- `gtin` is required for a match. Core looks it up as a product or variant code; without it, or when it finds no product, the code is unknown.
- `lot` and `serial` are read only together with `gtin`, and are looked up within that product.
- `expiry` and `quantity` are not used by core. They are passed through in the station's lookup result, which includes the whole array as `parsed`. See [Plugin development](../PLUGIN_DEVELOPMENT.md).

## Troubleshooting

- **The camera does not start:** allow camera access in the browser settings, or use manual entry.
- **A long 1D barcode does not read:** hold the phone so the label fills most of the width of the view, in good light.
- **A code is not found:** check that the barcode, SKU, batch or serial number is on the product and that the product is not deleted. A batch number shared by several products is not matched outside a pick or verify session.
- **A workflow is missing from the menu:** the user lacks one of the permissions in the table above.
- **A pick scan is refused with "needs permission to edit products":** the scanned serial or batch is not the one core assigned. Scan an assigned unit, or ask a user with `edit_products` to pick it.
