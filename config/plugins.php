<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Plugin upload feature flag
    |--------------------------------------------------------------------------
    |
    | Uploading a plugin grants arbitrary PHP execution inside the running
    | application: the ZIP is extracted into /plugins and the manifest's
    | main_file is require_once'd at activation time. Uploading needs an
    | administrator with the manage_plugins permission in the plugin
    | administrator organization (below), so an admin account compromise
    | becomes server RCE.
    |
    | This flag controls whether the upload endpoint is reachable at all.
    | When false (the default), POST /admin/plugins/upload returns an
    | error without writing anything. Operators who want plugin uploads
    | must set INVENTOROS_ALLOW_PLUGIN_UPLOADS=true and accept the
    | residual risk documented in SECURITY.md.
    |
    */

    'upload_enabled' => env('INVENTOROS_ALLOW_PLUGIN_UPLOADS', false),

    /*
    |--------------------------------------------------------------------------
    | Plugin administrator organization
    |--------------------------------------------------------------------------
    |
    | Plugins are installed for the whole installation and run for every
    | organization, but manage_plugins is granted per organization. So only
    | users (with manage_plugins) of ONE organization may install, update,
    | upload, activate, deactivate or delete plugins: the organization with
    | this id, or when unset, the first organization created (the one the
    | installer set up). On a single-organization install nothing changes.
    |
    | Installing, updating, uploading or activating plugin code also needs
    | an administrator; manage_plugins alone only allows deactivating and
    | deleting.
    |
    */

    'admin_organization_id' => env('INVENTOROS_PLUGIN_ADMIN_ORG'),

    /*
    |--------------------------------------------------------------------------
    | ZIP extraction limits
    |--------------------------------------------------------------------------
    |
    | Bounds for plugin ZIP archives. Defense against zip bombs and ZIPs
    | that pad with thousands of entries to chew up the filesystem.
    |
    */

    'max_entry_count' => (int) env('INVENTOROS_PLUGIN_MAX_ENTRIES', 2000),

    'max_extracted_bytes' => (int) env('INVENTOROS_PLUGIN_MAX_BYTES', 50 * 1024 * 1024),

    /*
    |--------------------------------------------------------------------------
    | Plugin signature verification
    |--------------------------------------------------------------------------
    |
    | Uploading a plugin is RCE-by-design (see above). Beyond the off-by-default
    | flag, an operator can require uploaded plugins to carry a detached Ed25519
    | signature verified against a trusted public key — so only plugins signed
    | by a key the operator controls (or an Inventoros-published registry key)
    | can be installed, even by a compromised admin session.
    |
    | This is OFF by default: there is no public Inventoros plugin registry yet,
    | and requiring signatures unconditionally would make the (already opt-in)
    | upload feature unusable for local plugin development. When `required` is
    | on it FAILS CLOSED — uploads without a valid signature are rejected. The
    | detached signature is produced with `php artisan update:sign <plugin.zip>`
    | (same Ed25519 scheme as release signing) and supplied in the `signature`
    | upload field.
    |
    */

    'signature' => [
        'required' => filter_var(
            env('INVENTOROS_PLUGIN_SIGNATURE_REQUIRED', false),
            FILTER_VALIDATE_BOOL
        ),

        'public_key' => (string) env('INVENTOROS_PLUGIN_PUBLIC_KEY', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | Signed plugin downgrades
    |--------------------------------------------------------------------------
    |
    | A signature covers only the ZIP's bytes, so any older build the key ever
    | signed verifies too. While signatures are required, an upload older
    | than the highest version of that plugin installed, updated or deleted
    | here since 3.1.5 (deleting the plugin does not reset this) is refused.
    | Set this to true only to roll a plugin back on purpose, then set it
    | back to false. Run `php artisan config:cache` (or restart the
    | container) after each change when the configuration is cached.
    |
    */

    'allow_downgrade' => filter_var(
        env('INVENTOROS_PLUGIN_ALLOW_DOWNGRADE', false),
        FILTER_VALIDATE_BOOL
    ),

];
