<?php

declare(strict_types=1);

namespace App\Domains\Stock\Actions;

use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Stock\Models\ProductSerial;
use App\Domains\Stock\Services\StockReservationService;
use Illuminate\Support\Facades\DB;

/**
 * Change the status of one serial number by hand.
 */
final class ChangeSerialStatus
{
    public function __construct(private readonly StockReservationService $reservations) {}

    /**
     * @param  array{status: string, notes?: string|null}  $changes
     *
     * @throws InvalidStateException transferred, written_off, consumed, serial_reserved or already_allocated
     */
    public function handle(ProductSerial $serial, array $changes): ProductSerial
    {
        return DB::transaction(function () use ($serial, $changes): ProductSerial {
            // Lock and re-read so two concurrent requests can't both allocate
            // the same physical serial to different orders.
            $locked = ProductSerial::whereKey($serial->getKey())->lockForUpdate()->firstOrFail();

            $this->assertStillOurs($locked);

            $target = $changes['status'];

            // A serial held by a stock reservation stays available until its
            // owner consumes or releases the hold.
            if ($locked->status === ProductSerial::STATUS_AVAILABLE
                && $target !== ProductSerial::STATUS_AVAILABLE
                && $this->reservations->isSerialHeld((int) $locked->id)) {
                throw new InvalidStateException('This serial number is reserved. Release its reservation first.', 'serial_reserved');
            }

            $allocated = [ProductSerial::STATUS_SOLD, ProductSerial::STATUS_RESERVED];
            $allocating = in_array($target, $allocated, true);
            $alreadyAllocated = in_array($locked->status, $allocated, true);
            // reserved -> sold is the legitimate completion of a reservation.
            $completingReservation = $locked->status === ProductSerial::STATUS_RESERVED
                && $target === ProductSerial::STATUS_SOLD;

            if ($allocating && $alreadyAllocated && ! $completingReservation) {
                throw new InvalidStateException('This serial number is already allocated.', 'already_allocated');
            }

            $locked->update($changes);

            // Moving a serial OUT of an allocated state (sold/reserved) frees it.
            // Clear the order-line pin so a stale link can't make release skip it
            // or let it be silently re-allocated to a second order. order_item_id
            // is not fillable, so it is cleared explicitly here.
            if ($alreadyAllocated && ! $allocating) {
                $locked->order_item_id = null;
                $locked->save();
            }

            return $locked;
        });
    }

    private function assertStillOurs(ProductSerial $serial): void
    {
        match ($serial->status) {
            // The unit now belongs to another organization: changing this row
            // back would count it in both.
            ProductSerial::STATUS_TRANSFERRED => throw new InvalidStateException('This serial number was transferred to another organization.', 'transferred'),
            ProductSerial::STATUS_WRITTEN_OFF => throw new InvalidStateException('This serial was written off by an administrator stock reset.', 'written_off'),
            // A serial built into a product by a work order is part of that
            // work order's record; freeing it here would leave the unit
            // counted both inside the assembly and on the shelf.
            ProductSerial::STATUS_CONSUMED => throw new InvalidStateException('This serial was consumed by a work order and cannot change status.', 'consumed'),
            default => null,
        };
    }
}
