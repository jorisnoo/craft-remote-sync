<?php

use Noo\CraftRemoteSync\Remotes\Connection;
use Noo\CraftRemoteSync\Remotes\Remote;
use Noo\CraftRemoteSync\Remotes\RemoteInfo;
use Noo\CraftRemoteSync\Snapshots\Snapshots;
use Noo\CraftRemoteSync\Tests\Support\FakeProcessRunner;
use Symfony\Component\Process\Process;

/**
 * @return array{0: Snapshots, 1: FakeProcessRunner}
 */
function snapshotsSetup(?FakeProcessRunner $fake = null, string $host = 'forge@server.test'): array
{
    $fake ??= new FakeProcessRunner();
    $connection = new Connection(new Remote(name: 'prod', host: $host, path: '/var/www'), $fake, ['timeouts' => ['remote' => 5, 'transfer' => 10]]);
    $info = new RemoteInfo(phpBinary: 'php', isAtomic: false, workingPath: '/var/www', hasRsync: true);

    return [new Snapshots($connection, $info, $fake), $fake];
}

function snapshotLine(FakeProcessRunner $fake, string $needle): string
{
    foreach ($fake->calls as $call) {
        if (str_contains($call, $needle)) {
            return $call;
        }
    }

    return '';
}

// Naming

test('transferName is prefixed and timestamped', function () {
    expect(Snapshots::transferName())->toMatch('/^remote-sync-\d{4}-\d{2}-\d{2}-\d{2}-\d{2}-\d{2}-[0-9a-f]{8}$/');
});

test('backup names carry the pull and push prefixes', function () {
    expect(Snapshots::pullBackupName())->toStartWith('pre-pull-')
        ->and(Snapshots::pushBackupName())->toStartWith('pre-push-');
});

test('isOwnSnapshot recognises package prefixes only', function () {
    expect(Snapshots::isOwnSnapshot('remote-sync-2024-01-01-00-00-00-deadbeef'))->toBeTrue()
        ->and(Snapshots::isOwnSnapshot('pre-pull-2024-01-01-00-00-00'))->toBeTrue()
        ->and(Snapshots::isOwnSnapshot('pre-push-2024-01-01-00-00-00'))->toBeTrue()
        ->and(Snapshots::isOwnSnapshot('cp-backup--2024-01-01'))->toBeFalse();
});

// Remote operations

test('remotePath points at the remote backup dir', function () {
    [$snap] = snapshotsSetup();

    expect($snap->remotePath('remote-sync-x'))->toBe('/var/www/storage/backups/remote-sync-x.sql');
});

test('createRemote ensures the dir, then runs remote-sync/db/backup plain', function () {
    [$snap, $fake] = snapshotsSetup();

    $snap->createRemote('pre-push-x');

    expect($fake->calls[0])->toContain("mkdir -p '/var/www/storage/backups'")
        ->and(snapshotLine($fake, 'remote-sync/db/backup'))->toContain("craft remote-sync/db/backup '/var/www/storage/backups/pre-push-x.sql' --overwrite --interactive=0")
        ->and(snapshotLine($fake, 'remote-sync/db/backup'))->not->toContain('--zip');
});

test('a failed remote mkdir stops before any dump is started', function () {
    [$snap, $fake] = snapshotsSetup((new FakeProcessRunner())->stub('mkdir -p', stderr: 'permission denied', exitCode: 1));

    expect(fn () => $snap->createRemote('remote-sync-test'))->toThrow(RuntimeException::class, 'permission denied');
    expect($fake->calls)->toHaveCount(1);
});

test('createRemote can zip a kept backup', function () {
    [$snap, $fake] = snapshotsSetup();

    $snap->createRemote('pre-push-x', zip: true);

    expect(snapshotLine($fake, 'remote-sync/db/backup'))->toContain("remote-sync/db/backup '/var/www/storage/backups/pre-push-x.sql' --zip --overwrite --interactive=0");
});

test('loadRemote restores with drop-all-tables', function () {
    [$snap, $fake] = snapshotsSetup();

    $snap->loadRemote('remote-sync-x');

    expect(snapshotLine($fake, 'db/restore'))->toContain("craft db/restore '/var/www/storage/backups/remote-sync-x.sql' --drop-all-tables --interactive=0");
});

test('deleteRemote removes both extensions', function () {
    [$snap, $fake] = snapshotsSetup();

    $snap->deleteRemote('pre-push-x');

    expect(snapshotLine($fake, 'rm -f'))->toContain("rm -f '/var/www/storage/backups/pre-push-x.sql' '/var/www/storage/backups/pre-push-x.sql.zip'");
});

test('listRemote parses stat output into named snapshots', function () {
    $fake = (new FakeProcessRunner())->stub('find', stdout: "1700000200 /var/www/storage/backups/remote-sync-b.sql\n1700000100 /var/www/storage/backups/pre-pull-a.sql.zip\n");
    [$snap] = snapshotsSetup($fake);

    $list = $snap->listRemote();

    expect($list)->toHaveCount(2)
        ->and($list[0]['name'])->toBe('remote-sync-b')
        ->and($list[0]['mtime'])->toBe(1700000200)
        ->and($list[1]['name'])->toBe('pre-pull-a')
        ->and($list[1]['mtime'])->toBe(1700000100);
});

// Sanitize

function mariaDumpWithHeader(string $prefix = '/*M!'): string
{
    return "{$prefix}999999\\- enable the sandbox mode */\n"
        ."-- MariaDB dump\n"
        ."CREATE TABLE foo (id INT);\n";
}

function mariaDumpWithoutHeader(): string
{
    return "-- MariaDB dump\n"
        ."CREATE TABLE foo (id INT);\n";
}

test('sanitize strips the /*M! sandbox header', function () {
    $path = tempnam(sys_get_temp_dir(), 'sanitize').'.sql';
    file_put_contents($path, mariaDumpWithHeader('/*M!'));

    Snapshots::sanitize($path);

    expect(file_get_contents($path))->toBe(mariaDumpWithoutHeader());

    @unlink($path);
});

test('sanitize strips the /*! sandbox header', function () {
    $path = tempnam(sys_get_temp_dir(), 'sanitize').'.sql';
    file_put_contents($path, mariaDumpWithHeader('/*!'));

    Snapshots::sanitize($path);

    expect(file_get_contents($path))->toBe(mariaDumpWithoutHeader());

    @unlink($path);
});

test('sanitize handles gzipped dumps', function () {
    $path = tempnam(sys_get_temp_dir(), 'sanitize').'.sql.gz';
    file_put_contents($path, gzencode(mariaDumpWithHeader()));

    Snapshots::sanitize($path);

    expect(gzdecode(file_get_contents($path)))->toBe(mariaDumpWithoutHeader());

    @unlink($path);
});

test('sanitize leaves headerless dumps intact', function () {
    $path = tempnam(sys_get_temp_dir(), 'sanitize').'.sql';
    $original = mariaDumpWithoutHeader();
    file_put_contents($path, $original);

    Snapshots::sanitize($path);

    expect(file_get_contents($path))->toBe($original);

    @unlink($path);
});

test('sanitize is a no-op when the file is missing', function () {
    Snapshots::sanitize('/nonexistent/path/foo.sql');
})->throwsNoExceptions();

test('remote pruning targets exactly the selected format', function () {
    [$snap, $fake] = snapshotsSetup();
    $snap->pruneRemoteFile('/var/www/storage/backups/pre-push-a.sql.zip');
    expect(snapshotLine($fake, 'rm -f'))->toEndWith("rm -f '/var/www/storage/backups/pre-push-a.sql.zip'");
});

test('sanitize preserves the source on incomplete input', function (string $input) {
    $path = tempnam(sys_get_temp_dir(), 'sanitize');
    file_put_contents($path, $input);
    try {
        expect(fn () => Snapshots::sanitize($path))->toThrow(RuntimeException::class)
            ->and(file_get_contents($path))->toBe($input)
            ->and(is_file($path.'.sanitize.tmp'))->toBeFalse();
    } finally {
        unlink($path);
    }
})->with([
    'header only' => [strtok(mariaDumpWithHeader(), "\n")."\n"],
    'truncated archive' => [substr(gzencode(mariaDumpWithHeader()), 0, -6)],
]);

test('sanitize refuses a short write without replacing the original dump', function () {
    if (!function_exists('posix_setrlimit') || !function_exists('pcntl_signal')) {
        $this->markTestSkipped('Requires POSIX file limits and signal handling.');
    }

    $path = tempnam(sys_get_temp_dir(), 'sanitize');
    $original = mariaDumpWithHeader().str_repeat("SELECT 1;\n", 1000);
    file_put_contents($path, $original);

    // Limit the child only, leaving the test runner and other tests unaffected.
    $script = <<<'PHP'
        require $argv[1];
        pcntl_signal(SIGXFSZ, SIG_IGN);
        if (!posix_setrlimit(POSIX_RLIMIT_FSIZE, 2048, 2048)) {
            exit(2);
        }
        try {
            Noo\CraftRemoteSync\Snapshots\Snapshots::sanitize($argv[2]);
        } catch (RuntimeException $e) {
            exit(str_contains($e->getMessage(), 'Incomplete backup write') ? 0 : 3);
        }
        exit(1);
        PHP;

    try {
        $process = new Process([PHP_BINARY, '-r', $script, dirname(__DIR__, 2).'/vendor/autoload.php', $path]);
        $process->mustRun();
        expect(file_get_contents($path))->toBe($original)
            ->and(is_file($path.'.sanitize.tmp'))->toBeFalse();
    } finally {
        unlink($path);
    }
});
