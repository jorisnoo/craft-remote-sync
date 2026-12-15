<?php

namespace Noo\CraftRemoteSync\console\controllers;

use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use InvalidArgumentException;
use Noo\CraftRemoteSync\Process\ProcessRunner;
use Noo\CraftRemoteSync\Process\SymfonyProcessRunner;
use Noo\CraftRemoteSync\Remotes\Connection;
use Noo\CraftRemoteSync\Remotes\Probe;
use Noo\CraftRemoteSync\Remotes\Remote;
use Noo\CraftRemoteSync\Remotes\RemoteInfo;
use Noo\CraftRemoteSync\Remotes\RemoteRegistry;
use Noo\CraftRemoteSync\Sync\Run;
use Noo\CraftRemoteSync\Sync\SyncFailure;
use RuntimeException;
use yii\console\ExitCode;

/**
 * Check local and remote prerequisites for remote-sync.
 *
 * Usage: craft remote-sync/doctor [remote]
 */
class DoctorController extends Controller
{
    public $defaultAction = 'index';

    protected bool $healthy = true;
    private ?Run $report = null;
    private string $side = 'local';

    private function diagnose(Run $run, ?string $remote): void
    {
        if ($this->inspect($remote, $run) !== 0) {
            throw new SyncFailure('checks_failed', 'Resolve failed checks before syncing.');
        }
        $run->success();
    }

    public bool $json = false;

    public function options($actionID): array
    {
        return [...parent::options($actionID), 'json'];
    }

    public function actionIndex(?string $remote = null): int
    {
        if ($this->json) {
            $run = new Run('doctor', true, Craft::$app->getPath()->getStoragePath(false), fn () => null);

            return $run->dispatch(fn () => $this->diagnose($run, $remote), fn ($data) => $this->stdout($data."\n"), fn () => null);
        }

        return $this->inspect($remote);
    }

    private function inspect(?string $remote, ?Run $report = null): int
    {
        $this->healthy = true;
        $this->report = $report;
        $this->side = 'local';

        $this->checkLocal();

        $registry = new RemoteRegistry();
        $names = $remote !== null ? [$report ? $remote : $registry->expandName($remote)] : $registry->names();

        if ($names === []) {
            $this->failCheck('Remotes', 'none configured in config/remote-sync.php');
        }

        foreach ($names as $name) {
            $this->side = 'remote:'.$name;
            $this->checkRemote($registry, $name);
        }

        if ($report) {
            return $this->healthy ? 0 : 1;
        }
        $this->stdout("\n");

        if ($this->healthy) {
            $this->stdout("Everything looks good.\n", Console::FG_GREEN);

            return ExitCode::OK;
        }

        $this->stdout("Some checks failed — fix the items marked FAIL above.\n", Console::FG_RED);

        return ExitCode::UNSPECIFIED_ERROR;
    }

    protected function checkLocal(): void
    {
        if (!$this->report) {
            $this->stdout("\nLocal environment\n", Console::BOLD);
        }

        $driver = $this->localDriver();

        if (isset(RemoteInfo::DB_TOOLS[$driver])) {
            $this->passCheck('Database driver', $driver);
            foreach (RemoteInfo::DB_TOOLS[$driver] as $binary) {
                $this->checkLocalBinary($binary);
            }
        } else {
            $this->failCheck('Database driver', "{$driver} (database sync requires MySQL)");
        }

        foreach (['rsync', 'ssh'] as $binary) {
            $this->checkLocalBinary($binary);
        }

        $backupDir = Craft::$app->getPath()->getDbBackupPath(false);
        $writable = is_dir($backupDir) ? is_writable($backupDir) : is_writable(dirname($backupDir));

        $writable
            ? $this->passCheck('Backup directory', $backupDir)
            : $this->failCheck('Backup directory', "{$backupDir} is not writable");
    }

    private function localDriver(): string
    {
        $db = Craft::$app->getDb();

        return $db->getIsMysql() && !$db->getIsMaria() ? 'mysql' : 'unsupported';
    }

    protected function processRunner(): ProcessRunner
    {
        return new SymfonyProcessRunner();
    }

    protected function checkLocalBinary(string $binary): void
    {
        $runner = $this->processRunner();
        if (!$runner->run('command -v '.escapeshellarg($binary), 10)->successful()) {
            $this->failCheck($binary, 'not found on PATH');

            return;
        }

        $detail = 'found';
        if ($binary === 'rsync') {
            $version = $runner->run(['rsync', '--version'], 10);
            $line = strtok(trim($version->output()), "\r\n");
            $detail = $version->successful() && $line !== false ? $line : 'found (version unavailable)';
        }
        $this->passCheck($binary, $detail);
    }

    protected function checkRemote(RemoteRegistry $registry, string $name): void
    {
        if (!$this->report) {
            $this->stdout("\nRemote [{$name}]\n", Console::BOLD);
        }

        try {
            $remote = $registry->get($name);
        } catch (InvalidArgumentException $e) {
            $this->failCheck('Configuration', $e->getMessage());

            return;
        }

        $this->passCheck('Configuration', "{$remote->host}:{$remote->path}");

        $connection = new Connection($remote, $this->processRunner());

        try {
            $host = $connection->checkHostKey();
        } catch (RuntimeException $e) {
            $this->failCheck('SSH', $e->getMessage());

            return;
        }
        switch ($host) {
            case 'changed':
                $this->failCheck('Host key', 'CHANGED — possible man-in-the-middle, check ~/.ssh/known_hosts');

                return;
            case 'unknown':
                $this->failCheck('Host key', 'unknown — connect once interactively (e.g. remote-sync/pull) to trust it');

                return;
            default:
                $this->passCheck('Host key', 'known');
        }

        try {
            $info = (new Probe())->run($connection);
        } catch (RuntimeException $e) {
            $this->failCheck('Connection', $e->getMessage());

            return;
        }

        $this->reportRemoteChecks($remote, $info, $this->localDriver());
    }

    protected function reportRemoteChecks(Remote $remote, RemoteInfo $info, string $driver): void
    {
        $this->passCheck('Application path', $info->workingPath.($info->isAtomic ? ' (atomic deployment)' : ''));

        try {
            $this->passCheck('PHP binary', $info->requirePhpBinary($remote));
        } catch (RuntimeException $e) {
            $this->failCheck('PHP binary', $e->getMessage());
        }

        $info->hasRsync
            ? $this->passCheck('rsync', 'found')
            : $this->failCheck('rsync', 'not found on the remote');

        if ($driver !== 'mysql' || ($info->details['driver'] ?? null) !== 'mysql') {
            $this->failCheck('Database driver', 'MySQL and compatible remote-sync are required on both endpoints.');
        }
        foreach (RemoteInfo::DB_TOOLS[$driver] ?? [] as $tool) {
            in_array($tool, $info->dbTools, true)
                ? $this->passCheck($tool, 'found')
                : $this->failCheck($tool, 'not found on the remote PATH');
        }

        $info->backupDirWritable
            ? $this->passCheck('Backup directory', $info->backupDir())
            : $this->failCheck('Backup directory', "{$info->backupDir()} is not writable or cannot be created");
    }

    protected function passCheck(string $check, string $detail): void
    {
        if ($this->report) {
            $this->report->result['checks'][] = ['side' => $this->side, 'check' => $check, 'ok' => true];

            return;
        }
        $this->stdout('  '.str_pad($check, 20), Console::FG_GREY);
        $this->stdout('OK ', Console::FG_GREEN);
        $this->stdout($detail."\n");
    }

    protected function failCheck(string $check, string $detail): void
    {
        $this->healthy = false;
        if ($this->report) {
            $this->report->result['checks'][] = ['side' => $this->side, 'check' => $check, 'ok' => false];

            return;
        }

        $this->stdout('  '.str_pad($check, 20), Console::FG_GREY);
        $this->stdout('FAIL ', Console::FG_RED);
        $this->stdout($detail."\n");
    }
}
