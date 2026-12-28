<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\NotPwnedVerifier;

/**
 * The framework's Have I Been Pwned check, failing open the same way (an
 * unreachable or failing service accepts the password), but a failed
 * lookup is one warning line in the log instead of a reported exception
 * with a stack trace for every password set on an offline installation.
 * The line never contains the hash prefix that was looked up.
 */
final class BreachedPasswordVerifier extends NotPwnedVerifier
{
    /**
     * @param  string  $hashPrefix
     * @return Collection<int, string>
     */
    protected function search($hashPrefix)
    {
        try {
            $response = $this->factory->withHeaders([
                'Add-Padding' => 'true',
            ])->timeout($this->timeout)->get(
                'https://api.pwnedpasswords.com/range/'.$hashPrefix
            );
        } catch (\Throwable $e) {
            Log::warning('Breached-password lookup failed; the password was accepted unchecked. Set PASSWORD_CHECK_BREACHED=false if this server has no internet access.', [
                'error' => $e::class.': '.str_replace($hashPrefix, '*****', $e->getMessage()),
            ]);

            return new Collection;
        }

        if (! $response->successful()) {
            Log::warning('Breached-password lookup failed; the password was accepted unchecked.', [
                'status' => $response->status(),
            ]);

            return new Collection;
        }

        return Str::of($response->body())->trim()->explode("\n")
            ->filter(fn ($line): bool => str_contains($line, ':'));
    }
}
