<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Invitations are resolved by secret or recipient before an organization is active. */
class OrganizationInvitation extends Model
{
    /** Set when the email of an invitation just saved could not be sent. */
    public bool $emailFailed = false;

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

    /** What to tell the person who just sent or resent this invitation. */
    public function sentMessage(): string
    {
        return $this->emailFailed
            ? __('The invitation was saved, but the email could not be sent. Check the mail settings, then resend it.')
            : __('Invitation sent.');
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
