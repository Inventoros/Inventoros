<?php

declare(strict_types=1);

namespace App\Domains\Stock\Services;

use App\Domains\Organizations\Models\User;
use App\Domains\Stock\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Orders and imports without a warehouse go to the organization's default
 * warehouse, and an inactive warehouse takes no orders, so the default stays
 * active. Each check re-reads the warehouse under the inventory workflow lock
 * that every change of the default takes, so a deactivation and a
 * make-default running at once cannot leave an inactive default.
 */
final class WarehouseService
{
    public function create(User $actor, array $data): Warehouse
    {
        $data['organization_id'] = $actor->organization_id;
        $data['is_active'] ??= true;

        return DB::transaction(function () use ($actor, $data): Warehouse {
            // Two first warehouses created at once must not both be default.
            InventoryWorkflowLock::acquire((int) $actor->organization_id);

            if (! Warehouse::forOrganization($actor->organization_id)->exists()) {
                if (! $data['is_active']) {
                    throw ValidationException::withMessages(['is_active' => __('The first warehouse becomes the default and must be active.')]);
                }
                $data['is_default'] = true;
            }

            return Warehouse::create($data);
        });
    }

    /**
     * Make it the organization's default in place of any other.
     */
    public function makeDefault(Warehouse $warehouse): void
    {
        DB::transaction(function () use ($warehouse): void {
            // Without the lock, two concurrent calls each miss the default
            // the other just set and both warehouses end up default.
            InventoryWorkflowLock::acquire((int) $warehouse->organization_id);

            $locked = $this->reread($warehouse);
            if (! $locked->is_active) {
                throw ValidationException::withMessages(['warehouse' => __('Activate this warehouse before making it the default.')]);
            }

            Warehouse::forOrganization($warehouse->organization_id)
                ->where('is_default', true)
                ->update(['is_default' => false]);

            $locked->update(['is_default' => true]);
            $warehouse->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * Save a warehouse's details. The default cannot be deactivated.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Warehouse $warehouse, array $data): Warehouse
    {
        return DB::transaction(function () use ($warehouse, $data): Warehouse {
            InventoryWorkflowLock::acquire((int) $warehouse->organization_id);

            $locked = $this->reread($warehouse);
            if ($locked->is_default && array_key_exists('is_active', $data) && ! $data['is_active']) {
                throw ValidationException::withMessages(['is_active' => __('The default warehouse must stay active. Make another warehouse the default first.')]);
            }

            $locked->update($data);
            $warehouse->setRawAttributes($locked->getAttributes(), true);

            return $warehouse;
        });
    }

    private function reread(Warehouse $warehouse): Warehouse
    {
        return Warehouse::withoutGlobalScopes()
            ->where('organization_id', $warehouse->organization_id)
            ->whereNull('deleted_at')
            ->whereKey($warehouse->getKey())
            ->lockForUpdate()
            ->firstOrFail();
    }
}
