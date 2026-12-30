Inventoros has a built-in updater so you can apply new releases from the admin panel, and it verifies that each release is signed before installing it. This section covers updating, the signature model, and backups.

## Upgrading from 1.0.x to 2.0.0

Every 1.0.x install must be upgraded by hand once. The updater in 1.0.8 and earlier cannot install any release, because GitHub serves release downloads through a redirect that it refuses. Back up (and check the database backup), replace the files from the release package or check out the tag, run `php artisan optimize:clear`, preview with `php artisan migrate --pretend --force` on MySQL or PostgreSQL (without `--force` it waits at a confirmation prompt), migrate, and add the scheduler cron entry. The full steps are in [UPGRADE.md](https://github.com/Inventoros/Inventoros/blob/main/UPGRADE.md) in the Inventoros repository. From 2.0.0 on, the updater below installs new releases again.

The license changes with this upgrade: Inventoros is licensed under AGPL-3.0-only, while releases up to and including 1.0.8 remain under MIT.

## Updating from the admin panel

To update an existing installation, sign in as an administrator and open Settings, then Updates (the System Update page at `/admin/update`). Updates and backups affect the whole installation, so only administrators with the `manage_organization` permission in the installation's administrator organization (`INVENTOROS_PLUGIN_ADMIN_ORG`, or the first organization when unset) can use this page. The updater checks for the latest published release, shows you the current and available versions, and applies the update in place. The page reuses GitHub's answer for an hour (a failed lookup for five minutes) and gives up on GitHub after 10 seconds; **Check for updates** asks GitHub again straight away, and an update always looks the release up afresh.

The page also shows the PHP version of the web server and the one the scheduler (the `schedule:run` cron entry) last ran with. On shared hosting the cron entry often runs another PHP binary than the website; when the two differ in their minor version (8.3 and 8.4, say), the page warns you. Point the cron entry at the same PHP version as the site.

When the scheduler is running (it ran in the last 3 minutes, with the same PHP minor version as the website), **Install update** hands the update to it instead of running it in your browser's request: the scheduler starts it within a minute in command-line PHP, which has no web time limit and no proxy in between. The page follows it as below. If the scheduler has not started it after 3 minutes (a cron entry that runs the heartbeat but cannot run commands, say), the page withdraws the request and runs the update in its own request once, and says so. With a stale heartbeat, differing PHP versions, a scheduler running as another system user than the website (where PHP can tell), the site already in maintenance mode, or `INVENTOROS_UPDATE_VIA_SCHEDULER=false`, the update runs in the request as before. The bypass secret of a waiting update is kept in `storage/app/temp/update-request.secret` (readable only by its owner) until the scheduler has put the site into maintenance mode, then deleted. If the scheduler cannot read that file, it does not start the update (it records `request_secret_missing` in the result and the security log, and the site stays up), and the page runs the update in its own request instead. While an update waits, another update or a restore is refused. The Updates page shows a waiting update, with a **Withdraw** button once it has waited 3 minutes; `php artisan app:update --discard` withdraws it too. A request still waiting after 5 minutes was never picked up: it is withdrawn the next time an update or restore starts, the scheduler looks, or the Updates page is loaded, so it never blocks updates for good. The update is recorded as `update.started` with `requested_by`, the user who asked for it. Messages of an update the scheduler runs (the result the page shows) are in the site's default language, not the language of the admin who asked for it.

An update runs in this order:

1. Download the release package (`inventoros-cpanel-<version>.zip`) and its signature, verify the signature, extract it to a temporary folder and check the package (version, layout, supported PHP range). A bad package is refused while the site is still up.
2. Check there is enough free disk space for the backup and the new files (about 2.5 times what the update needs; `INVENTOROS_UPDATE_FREE_SPACE_FACTOR` changes the margin and `0` turns the check off). If there isn't, the update is refused with the amounts needed and free, and the site stays up.
3. Put the site in maintenance mode, wait for background jobs that are already running to finish (see [Running background jobs](#running-background-jobs)), and take a backup (see [Automatic backups](#automatic-backups)). Before this step the page shows a maintenance bypass link: open it to keep reaching the Updates page while the rest of the site shows the maintenance page.
4. Replace the application files, clear the caches, run the database migrations, rebuild the caches and signal queue workers to restart.
5. Bring the site back up.

If any step after the backup fails (replacing files, migrating or caching), the updater restores the backup, files and database, and reports that the previous version was put back. If the restore fails too, the site stays in maintenance mode and the message names the backup to restore by hand. Only one update can run at a time. The update keeps running if you close the browser tab or lose the connection.

While an update, restore or recovery runs, the page asks the server every 3 seconds how far it has got (`GET /admin/update/status`, for the same administrators) and lists the steps as they happen. A proxy that closes the long request early (Cloudflare after 100 seconds, nginx's `proxy_read_timeout` after 60) therefore no longer shows "Update failed" while the server is still working: the page keeps following the run and shows its real outcome. Once maintenance mode starts, the page opens the bypass link by itself to keep getting through. If there is still no outcome after 30 minutes, it says the connection was lost and shows the bypass link. The last outcome is kept in `storage/app/update-result.json` and the steps of the current run in `storage/app/temp/update-progress.log`, both without server paths and never holding the bypass secret.

On MySQL and MariaDB, an upgrade from a release before 1.0.7 that finds a stock bin (a product at a storage location) with a negative quantity sets it to 0, because the quantity column no longer accepts negative values; before, the upgrade stopped with an error. Each such bin is written to the application log (on Docker, the app container's output: `docker compose logs app`, kept only until the container is recreated) as a warning ("Stock bin quantity was negative") with the bin, organization, product, location and old quantity: recount those products at those locations.

### Running background jobs

Maintenance mode stops queue workers from starting new jobs, but a job that is already running (an import, an export, an inventory reset) would keep writing while the backup is taken and the files and database are replaced. So once the site is in maintenance mode, an update, and a restore from the backup list, waits for those jobs: it checks every 5 seconds for up to 2 minutes (`INVENTOROS_UPDATE_DRAIN_SECONDS`; `0` checks once without waiting). If jobs are still running after that, it brings the site back up, changes nothing (no backup is taken) and says how many background jobs are still running; try again in a few minutes. The refusal is recorded as `update.failed` in the activity log, and `php artisan app:update` exits with 2.

A job counts as running while a worker has it reserved on the database queue, for at most the queue's `retry_after` (660 seconds for ordinary jobs, `DB_QUEUE_RETRY_AFTER`; 1200 seconds for inventory resets). A reservation left by a worker that was killed is older than that and does not block the update: the queue hands that job out again anyway. An inventory reset counts while it is running and was updated in the last 1200 seconds. Recover, and the restore an update runs when it fails, never wait. Jobs on Redis, SQS or another queue driver cannot be checked: the update goes ahead and warns that it did not wait for them, so stop those workers yourself before updating if a long job may be running.

### Interrupted updates

The updater records its progress in `storage/app/update-state.json`. If the host stops the update partway (a request time limit or a memory limit, for example), the record stays behind, the site stays in maintenance mode, and new updates are refused until it is dealt with:

- If the site is still in maintenance mode, open the Updates page through the bypass link and choose **Recover**, or run `php artisan app:update --recover`. Recover puts back the backup taken before the update (files and database) if the update had already started changing things, then brings the site back up.
- If the site is already running again (someone repaired it by hand), Recover refuses, because restoring the pre-update backup would replace everything entered since. Choose **Discard record** on the Updates page, or run `php artisan app:update --discard`. To restore the pre-update backup anyway, run `php artisan app:update --recover --force`.
- An update or restore killed before it changed anything (during the download, say) leaves no record to recover and does not block the next one: the next update or restore notices the killed run is gone and goes ahead.
- If Recover says an update is still running although none is, the server's file system cannot lock files and the killed update still holds the update lock, which lasts three hours. Run `php artisan cache:clear` and recover again. On such a server an update killed before it changed anything also blocks the next update for up to three hours, unless you clear the cache the same way.

Restoring a backup from the list also clears the record and brings the site back up.

You can run the same update from the command line with `php artisan app:update` (`--check` only reports whether a newer release exists). It exits with 0 when it did what was asked or there was nothing to do, 1 when it failed (including when GitHub could not be reached), and 2 when it refused to start because another update or restore is running, an unfinished one has to be recovered first, there is not enough free disk space, background jobs were still running, an update was waiting for the scheduler, or Recover found the site running again. `php artisan app:update --run-requested` runs an update handed to the scheduler, if one is waiting, and does nothing otherwise; the scheduler runs it every minute. `--restore` asks for confirmation; with `--no-interaction` add `--force`, or it exits with 1 and restores nothing.

Each update, backup and restore is recorded in the activity log as a security event: `update.started`, `update.finished` and `update.failed` (with the versions, the backup taken and, for a failure, the kind of error, its message with server paths shortened to `storage/...` or relative paths, and whether the backup was put back; the full message is in the application log), `backup.created`, `backup.restored`, `backup.restore_failed` and `backup.deleted` (with the backup's file name). An event from the Updates page names the administrator; one from `php artisan app:update` has no user and `via: console`, and is recorded in the installation's administrator organization. A restore, and a recovery that puts a backup back, is recorded after the database has been restored, so the entry survives it.

The updater downloads and unpacks each release in `storage/app/temp` and deletes those files when it finishes, whether the update succeeded, failed or was rolled back. Leftovers more than a day old (for example from an update that was interrupted) are removed when the next update or backup starts, and the scheduler removes them nightly. To remove them now, run `php artisan update:clean-temp` (`--dry-run` lists what it would delete, `--older-than=24` keeps anything newer than 24 hours). It only deletes the updater's own files and does nothing while an update or restore is running, however long it takes.

On Docker, do not use the in-app updater: the files it replaces are lost when the container is recreated. Pull the new image instead, as described in [Install with Docker](installation-docker#updating).

The updater rebuilds the caches itself. If you run a manual install (cPanel, or a VPS installed from git or [with Composer](installation-composer)), you can also re-cache yourself:

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

## Failed background jobs

A queued job (an email, a webhook, an export or import) that fails for good is kept in the `failed_jobs` table. Open Settings, then **Failed jobs** (`/settings/failed-jobs`) to see them; the dashboard warning about failed jobs links there too. The table holds the jobs of every organization, so only the administrators who can use the Updates page can open it.

Each row shows the job's name, connection and queue, when it failed and the first line of the error, with email addresses, the path and credentials of links, the query values of database errors and server paths left out. The job's contents (recipients, message text) are never shown; the full error is in the application log.

- **Retry** puts the job back on its queue.
- **Retry all** does the same for the jobs that can be retried, up to 50 at a time (fewer on a slow server). The page says how many are left; click it again for the next batch.
- **Delete** removes the job for good.

A job whose class no longer exists, for example one that came from a plugin that has been removed, cannot be retried; delete it. A failed product or order import cannot be retried either, because it deletes its uploaded file: import the file again, then delete the row. Retries and deletions are recorded in the activity log (`queue.failed_job_retried`, `queue.failed_job_deleted`). Failed jobs are deleted after 30 days (`QUEUE_FAILED_PRUNE_HOURS` in `.env`).

The page lists failed jobs kept in the database, which is the default. With another `QUEUE_FAILED_DRIVER`, use `php artisan queue:retry` on the server.

## Signed releases

Releases ship with a detached Ed25519 signature alongside the archive (an `<asset>.zip.sig` file next to the `.zip`). Before extracting anything, the updater downloads the signature and verifies the archive bytes against the configured public key. If verification fails, the update is refused and nothing is written.

Signature verification is required by default and fails closed. If no public key is configured, updates are refused rather than installed unverified. The `.env.example` ships with the official Inventoros release-signing public key already set:

```bash
INVENTOROS_UPDATE_PUBLIC_KEY=dtH972Sp6dfKcdT/NqdXOeBGSrTOfBHxJbdZ3UfRN24=
```

To make the requirement explicit (or re-enable it after disabling), set:

```bash
INVENTOROS_UPDATE_SIGNATURE_REQUIRED=true
```

You can set `INVENTOROS_UPDATE_SIGNATURE_REQUIRED=false` to install unsigned builds, but this is not recommended. The matching secret key never leaves the Inventoros CI; only the public key is distributed.

If you install from a fork or mirror, override the download allowlist so the updater accepts your release URLs:

```bash
INVENTOROS_UPDATE_PREFIXES=https://github.com/Inventoros/Inventoros/releases/download/
```

Updates from URLs that do not start with one of these prefixes are rejected before any bytes are downloaded.

Generate your own signing keypair (for self-built releases) with:

```bash
php artisan update:signing-keypair
```

This prints a public key (for `INVENTOROS_UPDATE_PUBLIC_KEY`) and a secret key. Keep the secret key out of your repository and your `.env` that ships with the app; it belongs only in your build pipeline. There, with the secret key in `INVENTOROS_UPDATE_SECRET_KEY`, sign a release archive with:

```bash
php artisan update:sign inventoros-cpanel-2.0.0.zip
```

This writes `inventoros-cpanel-2.0.0.zip.sig` next to the archive; upload both to the release.

The Sodium PHP extension must be enabled for signature verification to work.

## Automatic backups

The updater takes a backup before it changes any files or the database, and you can take one yourself from Settings, then Updates (or with `php artisan app:update --backup`). `php artisan app:update --list-backups` lists them. Backups are ZIP files in `storage/app/backups` holding the application files (including `vendor/` and the web root) and the database. They leave out `storage/app/temp` and the regenerable `storage/framework/cache`, `storage/framework/sessions` and `storage/framework/views` folders. The backup an update takes is named `backup_pre-update_<date>.zip` and leaves out `storage/logs` and `storage/app/private/exports` as well, since a restore never puts `storage/` back. After an update succeeds, only the three newest pre-update backups are kept (`INVENTOROS_UPDATE_KEEP_PRE_UPDATE_BACKUPS`, never fewer than two); each one deleted is recorded as `backup.deleted` with `reason: pre_update_retention`. The newest backup, the one an unfinished update or restore needs for Recover, and backups you take yourself are never deleted automatically; remove the ones you no longer need from the Updates page. A backup started from the Updates page keeps running if the browser is closed or the request takes longer than PHP's usual time limit (up to 10 minutes). The database is dumped to a loose `database_<date>.sql` (or `.sqlite`) file first and moved into the archive at the end; if a backup is cut off in between, that loose dump is deleted when the next update or backup starts once it is a day old. The database is captured the best way available:

| Database | Method |
|---|---|
| MySQL / MariaDB | `mysqldump`, or the built-in PHP dump when `exec()` is disabled or `mysqldump` is missing |
| PostgreSQL | `pg_dump`, or the built-in PHP dump |
| SQLite | a consistent snapshot of the database file, or the built-in PHP dump |

The built-in PHP dump includes the table structure as well as the rows, so restoring it after a failed migration puts the previous schema back. The method used is shown after each backup and written to the log.

If no method can back up the database, the backup fails and the updater stops without changing anything. To accept a files-only backup (for example when you back up the database some other way), set `INVENTOROS_UPDATE_ALLOW_NO_DB_BACKUP=true`.

## Security events outside the database

Restoring a backup replaces the activity log with the backup's copy, so security entries made after that backup are gone from the database. Every security event (not only the update and backup ones) is therefore also written to the application log, as a `Security event` line at warning level with the event, the organization, the subject, the actor, the IP address and the same properties. Sign-ins and other routine events are included, so expect one such line for each.

- Each event stores `actor_id`, `actor_email` and `actor_name` in its properties, so it stays attributed after the account is deleted. An event from a command or a queued job also stores `os_user` and `host`, the operating system account and machine it ran on.
- On Docker the application log goes to the container output (`docker compose logs`), which a restore does not touch. Ship it to a log collector to keep it when containers are recreated.
- On cPanel and manual installs the default is `storage/logs/laravel.log`, on the same machine as the database. Restoring a backup in Inventoros leaves `storage/` alone, but putting back your own file snapshot of `storage/` replaces the log too, and anyone who can write to the server can edit it. To keep the trail elsewhere, point `LOG_CHANNEL` or `LOG_STACK` at `syslog`, `papertrail` or another remote channel.
- `LOG_LEVEL` set to `error` or higher drops these lines.
- The lines contain names, email addresses and IP addresses; include the log in your retention and access rules.
- Clearing a lockout from the command line is recorded too: `auth.sign_in_unlocked` or, with `--portal`, `portal.sign_in_unlocked` for `inventoros:unlock-sign-in`, and `two_factor.unlocked` for `inventoros:2fa-unlock`. An email with no account is written to the application log only.

## Manual backups

For your own backups, capture at least two things:

- The database. For MySQL or MariaDB: `mysqldump -u USER -p DBNAME > inventoros-backup.sql`. For PostgreSQL: `pg_dump -U USER DBNAME > inventoros-backup.sql`.
- The application files, especially `.env` and the `storage/` directory (uploaded files and logs).

A quick file snapshot on a VPS:

```bash
tar -czf inventoros-files-backup.tar.gz /var/www/inventoros/.env /var/www/inventoros/storage
```

## Restoring

To restore after a failed update, put back your file snapshot and reload the database dump:

```bash
mysql -u USER -p DBNAME < inventoros-backup.sql        # MySQL / MariaDB
psql -U USER -d DBNAME -f inventoros-backup.sql        # PostgreSQL
```

Backups made by the updater are restored from Settings, then Updates (Restore next to the backup), or with `php artisan app:update --restore=<backup file name>`. A restore puts the files back and replays the database the same way it was captured, with the site in maintenance mode while it runs.

Then re-cache configuration, routes, and views as shown above. Because migrations run forward during an update, restoring the matching database dump alongside the matching code version keeps the two consistent.
