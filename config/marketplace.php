<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Marketplace URL
    |--------------------------------------------------------------------------
    |
    | Where Settings > Plugins > Marketplace fetches the plugin catalog and
    | downloads plugin ZIPs from. The app only ever talks to this one host,
    | over HTTPS, at /api/v1/marketplace, and never follows redirects, so the
    | value cannot be used to reach internal addresses. It must be a bare
    | https origin: no path, query, credentials or port tricks.
    |
    */

    'url' => (string) env('INVENTOROS_MARKETPLACE_URL', 'https://inventoros.com'),

    /*
    |--------------------------------------------------------------------------
    | Marketplace signing public key
    |--------------------------------------------------------------------------
    |
    | Every plugin ZIP the marketplace serves carries a detached Ed25519
    | signature (base64, 64 bytes) over a statement binding the plugin's
    | slug, version and the ZIP's sha256 (see PackageSignature in
    | app/Domains/Platform/Services/Marketplace). The app verifies it against this base64
    | 32-byte public key before extracting anything, which is why marketplace installs
    | work even when manual ZIP uploads are off, and why an older signed
    | package cannot be replayed as an update.
    |
    | The matching secret key lives only in the marketplace's environment
    | (MARKETPLACE_SIGNING_SECRET_KEY on inventoros.com). The key is minted
    | with `php artisan marketplace:keygen` on the site.
    |
    | The default below is inventoros.com's production public key (minted
    | 2026-11-24; public keys are safe to publish). Set
    | INVENTOROS_MARKETPLACE_PUBLIC_KEY only to point an install at another
    | marketplace. The app never trusts the key the marketplace advertises at
    | /api/v1/marketplace/public-key.
    |
    */

    'public_key' => (string) env('INVENTOROS_MARKETPLACE_PUBLIC_KEY', '84esZerqRR+vlERs4M7cOblGa/d95Ojq1BnYczuqdHI='),

    /*
    |--------------------------------------------------------------------------
    | Paid plugin licences (plugin_licence())
    |--------------------------------------------------------------------------
    |
    | The marketplace signs each organization's paid plugin entitlements with
    | the key above. They are refreshed in the background once they are older
    | than `entitlement_refresh_hours`, and keep counting for
    | `entitlement_grace_days` after they expire while the marketplace cannot
    | be reached. See docs/PLUGIN_DEVELOPMENT.md, "Licences for paid plugins".
    |
    */

    'entitlement_refresh_hours' => (int) env('INVENTOROS_MARKETPLACE_ENTITLEMENT_REFRESH_HOURS', 24),

    'entitlement_grace_days' => (int) env('INVENTOROS_MARKETPLACE_ENTITLEMENT_GRACE_DAYS', 14),

    /*
    |--------------------------------------------------------------------------
    | Catalog cache and download limits
    |--------------------------------------------------------------------------
    */

    'cache_seconds' => (int) env('INVENTOROS_MARKETPLACE_CACHE_SECONDS', 300),

    'timeout' => (int) env('INVENTOROS_MARKETPLACE_TIMEOUT', 20),

    'max_download_bytes' => (int) env('INVENTOROS_MARKETPLACE_MAX_DOWNLOAD_BYTES', 50 * 1024 * 1024),

];
