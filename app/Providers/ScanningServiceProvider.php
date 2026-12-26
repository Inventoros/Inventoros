<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domains\Sales\Contracts\OrderLineEditGuard;
use App\Domains\Scanning\Support\OpenPickSessionGuard;
use Illuminate\Support\ServiceProvider;

/**
 * What the scan station registers with the core domains.
 */
class ScanningServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // An order's lines stay put while a pick session is open on it.
        $this->app->singleton(OrderLineEditGuard::class, OpenPickSessionGuard::class);
    }
}
