<?php

declare(strict_types=1);

namespace App\Models\Auth;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Invitations are resolved by secret or recipient before an organization is active. */
class OrganizationInvitation extends Model
{
    protected $fillable = [
        'organization_id', 'email', 'name', 'role', 'role_ids', 'warehouse_ids',
        'invited_by', 'token_hash', 'expires_at', 'accepted_at', 'accepted_user_id', 'revoked_at',
    ];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'role_ids' => 'array',
            'warehouse_ids' => 'array',
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now());
    }
}
