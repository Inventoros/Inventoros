<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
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
 * at any depth, so revoking a leaked token takes what it minted along. The
 * minted tokens go deepest first, one at a time, so no delete ever cascades
 * (MySQL refuses cascades nested more than 15 deep) and each revocation
 * reaches the security log. Code revoking several tokens at once uses
 * revokeWithMinted().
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

    /** Set while revokeWithMinted() deletes a family, deepest first. */
    private static bool $revokingFamily = false;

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

        // The minted tokens go before the token itself, deepest first, so
        // the foreign key never has to cascade (SQLite installs may not
        // enforce it at all; MySQL stops cascading after 15 levels).
        static::deleting(function (self $token): void {
            if (static::$revokingFamily) {
                return;
            }

            static::revokeWithMinted($token->mintedTokens()->pluck('id')->all());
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
     * Delete the given tokens and every token minted from them, at any
     * depth. A token is deleted only once nothing minted from it is left:
     * deepest generation first, one token per statement, so the foreign key
     * never cascades and every revocation is logged. Returns how many tokens
     * were deleted.
     *
     * @param  iterable<int|string>  $ids
     */
    public static function revokeWithMinted(iterable $ids): int
    {
        $order = static::deepestFirst($ids);

        if ($order === []) {
            return 0;
        }

        return DB::transaction(function () use ($order): int {
            $previous = static::$revokingFamily;
            static::$revokingFamily = true;
            $deleted = 0;

            try {
                foreach (array_chunk($order, 500) as $chunk) {
                    $tokens = static::query()->whereKey($chunk)->get()->keyBy('id');

                    foreach ($chunk as $id) {
                        if ($tokens->get($id)?->delete()) {
                            $deleted++;
                        }
                    }
                }
            } finally {
                static::$revokingFamily = $previous;
            }

            return $deleted;
        });
    }

    /**
     * The given tokens and everything minted from them, ordered so that each
     * token comes after every token minted from it: by generation, deepest
     * first. A token listed alongside its parent sits below it.
     *
     * @param  iterable<int|string>  $ids
     * @return list<int>
     */
    private static function deepestFirst(iterable $ids): array
    {
        $roots = array_values(array_unique(array_map('intval', is_array($ids) ? $ids : iterator_to_array($ids, false))));

        if ($roots === []) {
            return [];
        }

        // id => parent id, for the roots and every generation below them.
        $parents = [];
        foreach (array_chunk($roots, 500) as $chunk) {
            foreach (static::query()->whereKey($chunk)->get(['id', 'parent_token_id']) as $row) {
                $parents[(int) $row->id] = $row->parent_token_id === null ? null : (int) $row->parent_token_id;
            }
        }

        $frontier = array_keys($parents);
        while ($frontier !== []) {
            $next = [];
            foreach (array_chunk($frontier, 500) as $chunk) {
                foreach (static::query()->whereIn('parent_token_id', $chunk)->get(['id', 'parent_token_id']) as $row) {
                    $id = (int) $row->id;
                    if (! array_key_exists($id, $parents)) {
                        $parents[$id] = (int) $row->parent_token_id;
                        $next[] = $id;
                    }
                }
            }
            $frontier = $next;
        }

        // Generation within this family: 0 unless its parent is in it too.
        $depth = [];
        $depthOf = function (int $id, array $path = []) use (&$depthOf, &$depth, $parents): int {
            if (isset($depth[$id])) {
                return $depth[$id];
            }
            $parent = $parents[$id] ?? null;

            return $depth[$id] = $parent === null || ! array_key_exists($parent, $parents) || isset($path[$parent])
                ? 0
                : $depthOf($parent, $path + [$id => true]) + 1;
        };

        $ids = array_keys($parents);
        foreach ($ids as $id) {
            $depthOf($id);
        }

        usort($ids, fn (int $a, int $b) => [$depth[$b], $b] <=> [$depth[$a], $a]);

        return $ids;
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
