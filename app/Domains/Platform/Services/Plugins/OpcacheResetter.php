<?php

declare(strict_types=1);

namespace App\Domains\Platform\Services\Plugins;

use Throwable;

/**
 * Clears the opcode cache of the running web process after PHP files were
 * rewritten at runtime (plugin install, update, removal, route cache rebuild).
 *
 * The production image runs opcache with timestamp validation off, so without
 * a reset the web process keeps serving the old code. A safe no-op when
 * opcache is not installed or not enabled for the current SAPI.
 */
class OpcacheResetter
{
    public function reset(): void
    {
        try {
            if (! $this->available()) {
                return;
            }

            $this->resetCache();
        } catch (Throwable) {
            // Best effort: a failed reset must never break a plugin operation.
        }
    }

    protected function available(): bool
    {
        if (! function_exists('opcache_reset') || ! function_exists('opcache_get_status')) {
            return false;
        }

        return @opcache_get_status(false) !== false;
    }

    protected function resetCache(): void
    {
        @opcache_reset();
    }
}
