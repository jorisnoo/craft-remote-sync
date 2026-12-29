<?php

use Symfony\Component\Process\Process;
use yii\helpers\FileHelper;

test('round trips a real Craft MySQL backup and storage through the agent commands', function () {
    if (getenv('REMOTE_SYNC_TEST_MYSQL') !== '1') {
        $this->markTestSkipped('Set REMOTE_SYNC_TEST_MYSQL=1 to start an isolated MySQL server.');
    }

    $dir = '/tmp/craft-sync-'.bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    $server = null;
    try {
        $args = ['mysqld', '--no-defaults', '--datadir='.$dir.'/data', '--secure-file-priv=NULL'];
        (new Process([...$args, '--initialize-insecure']))->setTimeout(120)->mustRun();
        $server = new Process([...$args, '--skip-networking', '--mysqlx=OFF', '--socket='.$dir.'/mysql.sock', '--pid-file='.$dir.'/mysql.pid']);
        $server->setTimeout(null)->start();
        $deadline = microtime(true) + 45;
        do {
            try {
                $db = new PDO("mysql:unix_socket=$dir/mysql.sock", 'root', '');
                break;
            } catch (PDOException $e) {
                if (!$server->isRunning() || microtime(true) > $deadline) {
                    throw $e;
                }
                usleep(100000);
            }
        } while (true);

        touch($dir.'/fixture');
        foreach (['local' => 7, 'staging' => 42] as $site => $value) {
            mkdir("$dir/$site/storage/app", 0700, true);
            symlink(dirname(__DIR__).'/fixtures/craft.php', "$dir/$site/craft");
            $db->exec("CREATE DATABASE $site");
            $db->exec("CREATE TABLE $site.posts (id int primary key)");
            $db->exec("INSERT INTO $site.posts VALUES ($value)");
        }
        file_put_contents("$dir/staging/storage/app/photo.txt", 'sample');

        // Use real rsync and local subprocesses. No SSH daemon or network connection.
        file_put_contents($dir.'/ssh', <<<'SH'
            #!/bin/sh
            while [ "$#" -gt 0 ] && [ "$1" != fixture.test ]; do shift; done
            [ "$1" = fixture.test ] || exit 1
            shift
            exec /bin/sh -c "$*"
            SH);
        chmod($dir.'/ssh', 0700);
        $command = function (string ...$args) use ($dir) {
            $process = new Process([PHP_BINARY, 'craft', ...$args], "$dir/local", ['PATH' => $dir.':'.getenv('PATH')]);
            $process->mustRun();

            return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        };
        $pull = $command('remote-sync/pull', 'staging', '--database', '--files', '--json', '--force');
        expect($pull['status'])->toBe('completed')
            ->and($db->query('SELECT id FROM local.posts')->fetchColumn())->toBe(42)
            ->and(file_get_contents("$dir/local/storage/app/photo.txt"))->toBe('sample')
            ->and(is_file($pull['backup']['path']))->toBeTrue();

        $repeat = $command('remote-sync/pull', 'staging', '--files', '--force', '--json');
        expect($repeat['status'])->toBe('unchanged');
        mkdir("$dir/local/storage/app/uploads");
        file_put_contents("$dir/local/storage/app/uploads/nested.txt", 'nested');
        rename("$dir/staging/storage/app", "$dir/staging/storage/original");
        $scope = ['--files', '--path=app/uploads', '--json'];
        $preview = $command('remote-sync/push', 'staging', '--dry-run', ...$scope);
        expect($preview['plan']['transfers'])->toBe(1)
            ->and(is_dir("$dir/staging/storage/app"))->toBeFalse();
        $apply = $command('remote-sync/push', 'staging', '--force', '--expect='.$preview['plan_id'], ...$scope);
        expect($apply['status'])->toBe('completed')
            ->and(file_get_contents("$dir/staging/storage/app/uploads/nested.txt"))->toBe('nested')
            ->and(is_file("$dir/staging/storage/app/photo.txt"))->toBeFalse();

        // Repeat with a database import and a missing parent, then pull into a fresh tree.
        rename("$dir/staging/storage/app", "$dir/staging/storage/first-push");
        $db->exec('UPDATE local.posts SET id = 99');
        $preview = $command('remote-sync/push', 'staging', '--database', '--dry-run', ...$scope);
        $push = $command('remote-sync/push', 'staging', '--database', '--force', '--expect='.$preview['plan_id'], ...$scope);
        expect($push['status'])->toBe('completed')
            ->and($db->query('SELECT id FROM staging.posts')->fetchColumn())->toBe(99)
            ->and(is_dir("$dir/staging/storage/.remote-sync/active"))->toBeFalse();

        expect(file_get_contents("$dir/staging/storage/app/uploads/nested.txt"))->toBe('nested');
        rename("$dir/local/storage/app", "$dir/local/storage/original");
        $nested = $command('remote-sync/pull', 'staging', '--force', ...$scope);
        expect($nested['status'])->toBe('completed')
            ->and(file_get_contents("$dir/local/storage/app/uploads/nested.txt"))->toBe('nested');

        // Exercise the exact recovery archive, including its compression and GTID handling.
        (new Process(
            [PHP_BINARY, 'craft', 'db/restore', $pull['backup']['path'], '--drop-all-tables', '--interactive=0'],
            "$dir/local"
        ))->mustRun();
        expect($db->query('SELECT id FROM local.posts')->fetchColumn())->toBe(7);
    } finally {
        $server?->stop(10);
        FileHelper::removeDirectory($dir);
    }
});
