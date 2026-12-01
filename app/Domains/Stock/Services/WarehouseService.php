<?php

declare(strict_types=1);

namespace App\Domains\Stock\Services;

use App\Domains\Organizations\Models\User;
use App\Domains\Stock\Models\Warehouse;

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
