<?php

use craft\services\Config;
use craft\services\Path;
use Laravel\Prompts\Output\BufferedConsoleOutput;
use Laravel\Prompts\Prompt;
use Noo\CraftRemoteSync\console\controllers\PruneController;
use Noo\CraftRemoteSync\console\controllers\PullController;
use Noo\CraftRemoteSync\console\controllers\PushController;
use Noo\CraftRemoteSync\Module;
use Noo\CraftRemoteSync\Process\ProcessResult;
use Noo\CraftRemoteSync\Process\ProcessRunner;
use Noo\CraftRemoteSync\Process\SymfonyProcessRunner;
use Noo\CraftRemoteSync\Tests\Support\FakeProcessRunner;
use yii\console\Application;
use yii\console\ExitCode;
use yii\helpers\FileHelper;
use yii\i18n\PhpMessageSource;

trait RecordsSyncConsole
{
    public string $output = '';

    // Yii option binding is exercised; do not invalidate the host's sudo session.
    protected function checkRootUser(): bool
    {
        return true;
    }

    public function setProcessRunner(ProcessRunner $runner): void
    {
        $this->runner = $runner;
    }

    public function stdout($string): int
    {
        $this->output .= $string;

        return strlen($string);
    }
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/craft-sync-'.bin2hex(random_bytes(8));
    mkdir($this->root, 0700);
    $this->app = new class ([
        'id' => 'sync-tests', 'basePath' => $this->root, 'language' => 'en',
        'aliases' => ['@root' => $this->root, '@storage' => $this->root.'/storage'],
        'components' => [
            'config' => ['class' => Config::class, 'configDir' => $this->root],
            'path' => Path::class,
            'i18n' => ['translations' => ['remote-sync' => [
                'class' => PhpMessageSource::class, 'forceTranslation' => true,
                'basePath' => dirname(__DIR__, 2).'/src/translations',
            ]]],
        ],
    ]) extends Application {
        public string $env = 'dev';
        public function getDb()
        {
            return new class () {
                public string $dsn = 'fixture';
                public function getIsMysql(): bool
                {
                    return true;
                }
                public function getIsMaria(): bool
                {
                    return false;
                }
                public function getSchema(): self
                {
                    return $this;
                }
                public function getTableNames(): array
                {
                    return ['posts'];
                }
                public function getIgnoredBackupTables(): array
                {
                    return [];
                }
            };
        }
        public function getConfig(): Config
        {
            return $this->get('config');
        }
        public function getPath(): Path
        {
            return $this->get('path');
        }
    };
    $this->module = new Module('remote-sync', $this->app);
    $this->prompts = new BufferedConsoleOutput();
    Prompt::setOutput($this->prompts);
    $this->configure = function (array $config): void {
        file_put_contents($this->root.'/remote-sync.php', '<?php return '.var_export($config, true).';');
    };
    $this->pull = new class ('pull', $this->module, ['interactive' => false]) extends PullController {
        use RecordsSyncConsole;
    };
    $this->push = new class ('push', $this->module, ['interactive' => false]) extends PushController {
        use RecordsSyncConsole;
    };
    // Only lock operations can opt into a local shell in the temporary project.
    $this->runner = new class () extends FakeProcessRunner {
        public ?string $lockRoot = null;
        public ?string $throwOn = null;

        public function run(array|string $command, ?int $timeout = null, ?callable $onOutput = null, bool $tty = false): ProcessResult
        {
            $result = parent::run($command, $timeout, $onOutput, $tty);
            $line = end($this->calls);
            if ($this->lockRoot && is_array($command) && $command[0] === 'ssh'
                && str_contains(end($command), $this->lockRoot.'/storage/.remote-sync')) {
                return (new SymfonyProcessRunner())->run(['sh', '-c', end($command)], 5);
            }
            if ($this->throwOn !== null && str_contains($line, $this->throwOn)) {
                throw new RuntimeException('step timed out');
            }
            if (is_array($command) && ($command[2] ?? null) === 'remote-sync/db/backup') {
                file_put_contents($command[3].(in_array('--zip', $command, true) ? '.zip' : ''), "-- fixture\n");
            }
            if (is_array($command) && $command[0] === 'rsync') {
                $source = $command[count($command) - 2];
                if (str_contains($source, ':') && str_ends_with($source, '.sql')) {
                    file_put_contents(end($command).basename($source), "-- fixture\n");
                }
            }

            return $result;
        }
    };
    foreach ([$this->pull, $this->push] as $command) {
        $command->setProcessRunner($this->runner);
        $command->force = true;
    }
    $this->probe = "PHP=php\nRSYNC=1\nDB_TOOL=mysql\nDB_TOOL=mysqldump\nBACKUPS=1\nREMOTE_SYNC_JSON=".json_encode([
        'environment' => 'staging', 'driver' => 'mysql', 'protocol' => 1, 'tables' => ['posts'], 'database_id' => 'remote',
    ])."\n";
    $this->remote = ['host'  => 'server.test', 'path' => '/srv/craft', 'push' => true];
});

afterEach(function () {
    FileHelper::removeDirectory($this->root);
    Craft::$app = null;
});

test('module config replaces empty lists while preserving nested defaults', function () {
    ($this->configure)(['paths' => [], 'exclude_paths' => [], 'timeouts' => ['transfer' => 90]]);
    $config = $this->module->getConfig();
    expect($config['paths'])->toBe([])->and($config['exclude_paths'])->toBe([])
        ->and($config['timeouts'])->toBe(['remote' => 300, 'transfer' => 90]);
});

test('production and per-remote push gates stop even a forced command before any process', function () {
    ($this->configure)(['remotes' => ['production' => array_merge($this->remote, ['push' => false])]]);
    $this->app->env = 'production';
    expect($this->pull->actionIndex('production'))->toBe(ExitCode::UNSPECIFIED_ERROR);
    $this->app->env = 'dev';
    expect($this->push->actionIndex('production'))->toBe(ExitCode::UNSPECIFIED_ERROR)
        ->and($this->prompts->content())->toContain('Refusing to run in production', 'Push is not allowed for remote [production]')
        ->and($this->runner->calls)->toBe([]);
});

test('files-only pull rejects a backup path override before preview or transfer', function () {
    ($this->configure)(['remotes' => ['staging' => $this->remote]]);
    $this->runner->stub('ATOMIC=', $this->probe);
    $this->pull->files = true;
    $this->pull->path = 'app,backups';
    expect($this->pull->actionIndex('staging'))->toBe(2)
        ->and($this->runner->calls)->toBe([])
        ->and($this->prompts->content())->toContain('backups');
});

test('a rejected PHP pin aborts before running steps and suggests doctor', function () {
    ($this->configure)(['remotes' => ['staging' => $this->remote + ['php_binary' => 'php-pinned']]]);
    $this->pull->database = true;
    $this->runner->stub('ATOMIC=', "PHP=\nRSYNC=1\n");
    expect($this->pull->actionIndex('staging'))->toBe(ExitCode::UNSPECIFIED_ERROR)
        ->and($this->runner->calls)->toHaveCount(2)
        ->and($this->prompts->content())->toContain('php-pinned', 'remote-sync/doctor staging');
});

test('unknown host without a displayable fingerprint never prompts for acceptance', function () {
    ($this->configure)(['remotes' => ['staging' => $this->remote]]);
    $this->runner->stub('BatchMode=yes', stderr: 'Host key verification failed', exitCode: 255);
    $pull = new class ('pull', $this->module) extends PullController {
        use RecordsSyncConsole;
        protected function isInteractive(): bool
        {
            return true;
        }
    };
    $pull->setProcessRunner($this->runner);
    $pull->database = true;
    expect($pull->actionIndex('staging'))->toBe(ExitCode::UNSPECIFIED_ERROR)
        ->and($this->prompts->content())->toContain('Could not display a fingerprint')
        ->and($this->prompts->content())->not->toContain('Do you want to trust');
});

test('pull restores retain the download on exception and print both recovery paths', function () {
    ($this->configure)(['remotes' => ['staging' => $this->remote]]);
    $this->runner->stub('ATOMIC=', $this->probe);
    $this->runner->throwOn = 'db/restore';
    $this->pull->database = $this->pull->discardSnapshot = true;
    expect($this->pull->actionIndex('staging'))->toBe(ExitCode::UNSPECIFIED_ERROR)
        ->and($this->prompts->content())->toContain('step timed out')
        ->and($this->pull->output)->toContain('Restore it with: craft db/restore', 'The downloaded snapshot was kept at:')
        ->and(glob($this->root.'/storage/backups/remote-sync-*.sql'))->toHaveCount(1)
        ->and(implode(' ', $this->runner->calls))->toContain('rm -f', '/remote-sync-');
});

test('push restore exceptions report the remote safety backup and retain an uncertain transfer', function () {
    ($this->configure)(['remotes' => ['staging' => $this->remote]]);
    $this->runner->stub('ATOMIC=', $this->probe);
    $this->runner->throwOn = 'db/restore';
    $this->push->database = true;
    expect($this->push->actionIndex('staging'))->toBe(ExitCode::UNSPECIFIED_ERROR)
        ->and($this->push->output)->toContain('Restore it on [staging]', '/pre-push-')
        ->and(implode(' ', $this->runner->calls))->not->toContain('rm -f');
});

test('failed remote dump or upload already has its removal registered', function (string $direction, string $failure) {
    ($this->configure)(['remotes' => ['staging' => $this->remote]]);
    $this->runner->stub('ATOMIC=', $this->probe)->stub($failure, stderr: 'failed', exitCode: 1);
    $controller = $this->$direction;
    $controller->database = $controller->noBackup = true;
    expect($controller->actionIndex('staging'))->toBe(ExitCode::UNSPECIFIED_ERROR)
        ->and(implode(' ', $this->runner->calls))->toContain('rm -f', '/remote-sync-');
})->with([['pull', 'remote-sync/db/backup'], ['push', 'rsync -az']]);

test('prune rejects a malformed Yii option before deleting anything', function () {
    $dir = $this->app->getPath()->getDbBackupPath();
    file_put_contents($dir.'/pre-pull-new.sql', '-- fixture');
    $prune = new class ('prune', $this->module, ['interactive' => false]) extends PruneController {
        use RecordsSyncConsole;
    };
    expect($prune->runAction('index', ['local' => true, 'force' => true, 'keep' => 'ten']))->toBe(2)
        ->and(is_file($dir.'/pre-pull-new.sql'))->toBeTrue();
});

test('prune keeps independent budgets and never selects unrelated files by default', function () {
    $dir = $this->app->getPath()->getDbBackupPath();
    foreach (['remote-sync', 'pre-pull', 'pre-push', 'craft'] as $group) {
        foreach (['old' => 1000, 'new' => 2000] as $age => $time) {
            touch("{$dir}/{$group}-{$age}.sql", $time);
        }
    }
    $prune = new class ('prune', $this->module, ['interactive' => false]) extends PruneController {
        use RecordsSyncConsole;
    };
    expect($prune->runAction('index', ['local' => true, 'force' => true, 'keep' => '1']))->toBe(ExitCode::OK)
        ->and(array_map('basename', glob($dir.'/*.sql')))->toBe(['craft-new.sql', 'craft-old.sql', 'pre-pull-new.sql', 'pre-push-new.sql', 'remote-sync-new.sql']);
});

test('pruning one format leaves the newer backup with the same basename', function () {
    $dir = $this->app->getPath()->getDbBackupPath();
    touch($dir.'/pre-pull-a.sql', 1000);
    touch($dir.'/pre-pull-a.sql.zip', 2000);
    $prune = new class ('prune', $this->module, ['interactive' => false]) extends PruneController {
        use RecordsSyncConsole;
    };
    expect($prune->runAction('index', ['local' => true, 'force' => true, 'keep' => '1']))->toBe(ExitCode::OK)
        ->and(array_map('basename', glob($dir.'/*.sql*')))->toBe(['pre-pull-a.sql.zip']);
});

test('rejects ambiguous agent requests before SSH', function (array $arguments) {
    ($this->configure)(['remotes' => ['staging' => $this->remote]]);
    $code = $this->pull->runAction('index', ['staging', 'json' => true, 'force' => true] + $arguments);
    expect($code)->toBe(2)
        ->and(json_decode($this->pull->output, true, flags: JSON_THROW_ON_ERROR)['error']['code'])->toBe('invalid_request')
        ->and($this->runner->calls)->toBeEmpty();
})->with([
    [['path' => 'app/public']],
    [['database' => true, 'path' => 'app']],
    [['database' => true, 'noBackup' => true]],
    [['files' => true, 'delete' => true]],
]);

test('rejects unsupported remote databases before any backup', function () {
    ($this->configure)(['remotes' => ['staging' => $this->remote]]);
    $this->runner->stub('ATOMIC=', str_replace('"mysql"', '"pgsql"', $this->probe));
    $this->pull->database = $this->pull->json = true;
    expect($this->pull->actionIndex('staging'))->toBe(1)
        ->and(json_decode($this->pull->output, true)['error']['code'])->toBe('unsupported_driver')
        ->and(implode(' ', $this->runner->calls))->not->toContain('remote-sync/db/backup', 'db/restore');
});

test('maintenance failures stop before files and leave a partial receipt', function (string $direction, string $failure) {
    ($this->configure)(['remotes' => ['staging' => $this->remote]]);
    mkdir($this->root.'/storage/app', 0700, true);
    $this->runner->stub('ATOMIC=', $this->probe)->stub($failure, stderr: 'private diagnostic', exitCode: 1);
    $controller = $this->$direction;
    $controller->force = false;
    $args = ['staging', 'database' => true, 'files' => true, 'json' => true];
    expect($controller->runAction('index', $args + ['dryRun' => true]))->toBe(0);
    $plan = json_decode($controller->output, true, flags: JSON_THROW_ON_ERROR);
    expect($plan['status'])->toBe('planned')
        ->and($plan['plan']['database']['driver'])->toBe('mysql')
        ->and(is_dir($this->root.'/storage/.remote-sync'))->toBeFalse();
    $controller->output = '';
    expect($controller->runAction('index', $args + ['dryRun' => false, 'force' => true, 'expect' => $plan['plan_id']]))->toBe(1);
    $result = json_decode($controller->output, true, flags: JSON_THROW_ON_ERROR);
    expect($result['status'])->toBe('partial')
        ->and($result['database'])->toBe('imported')
        ->and($result['files'])->toBe('not_started')
        ->and($result['error']['code'])->toBe('maintenance_failed')
        ->and($result['backup']['verified'])->toBeTrue()
        ->and($controller->output)->not->toContain('private diagnostic', "\033")
        ->and(trim($controller->output))->toBe(file_get_contents($this->root.'/storage/.remote-sync/'.$result['run_id'].'.json'));
})->with([['pull', ' up --interactive=0'], ['pull', 'clear-caches/all'], ['push', ' up --interactive=0'], ['push', 'clear-caches/all']]);

test('an SSH disconnect during restore preserves the remote lock and transfer', function () {
    ($this->configure)(['remotes' => ['staging' => $this->remote]]);
    $this->runner->stub('ATOMIC=', $this->probe)->stub('db/restore', exitCode: 255);
    $this->push->database = $this->push->json = $this->push->dryRun = true;
    $this->push->force = false;
    expect($this->push->actionIndex('staging'))->toBe(0);
    $this->push->expect = json_decode($this->push->output, true)['plan_id'];
    $this->push->output = '';
    $this->push->dryRun = false;
    $this->push->force = true;
    expect($this->push->actionIndex('staging'))->toBe(1)
        ->and(json_decode($this->push->output, true)['status'])->toBe('unknown')
        ->and(implode(' ', $this->runner->calls))->not->toContain('rm -f', 'rmdir', 'craft up');
});

test('a failed remote inventory is not an empty prune', function () {
    ($this->configure)(['remotes' => ['staging' => $this->remote]]);
    $this->runner->stub('ATOMIC=', $this->probe)->stub('find ', stderr: 'failed', exitCode: 1);
    $prune = new class ('prune', $this->module) extends PruneController {
        use RecordsSyncConsole;
    };
    $prune->setProcessRunner($this->runner);
    expect($prune->runAction('index', ['staging', 'json' => true, 'remote' => true, 'dryRun' => true]))->toBe(1)
        ->and(json_decode($prune->output, true)['status'])->toBe('failed')
        ->and(implode(' ', $this->runner->calls))->not->toContain('rm -f');
});

test('an explicitly requested missing path blocks the entire operation', function () {
    ($this->configure)(['remotes' => ['staging' => $this->remote]]);
    $this->runner->stub('ATOMIC=', $this->probe)->stub('set -f', "MISSING=nonexistent\n");
    $this->pull->files = $this->pull->json = $this->pull->database = true;
    $this->pull->path = 'nonexistent';
    expect($this->pull->actionIndex('staging'))->toBe(1)
        ->and(json_decode($this->pull->output, true)['error']['code'])->toBe('source_missing')
        ->and(implode(' ', $this->runner->calls))->not->toContain('remote-sync/db/backup');
});

test('an empty MySQL source cannot replace the destination', function () {
    ($this->configure)(['remotes' => ['staging' => $this->remote]]);
    $this->runner->stub('ATOMIC=', str_replace('["posts"]', '[]', $this->probe));
    $this->pull->database = $this->pull->json = true;
    expect($this->pull->actionIndex('staging'))->toBe(1)
        ->and(json_decode($this->pull->output, true)['error']['code'])->toBe('empty_source')
        ->and(implode(' ', $this->runner->calls))->not->toContain('db/backup', 'db/restore');
});

test('checksum failures block the restore and keep the verified safety backup', function () {
    ($this->configure)(['remotes' => ['staging' => $this->remote]]);
    $this->runner->stub('ATOMIC=', $this->probe)->stub('hash_file(', exitCode: 1);
    $this->pull->database = $this->pull->json = true;
    expect($this->pull->actionIndex('staging'))->toBe(1);
    $result = json_decode($this->pull->output, true, flags: JSON_THROW_ON_ERROR);
    expect($result['error']['code'])->toBe('corrupt_snapshot')
        ->and($result['database'])->toBe('not_started')
        ->and(is_file($result['backup']['path']))->toBeTrue()
        ->and(implode(' ', $this->runner->calls))->not->toContain('db/restore');
});

test('missing local mysql blocks Craft before it can drop tables', function () {
    ($this->configure)(['remotes' => ['staging' => $this->remote]]);
    $this->runner->stub('ATOMIC=', $this->probe)->stub('command -v mysql &&', exitCode: 1);
    $this->pull->database = $this->pull->json = true;
    expect($this->pull->actionIndex('staging'))->toBe(1)
        ->and(json_decode($this->pull->output, true)['error']['code'])->toBe('missing_prerequisite')
        ->and(implode(' ', $this->runner->calls))->not->toContain('db/backup', 'db/restore');
});

test('an invalid backup archive is removed and never advertised for recovery', function () {
    ($this->configure)(['remotes' => ['staging' => $this->remote]]);
    $this->runner->stub('ATOMIC=', $this->probe)->stub('ZipArchive', exitCode: 1);
    $this->pull->database = $this->pull->json = true;
    expect($this->pull->actionIndex('staging'))->toBe(1);
    $result = json_decode($this->pull->output, true, flags: JSON_THROW_ON_ERROR);
    expect($result['error']['code'])->toBe('backup_failed')
        ->and($result['backup']['verified'])->toBeFalse()
        ->and(glob($this->root.'/storage/backups/pre-pull-*'))->toBe([])
        ->and(implode(' ', $this->runner->calls))->not->toContain('db/restore');
});

test('Ctrl+C declines a locked confirmation and allows another run', function (string $action) {
    $this->remote['path'] = $this->runner->lockRoot = $this->root.'/remote';
    ($this->configure)(['remotes' => ['staging' => $this->remote]]);
    $this->runner->stub('ATOMIC=', $this->probe);
    $command = match ($action) {
        'pull' => new class ('pull', $this->module) extends PullController {
            use RecordsSyncConsole;
            protected function isInteractive(): bool
            {
                return true;
            }
        },
        'push' => new class ('push', $this->module) extends PushController {
            use RecordsSyncConsole;
            protected function isInteractive(): bool
            {
                return true;
            }
        },
        'prune' => new class ('prune', $this->module) extends PruneController {
            use RecordsSyncConsole;
            protected function isInteractive(): bool
            {
                return true;
            }
        },
    };
    $command->setProcessRunner($this->runner);
    if ($action === 'prune') {
        $command->local = true;
        $command->keep = 0;
        $file = $this->app->getPath()->getDbBackupPath().'/pre-pull-old.sql';
        touch($file);
    } else {
        $command->database = true;
    }
    $dir = $this->root.'/storage/.remote-sync';
    $previous = static fn () => throw new RuntimeException('Unexpected prompt exit');
    Prompt::cancelUsing($previous);
    try {
        // Even a fully typed yes must not count until submitted.
        Prompt::fake($action === 'push' ? ['y', 'e', 's', "\x03"] : ["\x03"]);
        expect($command->actionIndex($action === 'prune' ? null : 'staging'))->toBe(0);
        $receipt = json_decode(file_get_contents(glob("$dir/*.json")[0]), true);
        expect($receipt['status'])->toBe('cancelled')
            ->and($receipt['steps'])->toBe([])
            ->and(is_dir("$dir/active"))->toBeFalse();
        if ($action === 'prune') {
            expect(is_file($file))->toBeTrue();
        } else {
            $remoteDir = $this->runner->lockRoot.'/storage/.remote-sync';
            expect(is_dir($remoteDir))->toBeTrue()
                ->and(is_dir($remoteDir.'/active'))->toBeFalse();
        }
        Prompt::fake(["\x03"]);
        expect(fn () => \Laravel\Prompts\confirm('Another prompt'))->toThrow(RuntimeException::class, 'Unexpected prompt exit');
        $command->force = true;
        expect($command->actionIndex($action === 'prune' ? null : 'staging'))->toBe(0);
    } finally {
        Prompt::cancelUsing(null);
        Prompt::interactive(false);
    }
})->with(['pull', 'push', 'prune']);

test('a blocked parent stops a configured nested push before transfer', function () {
    ($this->configure)(['remotes' => ['staging' => $this->remote], 'paths' => ['app/media/uploads']]);
    mkdir($this->root.'/storage/app/media/uploads', 0700, true);
    $this->runner->stub('ATOMIC=', $this->probe)
        ->stub("mkdir -p '/srv/craft/storage/app/media'", stderr: 'Not a directory', exitCode: 1);
    $this->push->files = true;
    expect($this->push->actionIndex('staging'))->toBe(1)
        ->and($this->prompts->content())->toContain('Not a directory')
        ->and(implode("\n", $this->runner->calls))->not->toContain('rsync -avz -e')
        ->and(is_dir($this->root.'/storage/.remote-sync/active'))->toBeFalse();
});
