# Remote Sync for Craft CMS

A Craft CMS module that syncs databases and storage files between remote and local environments over SSH and rsync.

![Craft CMS 5](https://img.shields.io/badge/Craft%20CMS-5.x-e5422b.svg)
![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777bb3.svg)
![License](https://img.shields.io/badge/license-MIT-blue.svg)

---

## Agent workflow

Install the same revision on both ends. Database sync requires MySQL with Craft’s default backup and restore commands. Run from the local project root. Use the exact remote name and select `--database`, `--files` or both.

```sh
php craft remote-sync/doctor production --json
php craft remote-sync/pull production --database --dry-run --json
php craft remote-sync/pull production --database --force --json
php craft remote-sync/pull production --files --path=app --dry-run --json
```

For a push or prune, review the preview first. Set `PLAN_ID` to its `plan_id` and keep all scope options identical.

```sh
php craft remote-sync/push staging --database --dry-run --json
php craft remote-sync/push staging --database --force --expect="$PLAN_ID" --json
php craft remote-sync/prune --local --keep=5 --dry-run --json
php craft remote-sync/status "$RUN_ID" --json
```

- Use exactly one of `--dry-run` and `--force` for JSON pull, push and prune. JSON prune requires `--local` or `--remote` or both. Include the remote name only with `--remote`.
- A plan binds the operation to its endpoints, deployment, configuration and inventory. Live rows and file contents can still change. On `plan_changed`, review a new preview. A routine pull can also use `--expect`.
- Push requires `push` enabled on that remote. A target reporting `production` or `prod` also requires a remote named `production` or `prod` and top-level `'allow_production_push' => true` in local configuration. Both permissions default to off.
- JSON mode requires database backups. File deletion can only be applied interactively. Use one storage-relative `--path` per call for portability. A missing explicit path fails. Missing configured defaults appear in `plan.skipped_paths`. A files-only run needs at least one existing source.

### Reading the result

Stdout contains one JSON object with `version: 1`, `run_id`, `action` and `status`. Preview returns `planned` with a `plan` and `plan_id`. Exit 0 means a valid preview, successful check, `completed` or `unchanged`. Invalid requests return 2. Operational failures return 1. An interrupted process can return a signal exit code.

Read `error.code`, `error.step` and `next` before retrying. For example, `partial` with `database: imported` and `maintenance_failed` means the database changed. Finish maintenance before syncing files separately. Check `backup` and `cleanup_failed` for recovery and leftover artifacts. Never repeat an import to retry cleanup.

Apply saves a local receipt at `storage/.remote-sync/<run_id>.json`. Status reads the last recorded state and returns nonzero for an incomplete run. Sync locks local storage, plus remote storage for pushes and database pulls. Prune locks the sides it touches. Keep storage shared across deployments. If output is lost, check `storage/.remote-sync/active/owner` and the receipt. After `unknown` or an abandoned `running` step, verify the processes, destination and backup on both ends before clearing any matching stale lock. No automatic retries or lock expiration.

## Requirements

| | Version |
|---|---|
| Craft CMS | 5.x |
| PHP | 8.2+ with ZipArchive |
| Local tools | OpenSSH (`ssh`, `ssh-keyscan`, `ssh-keygen`), `rsync` (including stock macOS openrsync), `mysql` and `mysqldump` |
| Remote tools | SSH, `rsync`, the same database client/dump tools for your database driver, and a PHP binary that satisfies the project. If the default `php` does not, expose a versioned binary such as `php8.4` on `PATH`, or pin one with `php_binary`. A rejected pin stops the sync. |

Run `craft remote-sync/doctor` to check everything is in place.

The file preview uses `--itemize-changes` and transfers use `--progress`; rsync 3.1 is not required. For interactive enrollment of a new SSH host, use OpenSSH 8.4+ and compare the displayed SHA-256 fingerprint to one obtained independently from the server administrator. SSH aliases and explicit ports are resolved before scanning. For older clients, jump hosts or inaccessible key scans, verify and provision the host in `known_hosts` before running the sync.

---

## Installation

```bash
composer require jorisnoo/craft-remote-sync
```

Register it as a module in `config/app.php`:

```php
return [
    'modules' => [
        'remote-sync' => \Noo\CraftRemoteSync\Module::class,
    ],
    'bootstrap' => ['remote-sync'],
];
```

The `bootstrap` entry is required so the module registers its console controllers.

---

## Configuration

Copy the config file into your project and edit it:

```bash
cp vendor/jorisnoo/craft-remote-sync/src/config.php config/remote-sync.php
```

```php
<?php

use craft\helpers\App;

return [
    'remotes' => [
        'production' => [
            'host' => App::env('REMOTE_SYNC_PRODUCTION_HOST'),
            'path' => App::env('REMOTE_SYNC_PRODUCTION_PATH'),
            'push' => App::env('REMOTE_SYNC_PRODUCTION_PUSH'),
            // 'php_binary' => '/usr/bin/php8.4',
        ],
    ],

    'default' => App::env('REMOTE_SYNC_DEFAULT'),

    'paths' => ['app'],

    'exclude_paths' => ['craft-transforms'],

    'allow_production' => false,

    'timeouts' => [
        'remote' => 300,
        'transfer' => 1800,
    ],
];
```

Each remote needs a `host` (an SSH connection string, optionally `user@host:port`) and a `path` (the Craft app root on the server). For an atomic deployment, point `path` at the release parent; a `/current` symlink is detected and used automatically. Pushing is refused unless `push` is `true`.

The env var names follow `REMOTE_SYNC_{REMOTE}_{KEY}`, so a `staging` remote reads `REMOTE_SYNC_STAGING_HOST` and `REMOTE_SYNC_STAGING_PATH`.

```dotenv
REMOTE_SYNC_PRODUCTION_HOST=deploy@example.com
REMOTE_SYNC_PRODUCTION_PATH=/var/www/html
REMOTE_SYNC_PRODUCTION_PUSH=false
REMOTE_SYNC_DEFAULT=production
```

---

## Usage

Pressing Ctrl+C at the final pull, push or prune confirmation declines the plan. The command records `cancelled` and releases its locks. If cleanup fails, check the receipt before retrying.

### Pull (remote → local)

```bash
craft remote-sync/pull [remote] [--database] [--files] [--no-backup] [--discard-snapshot] [--delete] [--path=app,uploads] [--dry-run] [--force]
```

Without flags it asks which remote and what to sync, verifies the host key, probes the remote, prints the plan, and asks for confirmation. For the database it backs up your local database (`pre-pull-*`), takes a snapshot on the remote, downloads and restores it, then runs `craft up` and clears caches. For files it rsyncs each configured path.

Both directions create missing destination folders when applying a file sync. An interrupted transfer keeps the previous version of the file being copied. Files already transferred or deleted are not rolled back.

Missing configured sources are skipped. An explicit missing source fails. `storage/backups` and its descendants cannot be configured as file sync paths.

### Push (local → remote)

```bash
craft remote-sync/push [remote] [--database] [--files] [--no-backup] [--delete] [--path=app,uploads] [--dry-run] [--force]
```

Push requires the remote to have `push` enabled, asks for a typed `yes` confirmation unless `--force` is supplied, and needs an explicit scope when run non-interactively. It backs up the remote database (`pre-push-*`) before uploading and restoring your local one, then runs `craft up` and clears all caches on the remote, including page caches from plugins such as Blitz.

### Doctor

```bash
craft remote-sync/doctor [remote]
```

Checks local tools and, per remote, the host key, application path, PHP binary, rsync, database tools, and whether the backup directory is writable or can be created.

### Prune

```bash
craft remote-sync/prune [remote] [--local] [--remote] [--keep=5] [--all] [--dry-run] [--force]
```

`--keep=N` keeps the newest N of each type (`remote-sync-*`, `pre-pull-*`, `pre-push-*`) on each side. N must be a non-negative integer. Other snapshots are left alone unless `--all` is supplied, in which case they have a separate retention budget. Use `--dry-run` to inspect the selection.

---

## Backups and snapshots

Two kinds of database file are involved:

- A **transfer snapshot** (`remote-sync-*`) is the data being moved. The module attempts to remove the remote copy even if a transfer fails. With PHP's `pcntl` extension it also attempts cleanup on Ctrl+C, hangup and termination. If SSH is unavailable, the process is killed forcibly, or the machine loses power, inspect `storage/backups` and prune leftovers. A successful pull keeps the local download by default.
- A **backup** (`pre-pull-*` locally, `pre-push-*` on the remote) is a safety copy taken before a side is overwritten. It is kept, so you can roll back with `craft db/restore`.

Both live in Craft's standard `storage/backups` directory. Skip the safety backup with `--no-backup`, and delete the downloaded snapshot once it has been imported with `--discard-snapshot`. On import failure the download is retained for recovery. Prune keeps the newest five per type by default.

Sync uses Craft’s MySQL backup and restore tools. Remote Sync disables MySQL server replication history in its dumps and verifies the transfer checksum before the restore. Craft drops all destination tables first. MySQL cannot roll that back if the restore fails. Craft’s ignored table data and `maxBackups` policy apply to backups. A push removes both transfer copies on success. An uncertain remote restore keeps the remote copy for inspection.

A pull or push refuses to run when the local environment is `production`, unless you set `allow_production` to `true`.

---

## Testing

Run `composer test` for the fast suite. Run `REMOTE_SYNC_TEST_MYSQL=1 vendor/bin/pest tests/Integration` with `mysqld` and the client tools installed to test two temporary Craft consoles. The test uses a private socket, real rsync and a local substitute for SSH. It simulates project updates and cache clearing.

## Versioning

This module is maintained on separate branches for each major Craft CMS version:

| Branch | Craft CMS | PHP |
|---|---|---|
| `main` | 5.x | 8.2+ |
| `craft-4` | 4.x | 8.1+ |

```bash
# Craft 5
composer require jorisnoo/craft-remote-sync

# Craft 4
composer require jorisnoo/craft-remote-sync:dev-craft-4
```

Upgrading from 2.x? Read [UPGRADING.md](UPGRADING.md) before changing either endpoint.

---

## License

MIT — see [LICENSE](LICENSE.md) for details.

## Maintainer releases

See [RELEASING.md](RELEASING.md) for versioning, changelog entries and the release command.
