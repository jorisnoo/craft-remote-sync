# Upgrading

## 2.x to 3.0

1. Check both endpoints before changing dependencies. Database sync requires Craft 5, MySQL, `mysql`, `mysqldump`, PHP ZipArchive and the default Craft backup and restore commands. PostgreSQL, MariaDB servers and custom dump or restore commands are unsupported.
2. Pause scheduled syncs. Upgrade `jorisnoo/craft-remote-sync` to `^3.0` on both ends. If another package such as `jorisnoo/craft-modules` requires 2.x, first update that dependency to a compatible release. Keep the existing module registration.
3. Update unattended commands to pass the exact remote and `--database`, `--files` or both. For a single folder, use `--files --path=app`. A missing explicit path fails. Applying `--delete` requires an interactive terminal.
4. Keep production pushes disabled unless intended. A production target needs a remote named `production` or `prod` with `push` enabled and top-level `'allow_production_push' => true` in local configuration. The separate `allow_production` flag controls running the command from production.
5. Run the checks and preview a pull. A database restore drops all destination tables, so review the source, target and backup before applying.

```sh
php craft remote-sync/doctor staging --json
php craft remote-sync/pull staging --database --dry-run --json
```

JSON mode requires backups. Choose exactly one of `--dry-run` or `--force`. For push and prune, review the preview and pass its `plan_id` as `--expect` on apply.

Keep `storage/.remote-sync` private and shared across releases on each host. After a disconnect, check `php craft remote-sync/status <run_id> --json` and inspect the destination before retrying or clearing a lock. If the import succeeded but `craft up` failed, finish the update before syncing files separately. See the [agent workflow](README.md#agent-workflow).

## 2.0.0 to 2.0.1

The internals were rewritten into a layered architecture, and two commands were
added (`doctor`, `prune`). The command names (`remote-sync/pull`,
`remote-sync/push`) are unchanged, but the config schema and some behavior changed.

### Config changes

Update `config/remote-sync.php`:

| 2.0.0 | 2.0.1+ |
|---|---|
| `pushAllowed => true` | `push => true` |
| `timeouts.createSnapshot`, `timeouts.download`, `timeouts.upload`, `timeouts.fileSync` | `timeouts.remote` (short commands) and `timeouts.transfer` (data transfers) |
| env vars `REMOTE_SYNC_HOST`, `REMOTE_SYNC_PATH`, `REMOTE_SYNC_PUSH_ALLOWED` | per-remote `REMOTE_SYNC_{REMOTE}_{KEY}`, e.g. `REMOTE_SYNC_PRODUCTION_HOST` |

New keys:

- `default` — the remote used when none is given and more than one is configured.
- `allow_production` — pull and push refuse to run in a production environment unless this is `true`.
- `php_binary` (per remote, optional) — pin a PHP binary and skip auto-detection.

The default `paths` is now `['app']` and `exclude_paths` is `['craft-transforms']`. Placeholder hosts (`your-server`, `example.com`) are rejected, so replace the examples with real values.

### Command changes

- Scope is chosen with `--database` and/or `--files`, or interactively (multi-select). The previous `database` / `files` / `both` prompt is gone.
- New flags: `--no-backup`, `--discard-snapshot` (pull only; the downloaded snapshot is otherwise kept), `--delete`, `--path=a,b`, `--dry-run`.
- File deletion is opt-in. Rsync no longer deletes local or remote files unless you pass `--delete`; the plan preview shows what it would remove.
- `push` asks for a typed `yes` unless `--force` is supplied, requires the remote's `push` to be `true`, and needs an explicit `--database`/`--files` scope when run non-interactively.
- The ad-hoc `push --remoteHost=... --remotePath=...` remote was removed. Define the target in `config/remote-sync.php` instead.
- Production is guarded by `allow_production`. The previous behavior of hiding the remote whose name matched the current environment was removed.

### New commands

- `craft remote-sync/doctor [remote]` — checks local tools and, per remote, the host key, application path, PHP binary, and rsync.
- `craft remote-sync/prune [remote] [--local] [--remote] [--keep=5] [--all] [--dry-run]` — deletes old snapshots created by this module.

### Programmatic API

The `remoteSyncService` module component and `Module::getRemoteSyncService()` were
removed. If you called them directly, use the classes under
`Noo\CraftRemoteSync\Remotes`, `Snapshots`, and `Sync` instead.
