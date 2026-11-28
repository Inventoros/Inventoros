<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Models\Warehouse;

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
}
