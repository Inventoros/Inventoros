<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Organizations\Enums\Permission;
use App\Domains\Organizations\Models\PersonalAccessToken;
use App\Domains\Organizations\Rules\CurrentPassword;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings > API tokens: the signed-in user's personal access tokens.
 *
 * A token can only be granted abilities the user currently holds. The API
 * enforces the user's permissions and the token's abilities together, so a
 * token is a subset of its owner and never more. The plaintext is flashed
 * exactly once after creation and is never stored or sent again.
 */
class ApiTokenController extends Controller
{
    /** The expiries offered, in days. The form preselects 90; a request that leaves expires_in_days out gets a token that never expires. */
    private const EXPIRY_DAYS = PersonalAccessToken::EXPIRY_DAYS;

    public function index(Request $request): Response
    {
        $user = $request->user();

        // Tokens of the active organization: a token works in the
        // organization it was created in, so each one lists its own.
        $rows = $user->organizationTokens()
            ->latest()
            ->latest('id')
            ->get();

        // A token minted from another has the same owner and organization,
        // so the whole family is in this list. Revoking a token revokes the
        // tokens minted from it at any depth; the page says how many.
        $names = $rows->pluck('name', 'id');
        $children = $rows->whereNotNull('parent_token_id')->groupBy('parent_token_id');
        $mintedCount = function (int $id, array $seen = []) use ($children, &$mintedCount): int {
            return $children->get($id, collect())
                ->reject(fn (PersonalAccessToken $child) => isset($seen[$child->id]))
                ->sum(fn (PersonalAccessToken $child) => 1 + $mintedCount((int) $child->id, $seen + [$id => true]));
        };

        $tokens = $rows
            ->map(fn (PersonalAccessToken $token) => [
                'id' => $token->id,
                'name' => $token->name,
                'abilities' => $token->abilities,
                'last_used_at' => $token->last_used_at?->toIso8601String(),
                'expires_at' => $token->expires_at?->toIso8601String(),
                'created_at' => $token->created_at?->toIso8601String(),
                'minted_from' => $token->parent_token_id === null ? null : $names->get($token->parent_token_id),
                'minted_count' => $mintedCount((int) $token->id),
            ])
            ->values();

        $abilities = $this->grantableAbilities($request);

        return Inertia::render('Settings/ApiTokens/Index', [
            'tokens' => $tokens,
            'availableAbilities' => $abilities,
            // Every permission to look at something is named view_*, a
            // plugin's behind its own prefix.
            'readOnlyAbilities' => collect($abilities)->flatten(1)->pluck('value')
                ->filter(fn (string $value) => preg_match('/(^|\.)view_/', $value) === 1)->values()->all(),
            'expiryDays' => self::EXPIRY_DAYS,
            // The form preselects this; "Never" stays a deliberate choice.
            'defaultExpiryDays' => PersonalAccessToken::DEFAULT_MINTED_EXPIRY_DAYS,
            'mcpUrl' => url('/mcp'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $held = collect($this->grantableAbilities($request))->flatten(1)->pluck('value')->all();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['string', 'distinct', Rule::in($held)],
            'expires_in_days' => ['nullable', 'integer', Rule::in(self::EXPIRY_DAYS)],
            // A token outlives the session, so minting one needs the password.
            'current_password' => ['required', 'string', new CurrentPassword($request->user())],
        ], [
            'abilities.*.in' => __('You can only grant permissions you hold.'),
        ]);

        $days = $validated['expires_in_days'] ?? null;
        $token = $request->user()->createToken(
            $validated['name'],
            array_values($validated['abilities']),
            $days === null ? null : now()->addDays((int) $days),
        );

        $redirect = redirect()->route('settings.api-tokens.index')
            ->with('success', __('API token created. Copy it now, it will not be shown again.'))
            ->with('newApiToken', $token->plainTextToken);

        // The reveal says when the new token stops working.
        $expiresAt = $token->accessToken->expires_at;

        return $expiresAt === null ? $redirect : $redirect->with('newApiTokenExpiresAt', $expiresAt->toIso8601String());
    }

    public function destroy(Request $request, int $tokenId): RedirectResponse
    {
        $token = $request->user()->organizationTokens()->whereKey($tokenId)->first();

        abort_if($token === null, 404);

        $token->delete();

        return redirect()->route('settings.api-tokens.index')
            ->with('success', __('API token revoked.'));
    }

    /**
     * The permissions the user holds, grouped by category for the picker.
     *
     * @return array<string, array<int, array{value: string, label: string, description: string}>>
     */
    private function grantableAbilities(Request $request): array
    {
        $held = $request->user()->getAllPermissions();

        return collect(Permission::grouped())
            ->map(fn (array $permissions) => array_values(array_filter(
                $permissions,
                fn (array $permission) => in_array($permission['value'], $held, true),
            )))
            ->filter(fn (array $permissions) => $permissions !== [])
            ->all();
    }
}
