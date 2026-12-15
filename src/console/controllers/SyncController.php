<?php

namespace Noo\CraftRemoteSync\console\controllers;

use Craft;
use craft\console\Controller;

use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\multiselect;

use Noo\CraftRemoteSync\console\traits\ResolvesRemote;
use Noo\CraftRemoteSync\Remotes\Connection;
use Noo\CraftRemoteSync\Remotes\Probe;
use Noo\CraftRemoteSync\Remotes\RemoteRegistry;
use Noo\CraftRemoteSync\Snapshots\Snapshots;
use Noo\CraftRemoteSync\Sync\Direction;
use Noo\CraftRemoteSync\Sync\PlanRenderer;
use Noo\CraftRemoteSync\Sync\Rsync;
use Noo\CraftRemoteSync\Sync\Run;
use Noo\CraftRemoteSync\Sync\SyncFailure;
use Noo\CraftRemoteSync\Sync\SyncPlan;
use Noo\CraftRemoteSync\Sync\SyncRequest;
use Noo\CraftRemoteSync\Sync\SyncRunner;

abstract class SyncController extends Controller
{
    use ResolvesRemote;

    protected Direction $direction;
    public $defaultAction = 'index';
    public bool $noBackup = false;
    public bool $delete = false;
    public ?string $path = null;
    public bool $discardSnapshot = false;
    public bool $json = false;
    public ?string $expect = null;

    public function options($actionID): array
    {
        $options = ['database', 'files', 'force', 'verbose', 'dryRun', 'noBackup', 'delete', 'path', 'json', 'expect'];
        if ($this->direction === Direction::Pull) {
            $options[] = 'discardSnapshot';
        }

        return array_merge(parent::options($actionID), $options);
    }

    public function actionIndex(?string $remote = null): int
    {
        $plan = null;
        $run = new Run($this->direction->value, $this->json, Craft::$app->getPath()->getStoragePath(false), fn ($label) => info($label));
        $exit = $run->dispatch(
            function () use ($run, &$plan, $remote) {
                $plan = $this->sync($run, $remote);
            },
            fn ($json) => $this->stdout($json."\n"),
            function ($message) use ($run) {
                error($message);
                if ($run->result['backup']['verified'] ?? false) {
                    $backup = $run->result['backup'];
                    $push = $this->direction === Direction::Push;
                    $this->stdout($this->t($push ? 'info.remote_restore_hint' : 'info.restore_hint', [
                        'name' => $run->result['target'], 'path' => $backup['path'],
                    ])."\n");
                }
                if (isset($run->result['snapshot']) && $this->direction === Direction::Pull) {
                    $this->stdout($this->t('info.snapshot_kept', ['path' => Snapshots::localPath($run->result['snapshot'])])."\n");
                }
            }
        );
        $push = $this->direction === Direction::Push;
        if (!$run->json && $exit === 0 && $plan) {
            info($this->t('success.'.($push ? 'pushed' : 'pulled'), ['scope' => $plan->scopeSummary(), 'name' => $run->result[$push ? 'target' : 'source']]));
            if (isset($run->result['snapshot'])) {
                info($this->t('info.snapshot_kept', ['path' => Snapshots::localPath($run->result['snapshot'])]));
            }
        }

        return $exit;
    }

    private function sync(Run $run, ?string $name): ?SyncPlan
    {
        if ($this->runsInProduction() && !($this->config()['allow_production'] ?? false)) {
            throw new SyncFailure('production_refused', $this->t('errors.production_refused'));
        }
        $push = $this->direction === Direction::Push;
        $interactive = !$this->json && $this->isInteractive();
        if (!$interactive && !$name) {
            throw SyncFailure::usage('Specify the full remote name.');
        }
        $remote = $interactive ? $this->resolveRemote($name) : (new RemoteRegistry($this->config()))->get($name);
        if (!$remote) {
            throw new SyncFailure('invalid_remote', 'Check the remote configuration.');
        }
        if ($push && !$remote->push) {
            throw new SyncFailure('push_disabled', $this->t('errors.push_not_allowed', ['name' => $remote->name]));
        }
        $database = $this->database;
        $files = $this->files;
        if (!$database && !$files && $interactive && !$this->force && $this->path === null) {
            $chosen = multiselect(
                label: $this->t('prompts.operations.'.$run->action.'_label'),
                options: ['database' => $this->t('prompts.operations.database'), 'files' => $this->t('prompts.operations.files')],
                default: $push ? ['database'] : ['database', 'files'],
                required: true,
            );
            $database = in_array('database', $chosen, true);
            $files = in_array('files', $chosen, true);
        }
        if ($this->discardSnapshot && !$database) {
            throw SyncFailure::usage('Use --discard-snapshot with --database.');
        }
        $request = new SyncRequest(
            $this->direction,
            $database,
            $files,
            !$this->noBackup,
            $this->delete,
            $this->path === null ? [] : array_map('trim', explode(',', $this->path)),
            $this->config()['paths'] ?? [],
            !$push && $database && !$this->discardSnapshot
        );
        $request->validate($run, $this->dryRun, $this->force, $this->expect, $interactive);
        $connection = new Connection($remote, $this->processRunner(), $this->config());
        if ($this->json) {
            if ($connection->checkHostKey() !== 'ok') {
                throw new SyncFailure('host_unverified', 'Verify the remote host before syncing.');
            }
            $info = (new Probe())->run($connection);
            $info->requirePhpBinary($remote);
        } else {
            if (!$this->verifyHostKey($connection) || !($info = $this->probeRemote($connection))) {
                throw new SyncFailure('remote_unavailable', 'Remote checks failed.');
            }
        }
        $runner = new SyncRunner(
            $run,
            $request,
            $connection,
            $info,
            new Rsync($connection, $interactive, !$this->json && $this->verbose, $this->processRunner()),
            new Snapshots($connection, $info, $this->processRunner()),
            $this->config(),
            $this->processRunner()
        );
        $plan = $runner->prepare($this->dryRun, $this->expect);
        if (!$this->json) {
            (new PlanRenderer($this))->render($remote, $info, $plan);
            if ($this->dryRun) {
                info($this->t('info.dry_run_done'));
            }
        }
        if ($this->dryRun) {
            return null;
        }
        $label = $this->force ? '' : $this->t('prompts.confirm.'.$run->action, ['scope' => $plan->scopeSummary(), 'name' => $remote->name]);
        if (!$this->force && !($push ? $this->confirmWithTypedYes($label.' '.$this->t('prompts.confirm.typed_yes_suffix')) : $this->confirmPlan($label))) {
            $run->success('cancelled');

            return null;
        }
        $runner->execute($plan);

        return $plan;
    }
}
