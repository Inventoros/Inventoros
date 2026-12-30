<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Allowed download URL prefixes
    |--------------------------------------------------------------------------
    |
    | UpdateService::update($downloadUrl) used to accept any URL and
    | HTTP-fetch it into the application directory at extraction time. Any
    | future caller that wired user input into that parameter would have
    | meant "give me a URL, get RCE." The download URL is now checked
    | against this allowlist; URLs that do not start with one of these
    | prefixes are rejected before any bytes are transferred.
    |
    | The default allows the project's own GitHub release downloads. To
    | install from a mirror or fork, override INVENTOROS_UPDATE_PREFIXES
    | with a comma-separated list of HTTPS prefixes.
    |
    */

    'download_url_prefixes' => array_values(array_filter(array_map(
        'trim',
        explode(
            ',',
            (string) env(
                'INVENTOROS_UPDATE_PREFIXES',
                'https://github.com/Inventoros/Inventoros/releases/download/'
            )
        )
    ))),

    /*
    |--------------------------------------------------------------------------
    | Redirect hosts and download limits
    |--------------------------------------------------------------------------
    |
    | GitHub answers a release asset download with a 302 to short-lived
    | storage. Redirects are followed one hop at a time: every hop must be
    | https and go to one of these hosts (or to the host of the allowlisted
    | starting URL), and at most `max_redirects` hops are taken. Override the
    | hosts with INVENTOROS_UPDATE_HOSTS (comma-separated) for a mirror.
    |
    | `max_download_bytes` caps the archive while it streams to disk.
    |
    */

    'download_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(
            ',',
            (string) env(
                'INVENTOROS_UPDATE_HOSTS',
                'github.com,objects.githubusercontent.com,release-assets.githubusercontent.com,codeload.github.com'
            )
        )
    ))),

    'max_redirects' => (int) env('INVENTOROS_UPDATE_MAX_REDIRECTS', 5),

    'max_download_bytes' => (int) env('INVENTOROS_UPDATE_MAX_DOWNLOAD_BYTES', 200 * 1024 * 1024),

    /*
    |--------------------------------------------------------------------------
    | Post-install commands
    |--------------------------------------------------------------------------
    |
    | After the new files are in place, optimize:clear, migrate and optimize
    | run as `php artisan ...` in a new process so they execute only the new
    | code. `php_binary` names the PHP CLI binary when it cannot be found next
    | to the running PHP (e.g. /opt/cpanel/ea-php84/root/usr/bin/php). With
    | proc_open disabled, or run_artisan_in_subprocess off, they run in the
    | updating process instead.
    |
    */

    'run_artisan_in_subprocess' => filter_var(
        env('INVENTOROS_UPDATE_ARTISAN_SUBPROCESS', env('APP_ENV') !== 'testing'),
        FILTER_VALIDATE_BOOL
    ),

    'php_binary' => (string) env('INVENTOROS_UPDATE_PHP_BINARY', ''),

    'artisan_timeout' => (int) env('INVENTOROS_UPDATE_ARTISAN_TIMEOUT', 900),

    /*
    |--------------------------------------------------------------------------
    | Free disk space
    |--------------------------------------------------------------------------
    |
    | Before taking the site offline the updater estimates the space an update
    | needs (download, extracted package, the files the backup archives, a
    | staged copy of the largest replaced directory) and refuses to start when
    | less than this many times that is free. 0 turns the check off. Note that
    | free space is what the disk reports; a hosting account's quota can be
    | smaller.
    |
    */

    'free_space_factor' => (float) env(
        'INVENTOROS_UPDATE_FREE_SPACE_FACTOR',
        env('APP_ENV') === 'testing' ? 0 : 2.5
    ),

    /*
    |--------------------------------------------------------------------------
    | Waiting for background jobs
    |--------------------------------------------------------------------------
    |
    | Once maintenance mode starts, an update (or a restore from the backup
    | list) waits up to this many seconds for the jobs already running on
    | the database queues (imports, exports, inventory resets) to finish,
    | checking every 5 seconds. If some are still running it brings the site
    | back up and refuses, with nothing changed. 0 checks once without
    | waiting. Jobs on Redis, SQS and other queues cannot be checked: the
    | update only warns about them.
    |
    */

    'drain_seconds' => max(0, (int) env('INVENTOROS_UPDATE_DRAIN_SECONDS', 120)),

    /*
    |--------------------------------------------------------------------------
    | Updates run by the scheduler
    |--------------------------------------------------------------------------
    |
    | An update started on the Updates page is handed to the scheduler (the
    | schedule:run cron entry), which starts it within a minute in CLI PHP,
    | with no web time limit or proxy timeout. Only while the scheduler has
    | run in the last 3 minutes with the same PHP major.minor version as the
    | web server; otherwise, and with this off, the update runs in the web
    | request as before.
    |
    */

    'via_scheduler' => filter_var(env('INVENTOROS_UPDATE_VIA_SCHEDULER', true), FILTER_VALIDATE_BOOL),

    /*
    |--------------------------------------------------------------------------
    | Interrupted updates
    |--------------------------------------------------------------------------
    |
    | An update or restore records its progress in `state_file` and holds a
    | lock on `lock_file` while it runs. If its process is killed, the record
    | stays behind and `php artisan app:update --recover` (or Recover on the
    | Updates page) restores the backup it names and brings the site up. The
    | lock file sits in storage/app/temp, which backups leave out. Tests keep
    | both away from storage/app.
    |
    */

    'state_file' => env('APP_ENV') === 'testing'
        ? storage_path('framework/testing/update-state.json')
        : storage_path('app/update-state.json'),

    'lock_file' => env('APP_ENV') === 'testing'
        ? storage_path('framework/testing/update.lock')
        : storage_path('app/temp/update.lock'),

    /*
    |--------------------------------------------------------------------------
    | Extraction limits
    |--------------------------------------------------------------------------
    |
    | Bounds for downloaded release archives and backup ZIPs. The defaults
    | accommodate a full Inventoros source-code archive. Set higher if you
    | bundle large vendored assets.
    |
    */

    'max_entry_count' => (int) env('INVENTOROS_UPDATE_MAX_ENTRIES', 50000),

    'max_extracted_bytes' => (int) env('INVENTOROS_UPDATE_MAX_BYTES', 300 * 1024 * 1024),

    // Restoring a pre-update backup: backups also hold vendor/ and storage/.
    'restore_max_entry_count' => (int) env('INVENTOROS_RESTORE_MAX_ENTRIES', 500000),

    'restore_max_extracted_bytes' => (int) env('INVENTOROS_RESTORE_MAX_BYTES', 4 * 1024 * 1024 * 1024),

    /*
    |--------------------------------------------------------------------------
    | Release signature verification
    |--------------------------------------------------------------------------
    |
    | The updater downloads a release ZIP and replaces the running app's files
    | with its contents — so a tampered archive is RCE. TLS + the allowlist
    | above protect the transport and origin; this verifies the archive itself
    | against a detached Ed25519 signature.
    |
    | Each release ships `<asset>.sig` next to `<asset>.zip` containing the
    | base64 raw 64-byte signature of the archive bytes. The matching base64
    | 32-byte public key goes in INVENTOROS_UPDATE_PUBLIC_KEY; the secret key
    | lives only in the release-signing environment, never in the repo.
    |
    | `required` is true by default and FAILS CLOSED: if it is on but no public
    | key is configured, updates are refused rather than silently trusting an
    | unverified download. Operators who deliberately accept unsigned updates
    | (e.g. installing a private fork) set INVENTOROS_UPDATE_SIGNATURE_REQUIRED
    | to false.
    |
    | Tooling: `php artisan update:signing-keypair` mints a key;
    | `php artisan update:sign <file>` produces the `.sig`.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Pre-update backups kept
    |--------------------------------------------------------------------------
    |
    | Every update takes a backup (backup_pre-update_*.zip). After an update
    | succeeds, only this many of the newest are kept (never fewer than two).
    | Backups made by hand are never deleted automatically.
    |
    */

    'keep_pre_update_backups' => max(2, (int) env('INVENTOROS_UPDATE_KEEP_PRE_UPDATE_BACKUPS', 3)),

    /*
    |--------------------------------------------------------------------------
    | Database backup requirement
    |--------------------------------------------------------------------------
    |
    | Every backup (and therefore every update) must capture the database, via
    | mysqldump / pg_dump, a SQLite snapshot, or the built-in PHP dumper. If
    | none of them works the backup fails and the updater refuses to touch the
    | installation. Set this to true only if you back the database up some
    | other way and accept files-only backups.
    |
    */

    'allow_missing_database_backup' => filter_var(
        env('INVENTOROS_UPDATE_ALLOW_NO_DB_BACKUP', false),
        FILTER_VALIDATE_BOOL
    ),

    'signature' => [
        'required' => filter_var(
            env('INVENTOROS_UPDATE_SIGNATURE_REQUIRED', true),
            FILTER_VALIDATE_BOOL
        ),

        'public_key' => (string) env('INVENTOROS_UPDATE_PUBLIC_KEY', ''),

        'asset_suffix' => (string) env('INVENTOROS_UPDATE_SIGNATURE_SUFFIX', '.sig'),
    ],

];
