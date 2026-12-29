<?php

namespace Noo\CraftRemoteSync\Sync;

use Craft;
use Noo\CraftRemoteSync\Process\ProcessResult;
use Noo\CraftRemoteSync\Process\ProcessRunner;
use Noo\CraftRemoteSync\Remotes\Connection;
use Noo\CraftRemoteSync\Remotes\Probe;
use Noo\CraftRemoteSync\Remotes\RemoteInfo;
use Noo\CraftRemoteSync\Snapshots\Inventory;
use Noo\CraftRemoteSync\Snapshots\Snapshots;
use Noo\CraftRemoteSync\Support\CleanupStack;
use RuntimeException;
use Throwable;

/** Both directions execute the same ordered stages with one destination. */
final class SyncRunner
{
    private bool $push;
    private array $local = [];

    public function __construct(
        private Run $run,
        private SyncRequest $request,
        private Connection $connection,
        private RemoteInfo $info,
        private Rsync $rsync,
        private Snapshots $snapshots,
        private array $config,
        private ProcessRunner $process,
    ) {
        $this->push = $request->direction === Direction::Push;
    }

    public function prepare(bool $preview, ?string $expect): SyncPlan
    {
        $info = $this->info;
        $request = $this->request;
        $remote = $this->connection->remote;
        $environment = $info->details['environment'] ?? null;
        $this->run->result += [
            'source' => $this->push ? 'local' : $remote->name,
            'target' => $this->push ? $remote->name : 'local',
            'database' => $request->database ? 'not_started' : 'not_requested',
            'files' => $request->files ? 'not_started' : 'not_requested',
        ];
        if (!$info->hasRsync) {
            throw new SyncFailure('missing_rsync', 'Install rsync on the remote.');
        }
        if (($this->push || $request->database) && (!is_string($environment) || $environment === '')) {
            throw new SyncFailure('incompatible_remote', 'Update remote-sync on both endpoints to verify the environment.');
        }
        if ($this->push && in_array(strtolower($environment), ['production', 'prod'], true)
            && (!in_array(strtolower($remote->name), ['production', 'prod'], true) || ($this->config['allow_production_push'] ?? false) !== true)) {
            throw new SyncFailure('production_refused', 'Production requires an explicitly named production target and allow_production_push.');
        }
        if (!$preview) {
            $this->run->lock(true, ($this->push || $request->database) ? $this->connection : null, $info->storagePath());
            $this->recheck();
        }
        $db = null;
        if ($request->database) {
            $this->local = Inventory::capture();
            if (($info->details['driver'] ?? null) !== 'mysql' || ($info->details['protocol'] ?? null) !== 1
                || empty($info->details['database_id']) || !is_array($info->details['tables'] ?? null)) {
                throw new SyncFailure('unsupported_driver', 'Craft requires MySQL and compatible remote-sync on both endpoints.');
            }
            if (!$info->backupDirWritable || array_diff(RemoteInfo::DB_TOOLS['mysql'], $info->dbTools)) {
                throw new SyncFailure('missing_prerequisite', 'Check remote MySQL tools and backup directory with remote-sync/doctor.');
            }
            if (!$this->process->run('command -v mysql && command -v mysqldump', 10)->successful()) {
                throw new SyncFailure('missing_prerequisite', 'Install mysql and mysqldump locally before syncing the database.');
            }
            [$source, $target] = $this->push ? [$this->local, $info->details] : [$info->details, $this->local];
            if (empty($source['tables'])) {
                throw new SyncFailure('empty_source', 'The source has no tables. Verify the database connection.');
            }
            $db = ['driver' => 'mysql', 'drop' => $target['tables'], 'replace' => $source['tables'],
                'ignored_data' => $source['ignored_data'] ?? [], 'maintenance' => ['up', 'clear-caches/all']];
        }
        $paths = $request->paths;

        $planner = new Planner($info, $this->rsync);
        $plan = $this->push
            ? $planner->push($request->database, $request->files, $request->backup, $request->delete, $paths)
            : $planner->pull($request->database, $request->files, $request->backup, $request->keepSnapshot, $request->delete, $paths);
        $skipped = array_values(array_diff($request->paths, $plan->paths));
        if ($skipped && $request->requested) {
            throw new SyncFailure('source_missing', 'A requested source path does not exist. Check --path.');
        }
        if (!$plan->database && !$plan->paths) {
            throw new SyncFailure('source_missing', 'No configured source directories exist.');
        }
        $this->run->plan([
            'remote' => $remote->name, 'environment' => $environment,
            'release' => $info->release,
            'database' => $db, 'backup' => $plan->database && $plan->backup,
            'keep_snapshot' => $plan->database && $plan->keepSnapshot,
            'paths' => $plan->paths, 'skipped_paths' => $skipped,
            'changes' => array_map(static fn (FileChanges $changes) => [
                'transfers' => $changes->transferCount(), 'deletions' => $changes->deletionCount(),
            ], $plan->fileChanges),
            'transfers' => $plan->totalTransfers(),
            'delete' => $plan->delete,
            'deletions' => $plan->delete ? $plan->totalDeletions() : 0,
        ], [
            $remote, $info, $this->local, $request, $plan->fileChanges, $plan->fileExcludes,
            $this->config['exclude_paths'] ?? [], Craft::$app->getPath()->getStoragePath(false)
        ], $expect);

        return $plan;
    }

    private function recheck(): void
    {
        if ((new Probe())->run($this->connection) != $this->info) {
            throw new SyncFailure('plan_changed', 'Remote deployment or inventory changed. Preview again.');
        }
    }

    public function execute(SyncPlan $plan): void
    {
        $cleanup = new CleanupStack();
        try {
            if ($plan->database) {
                $this->database($plan, $cleanup);
            }
            if ($plan->paths) {
                // Imports may change the inventory. The deployment must still match.
                $current = (new Probe())->run($this->connection);
                if ($current->workingPath !== $this->info->workingPath || (!$plan->database && $current != $this->info)) {
                    throw new SyncFailure('plan_changed', 'Remote deployment changed. Preview the file scope again.');
                }
            }
            if ($this->request->files && !$plan->paths) {
                $this->run->result['files'] = 'skipped';
            }
            $filesChanged = false;
            foreach ($plan->paths as $path) {
                $local = Craft::$app->getPath()->getStoragePath().'/'.$path;
                if ($this->push && !is_dir($local)) {
                    throw new SyncFailure('source_missing', 'A source directory disappeared. Review the file plan again.');
                }
                $filesChanged = $filesChanged || !is_dir($local);
                if (!$this->push && !is_dir($local) && !mkdir($local, 0755, true) && !is_dir($local)) {
                    throw new RuntimeException('Cannot create the destination directory.');
                }
                $this->run->result['files'] = 'in_progress';
                $this->run->start('files:'.$path, "Syncing storage/{$path}", true);
                $remote = $this->info->storagePath()."/{$path}";
                // Portable rsync creates only the final directory.
                if ($this->push && str_contains($path, '/')) {
                    $this->check(
                        $this->connection->run('mkdir -p '.escapeshellarg(dirname($remote))),
                        'transfer_failed',
                        'Check the remote storage directory and permissions before retrying only the file scope.'
                    );
                }
                $result = $this->rsync->transfer(
                    $plan->direction,
                    $remote.'/',
                    rtrim($local, '/').'/',
                    $plan->fileExcludes[$path] ?? [],
                    $plan->delete,
                    itemize: $this->run->json
                );
                $this->check($result, 'transfer_failed', 'Inspect the destination files and retry only the file scope.');
                $filesChanged = $filesChanged || !$this->run->json || trim($result->output()) !== '';
            }
            if ($plan->paths) {
                $this->run->result['files'] = $filesChanged ? 'synced' : 'unchanged';
            }
            $this->run->success(!$plan->database && !$filesChanged ? 'unchanged' : 'completed');
        } finally {
            $outcome = $cleanup->run();
            foreach ($outcome['failed'] as $item => $message) {
                $this->run->result['cleanup_failed'][] = $item;
            }
        }
    }

    private function database(SyncPlan $plan, CleanupStack $cleanup): void
    {
        $name = $plan->snapshotName;
        $backup = $plan->backupName;
        $snapshots = $this->snapshots;
        if ($plan->backup) {
            $this->run->result['backup'] = [
                'side' => $this->push ? 'remote' : 'local',
                'name' => $backup.'.sql.zip', 'verified' => false,
            ];
            $this->run->start('backup', 'Backing up the destination');
            // A failed native backup can leave both the raw SQL and an incomplete ZIP.
            $cleanup->push('incomplete:'.$backup, function () use ($snapshots, $backup) {
                if ($this->push) {
                    if (!$snapshots->deleteRemote($backup)->successful()) {
                        throw new RuntimeException('Failed to remove incomplete remote backup.');
                    }
                } else {
                    Snapshots::deleteLocal($backup);
                }
            });
            if ($this->push) {
                $this->check($snapshots->createRemote($backup, zip: true), 'backup_failed', 'Remote backup failed.');
                $path = $snapshots->remotePath($backup).'.zip';
                $this->check(
                    $this->connection->run(escapeshellarg($this->info->phpBinary).' -r '.escapeshellarg(Snapshots::ZIP_CHECK).' '.escapeshellarg($path), $this->connection->transferTimeout()),
                    'backup_failed',
                    'Remote backup verification failed.'
                );
            } else {
                $path = $snapshots->createLocal($backup, zip: true);
                $this->check($this->process->run([PHP_BINARY, '-r', Snapshots::ZIP_CHECK, $path], $this->connection->transferTimeout()), 'backup_failed', 'Local backup verification failed.');
            }
            $cleanup->forget('incomplete:'.$backup);
            $this->run->result['backup']['path'] = $path;
            $this->run->result['backup']['verified'] = true;
        }

        $this->run->result['transfer_name'] = $name;
        $this->run->start('dump', 'Creating the source snapshot');
        $cleanup->push('remote:'.$name, function () use ($snapshots, $name) {
            if (!$snapshots->deleteRemote($name)->successful()) {
                throw new RuntimeException('Remote cleanup failed.');
            }
        });
        $cleanup->push('local:'.$name, static function () use ($name) {
            if (is_file(Snapshots::localPath($name)) && !Snapshots::deleteLocal($name)) {
                throw new RuntimeException('Local cleanup failed.');
            }
        });
        if ($this->push) {
            $snapshots->createLocal($name);
            Snapshots::sanitize(Snapshots::localPath($name));
        } else {
            $this->check($snapshots->createRemote($name), 'dump_failed', 'Remote snapshot creation failed.');
        }

        $this->run->start('transfer', 'Transferring and verifying the snapshot');
        $this->check(
            $this->push ? $snapshots->upload($name) : $snapshots->download($name),
            'transfer_failed',
            'Snapshot transfer failed. Check rsync and free space.'
        );
        if (!$this->push && !$snapshots->verifyIntegrity($name)) {
            throw new SyncFailure('corrupt_snapshot', 'Empty transfer snapshot.');
        }
        $hash = hash_file('sha256', Snapshots::localPath($name));
        if (!$hash) {
            throw new SyncFailure('corrupt_snapshot', 'Cannot read the transfer snapshot.');
        }
        $verify = 'exit(hash_file("sha256",$argv[1]) === $argv[2] ? 0 : 1);';
        $this->check($this->connection->run(
            escapeshellarg($this->info->phpBinary).' -r '.escapeshellarg($verify).' '.escapeshellarg($snapshots->remotePath($name)).' '.$hash,
            $this->connection->transferTimeout()
        ), 'corrupt_snapshot', 'Snapshot checksum mismatch.');
        $this->run->start('verify_plan', 'Rechecking the database and deployment');
        $this->recheck();
        if (Inventory::capture() !== $this->local) {
            throw new SyncFailure('plan_changed', 'Local database inventory changed. Preview again.');
        }
        if (!$this->push && $plan->keepSnapshot) {
            $cleanup->forget('local:'.$name);
            $this->run->result['snapshot'] = $name;
        }
        $this->run->result['database'] = 'restore_started';
        $this->run->start('restore', 'Restoring the destination database', true);
        try {
            $this->check(
                $this->push ? $snapshots->loadRemote($name) : $snapshots->restoreLocal($name),
                'restore_failed',
                'Restore failed. Inspect the destination before retrying.'
            );
        } catch (Throwable $e) {
            if (!$this->push) {
                $cleanup->forget('local:'.$name);
                $this->run->result['snapshot'] = $name;
            } elseif (!$e instanceof SyncFailure || $e->reason === 'outcome_unknown') {
                $cleanup->forget('remote:'.$name);
                $this->run->result['snapshot'] = $name;
            }

            throw $e;
        }
        $this->run->result['database'] = 'imported';
        foreach (['up', 'clear-caches/all'] as $command) {
            $this->run->start($command, "Running craft {$command}");
            $timeout = $this->connection->transferTimeout();
            $result = $this->push
                ? $this->connection->craft($this->info, $command.' --interactive=0', $timeout)
                : $this->process->run([PHP_BINARY, Craft::getAlias('@root').'/craft', $command, '--interactive=0'], $timeout);
            $this->check($result, 'maintenance_failed', "craft {$command} failed. Check the imported database before syncing files.");
        }
    }

    private function check(ProcessResult $result, string $code, string $message): void
    {
        if ($result->successful()) {
            return;
        }
        if ($this->push && $result->exitCode === 255 && in_array($code, ['restore_failed', 'maintenance_failed'], true)) {
            throw new SyncFailure('outcome_unknown', 'Connection lost. Inspect the remote operation and lock before retrying.');
        }
        if (!$this->run->json) {
            throw new SyncFailure($code, $message, 1, trim($result->errorOutput()."\n".$result->output()));
        }

        throw new SyncFailure($code, $message);
    }
}
