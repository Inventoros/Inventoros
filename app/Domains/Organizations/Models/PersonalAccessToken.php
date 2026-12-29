<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

/**
 * A Sanctum personal access token bound to one organization.
 *
 * The token is stamped with its user's active organization when it is
 * created, and every request made with it works in that organization only,
 * whatever the user later switches to in the browser. A token whose user is
 * no longer a member of its organization stops authenticating.
 *
 * A token minted through POST /api/v1/tokens records the token that minted
 * it (parent_token_id). Deleting a token deletes every token minted from it,
 * at any depth, so revoking a leaked token takes what it minted along.
 *
 * @property int|null $organization_id
 * @property int|null $parent_token_id
 * @property-read Organization|null $organization
 * @property-read PersonalAccessToken|null $parentToken
 */
class PersonalAccessToken extends SanctumPersonalAccessToken
{
    /** The expiries a user may pick for a new token, in days. */
    public const EXPIRY_DAYS = [30, 90, 365];

    /** Expiry of a token minted through the API when none is asked for. */
    public const DEFAULT_MINTED_EXPIRY_DAYS = 90;

    protected static function booted(): void
    {
        static::creating(function (self $token): void {
            // User::createToken() stamps the active organization. Anything
            // else that creates a token for a user binds it to their home
            // organization, the only one a token could reach before.
            if ($token->organization_id === null && $token->tokenable_type === (new User)->getMorphClass()) {
                $token->organization_id = User::query()->whereKey($token->tokenable_id)->value('organization_id');
            }
        });

        // The foreign key cascades too, but SQLite installs may run without
        // foreign keys enforced, so the minted tokens are deleted here first.
        static::deleting(function (self $token): void {
            $minted = $token->mintedTokenIds();

            if ($minted !== []) {
                static::query()->whereKey($minted)->delete();
            }
        });
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * The token this one was minted from, if any.
     *
     * @return BelongsTo<PersonalAccessToken, $this>
     */
    public function parentToken(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_token_id');
    }

    /**
     * Tokens minted directly from this one.
     *
     * @return HasMany<PersonalAccessToken, $this>
     */
    public function mintedTokens(): HasMany
    {
        return $this->hasMany(self::class, 'parent_token_id');
    }

    /**
     * Ids of every token minted from this one, directly or through another
     * minted token: the tokens revoked along with it.
     *
     * @return list<int>
     */
    public function mintedTokenIds(): array
    {
        $found = [];
        $frontier = [(int) $this->getKey()];

        while ($frontier !== []) {
            $next = static::query()
                ->whereIn('parent_token_id', $frontier)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->reject(fn (int $id) => isset($found[$id]) || $id === (int) $this->getKey())
                ->all();

            foreach ($next as $id) {
                $found[$id] = true;
            }

            $frontier = array_values($next);
        }

        return array_keys($found);
    }
}
