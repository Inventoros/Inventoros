<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * One known-devices cookie: a short list of "account key : token" entries,
 * newest first, that a browser holds for the accounts that signed in on it
 * (long-lived, HTTP-only, encrypted like every application cookie).
 *
 * What an account key and a token are is up to the caller (staff sign-in,
 * see KnownSignInDevice; portal sign-in, see PortalKnownDevice). Each caller
 * uses its own cookie name, so neither can push the other's entries out.
 *
 * The list keeps the MAX_ACCOUNTS accounts that signed in most recently, so a
 * shared station used by many people keeps one small cookie instead of
 * growing until the web server rejects its requests.
 */
final class KnownDeviceCookie
{
    public const MAX_ACCOUNTS = 10;

    /** 180 days. */
    public const LIFETIME_MINUTES = 259200;

    private const ENTRY = '/^([0-9a-f]{20}):([0-9a-f]{64})$/';

    public function __construct(private readonly string $name) {}

    /**
     * The cookie for $request's browser with $token for $account first, then
     * the other accounts it already held.
     */
    public function with(Request $request, string $account, string $token): Cookie
    {
        $entries = array_slice(
            [$account => $token] + array_diff_key($this->entries($request), [$account => true]),
            0,
            self::MAX_ACCOUNTS,
            true,
        );

        $secure = config('session.secure');

        return cookie(
            $this->name,
            implode(',', array_map(fn (string $key, string $value): string => $key.':'.$value, array_keys($entries), $entries)),
            self::LIFETIME_MINUTES,
            '/',
            config('session.domain'),
            $secure === null ? $request->isSecure() : (bool) $secure,
            true,
            false,
            'lax',
        );
    }

    /** The token $request's browser holds for $account, if any. */
    public function tokenFor(Request $request, string $account): ?string
    {
        return $this->entries($request)[$account] ?? null;
    }

    /** A keyed hash under the application key, for account keys and tokens. */
    public static function hmac(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }

    /**
     * The tokens the browser holds, newest first, keyed by account. Entries
     * that are malformed are ignored.
     *
     * @return array<string, string>
     */
    private function entries(Request $request): array
    {
        $value = $request->cookie($this->name);
        if (! is_string($value) || $value === '') {
            return [];
        }

        $entries = [];
        foreach (array_slice(explode(',', $value), 0, self::MAX_ACCOUNTS) as $entry) {
            if (preg_match(self::ENTRY, $entry, $match) === 1 && ! isset($entries[$match[1]])) {
                $entries[$match[1]] = $match[2];
            }
        }

        return $entries;
    }
}
