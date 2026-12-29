<?php

namespace Noo\CraftRemoteSync\console\controllers;

use craft\console\Controller;

use function Laravel\Prompts\error;
use function Laravel\Prompts\info;

use Laravel\Prompts\ConfirmPrompt;
use Noo\CraftRemoteSync\console\Confirmation;
use Noo\CraftRemoteSync\console\traits\ResolvesRemote;
use Noo\CraftRemoteSync\Remotes\Connection;
use Noo\CraftRemoteSync\Remotes\Probe;
use Noo\CraftRemoteSync\Remotes\RemoteRegistry;
use Noo\CraftRemoteSync\Snapshots\Snapshots;
use Noo\CraftRemoteSync\Sync\Pruner;
use Noo\CraftRemoteSync\Sync\Run;
use Noo\CraftRemoteSync\Sync\SyncFailure;

/**
 * Prune old database snapshots created by remote-sync, locally and/or on a remote.
 *
 * Usage: craft remote-sync/prune [remote] [--local] [--remote] [--keep=5]
 *        [--all] [--dry-run] [--force]
 */
class PruneController extends Controller
{
    use ResolvesRemote;

    public $defaultAction = 'index';

    public bool $local = false;

    public bool $remote = false;

    /** A null default keeps Yii from coercing malformed command-line values. */
    public mixed $keep = null;

    public bool $all = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), [
            'local', 'remote', 'keep', 'all', 'json', 'expect', 'dryRun', 'force', 'verbose',
        ]);
    }

    public bool $json = false;
    public ?string $expect = null;

    public function actionIndex(?string $remote = null): int
    {
        $run = new Run('prune', $this->json, \Craft::$app->getPath()->getStoragePath(false), fn ($label) => info($label));

        return $run->dispatch(fn () => $this->prune($run, $remote), fn ($data) => $this->stdout($data."\n"), fn ($message) => error($message));
    }

    private function report(string $message): void
    {
        $this->stdout($message."\n");
    }

    private function prune(Run $run, ?string $name): void
    {
        $local = $this->local;
        $remote = $this->remote;
        $preview = $this->dryRun;
        $force = $this->force;
        $expect = $this->expect;
        $raw = $this->keep ?? '5';
        $all = $this->all;
        if ((!is_string($raw) && !is_int($raw)) || !ctype_digit((string) $raw)) {
            throw SyncFailure::usage('--keep must be a non-negative integer.');
        }
        $run->validate($preview, $force, $expect, true);
        if ($run->json && (!$local && !$remote || $remote !== ($name !== null))) {
            throw SyncFailure::usage('Choose --local and/or --remote. Supply a remote name only with --remote.');
        }
        $connection = $info = $snapshots = null;
        if ($remote || !$local) {
            $target = $run->json ? (new RemoteRegistry($this->config()))->get($name) : $this->resolveRemote($name);
            if (!$target) {
                throw new SyncFailure('invalid_remote', 'Check the requested remote.');
            }
            $connection = new Connection($target, $this->processRunner(), $this->config());
            if ($connection->checkHostKey() !== 'ok') {
                throw new SyncFailure('host_unverified', 'Verify the remote host first.');
            }
            $info = (new Probe())->run($connection);
            $snapshots = new Snapshots($connection, $info, $this->processRunner());
        }
        $pruner = new Pruner((int) $raw, $all, $local || !$remote, $connection, $info, $snapshots);
        $pruner->execute($run, $preview, $expect, function (array $names) use ($preview, $force) {
            $count = count($names['local']) + count($names['remote']);
            foreach ($names as $side => $files) {
                foreach ($files as $file) {
                    $this->report("{$side}  {$file}");
                }
            }
            if ($count === 0) {
                $this->report('Nothing to prune.');

                return true;
            }
            if ($preview) {
                $this->report('Dry run - nothing was changed.');

                return true;
            }
            if (!$force && !$this->isInteractive()) {
                throw new SyncFailure('confirmation_required', 'Confirmation required: re-run with --force.');
            }

            return $force || Confirmation::ask(new ConfirmPrompt(label: "Delete {$count} snapshots?", default: false));
        });
        if (!$run->json) {
            foreach ($run->result['deleted'] as $side => $count) {
                if ($count > 0) {
                    $this->report("Deleted {$count} {$side} snapshot".($count === 1 ? '.' : 's.'));
                }
            }
        }
    }
}
