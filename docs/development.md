# Installing and developing Inventoros

## Technology Stack

| Layer | Technology |
|-------|-----------|
| Backend | Laravel 13 (PHP 8.4) |
| Frontend | Inertia.js v3 + Vue 3 + Tailwind CSS |
| Build | Vite 8 |
| Database | SQLite (dev) / MySQL 8.4+ / MariaDB 10.11+ / PostgreSQL 15+ |
| API | REST + GraphQL (Sanctum auth) |
| Testing | PHPUnit + Playwright |
| Architecture | Multi-tenant, plugin-ready |

## Requirements

- PHP 8.4.1 or newer (8.4 and 8.5)
- Composer 2.x
- Node.js 20.19+ or 22.12+ and npm (Vite 8)
- Safari 16.4+, Chrome/Edge 111+, or Firefox 128+ for the web interface ([Tailwind CSS 4 browser requirements](https://tailwindcss.com/docs/compatibility))
- MySQL 8.4+, MariaDB 10.11+ or PostgreSQL 15+ (SQLite for development)
- Redis (optional, recommended for production queues)

## Installation

On a Linux server, install with one command (it sets up Docker, generates secrets and starts everything):

```bash
curl -fsSL https://inventoros.com/install.sh -o install.sh
less install.sh
sudo bash install.sh
```

Docker Compose, Coolify, cloud servers, cPanel and manual installs are covered in the [installation guides](https://inventoros.com/docs/getting-started). The steps below are for development.

> **Upgrading from 1.0.x?** The in-app updater in 1.0.x cannot install 2.0.0 (or any release), so upgrade by hand once by following [UPGRADE.md](../UPGRADE.md). From 2.0.0 on, the updater works again.

### Quick Start

To work on Inventoros, clone the repository. (To run it without git, `composer create-project inventoros/inventoros` downloads the same application without the test suites; see [Install with Composer](https://inventoros.com/docs/installation-composer).)

```bash
git clone https://github.com/Inventoros/Inventoros.git
cd Inventoros

composer install
cp .env.example .env
php artisan key:generate

php artisan migrate
npm install && npm run build

php artisan serve
```

### Development Setup

```bash
# Run all dev services (server, queue, logs, vite) concurrently
composer dev

# Or run individually
php artisan serve       # Application server
npm run dev             # Vite dev server with HMR
php artisan queue:work  # Queue worker
```

## Configuration

1. Copy `.env.example` to `.env` and configure:
   - Database credentials (`DB_*`)
   - Application URL (`APP_URL`)
   - Mail settings (for notifications)
   - Queue driver (recommend `redis` for production)

   - With SQLite, the database runs in write-ahead-log mode (`DB_SQLITE_JOURNAL_MODE=wal`) with IMMEDIATE transactions (`DB_SQLITE_TRANSACTION_MODE`) and a 5 second busy timeout (`DB_SQLITE_BUSY_TIMEOUT`, in milliseconds), so a queue worker and web requests can write at the same time without "database is locked" errors. WAL does not work when the database file is on a network file system (NFS, SMB): set `DB_SQLITE_JOURNAL_MODE=delete` there. `DB_SQLITE_SYNCHRONOUS` defaults to `normal`. Stop the queue worker and `composer dev` before `php artisan migrate:fresh`, `db:wipe` or restoring a backup: each replaces or empties the database file, which a connection still open in WAL mode does not expect.

2. Run `php artisan migrate` to create the database schema

3. Run `npm run build` for production assets

4. Run the scheduler (`* * * * * php artisan schedule:run` in cron); it is required. It also processes the queue every minute, which is enough on shared hosting; on a VPS run a worker (`php artisan queue:work`) as well. Scheduled reports, cycle counts, shipment tracking, emails and webhooks depend on them. See the [cPanel](site/sections/installation-cpanel.md) and [VPS](site/sections/installation-vps.md) guides.

## Testing

```bash
# Run all tests
composer test

# Run specific suites
php artisan test --testsuite=Feature
php artisan test --testsuite=Unit

# Run E2E tests
npm run test:e2e
```

## CLI Commands

```bash
php artisan app:update --check        # Check for updates
php artisan app:update                # Perform update with backup
php artisan app:update --backup       # Create manual backup
php artisan app:update --list-backups # List backups
php artisan app:update --restore=file # Restore from backup (add --force with --no-interaction)
```

`app:update` exits 0 when it did what was asked or there was nothing to do, 1 when it failed, and 2 when the updater refused to start (another update or restore running, one to recover first, too little disk space).
