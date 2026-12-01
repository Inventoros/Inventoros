<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domains\Organizations\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An organization user. Credentials, two-factor material and tokens are never
 * serialized.
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * Transform the user resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
            'organization_id' => $this->organization_id,
            'two_factor_enabled' => (bool) $this->two_factor_enabled,
            'roles' => $this->whenLoaded('roles', fn () => $this->roles->map(fn ($role) => [
                'id' => $role->id,
                'name' => $role->name,
                'slug' => $role->slug,
            ])->values()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
