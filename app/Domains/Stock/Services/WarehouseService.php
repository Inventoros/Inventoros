<?php

declare(strict_types=1);

namespace App\Domains\Stock\Services;

use App\Domains\Organizations\Models\User;
use App\Domains\Stock\Models\Warehouse;
use Illuminate\Support\Facades\DB;

final class WarehouseService
{
    public function create(User $actor, array $data): Warehouse
    {
        $data['organization_id'] = $actor->organization_id;
        $data['is_active'] ??= true;

        if (! Warehouse::forOrganization($actor->organization_id)->exists()) {
            $data['is_default'] = true;
        }

        return Warehouse::create($data);
    }

    /**
     * Make it the organization's default in place of any other.
     */
    public function makeDefault(Warehouse $warehouse): void
    {
        DB::transaction(function () use ($warehouse): void {
            Warehouse::forOrganization($warehouse->organization_id)
                ->where('is_default', true)
                ->update(['is_default' => false]);

            $warehouse->update(['is_default' => true]);
        });
    }
}
