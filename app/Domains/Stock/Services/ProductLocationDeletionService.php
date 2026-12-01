<?php

declare(strict_types=1);

namespace App\Domains\Stock\Services;

use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Stock\Models\ProductLocation;
use App\Domains\Stock\Models\ProductLocationStock;
use App\Domains\Stock\Models\StockTransfer;
use App\Domains\Stock\Models\VariantLocationStock;
use Illuminate\Support\Facades\DB;

/**
 * The single rule for deleting a location, shared by the web app and the
 * REST API.
 *
 * Locations are soft-deleted, so the bin cascades never fire: deleting one
 * that still holds stock, or that an open transfer leaves from or arrives at,
 * would strand that stock against a trashed location.
 */
final class ProductLocationDeletionService
{
    /**
     * Transfers whose goods have not arrived yet.
     */
    private const OPEN_TRANSFER_STATUSES = ['pending', 'prepared', 'in_transit'];

    /**
     * Delete a location nothing depends on any more.
     *
     * @throws InvalidStateException has_products, has_stock or has_open_transfers
     */
    public function delete(ProductLocation $location): void
    {
        DB::transaction(function () use ($location): void {
            // Transfers are created under the same lock.
            InventoryWorkflowLock::acquire((int) $location->organization_id);

            $this->assertDeletable($location);

            $location->delete();
        });
    }

    /**
     * @throws InvalidStateException
     */
    private function assertDeletable(ProductLocation $location): void
    {
        // Products that have it as their primary location.
        if ($location->products()->exists()) {
            throw new InvalidStateException('Cannot delete location with associated products.', 'has_products');
        }

        // Stock in a bin there (common after a transfer moved stock here from
        // a product whose primary location is elsewhere).
        if (ProductLocationStock::query()->where('location_id', $location->id)->where('quantity', '>', 0)->exists()) {
            throw new InvalidStateException('Cannot delete a location that still holds stock. Transfer its stock elsewhere first.', 'has_stock');
        }

        if (VariantLocationStock::query()->where('location_id', $location->id)->where('quantity', '>', 0)->exists()) {
            throw new InvalidStateException('Cannot delete a location that still holds variant stock. Transfer its stock elsewhere first.', 'has_stock');
        }

        $openTransfers = StockTransfer::query()
            ->whereIn('status', self::OPEN_TRANSFER_STATUSES)
            ->where(fn ($query) => $query->where('from_location_id', $location->id)->orWhere('to_location_id', $location->id))
            ->exists();

        if ($openTransfers) {
            throw new InvalidStateException('Cannot delete a location with open stock transfers. Finish or cancel them first.', 'has_open_transfers');
        }
    }
}
