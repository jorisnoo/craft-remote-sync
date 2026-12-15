<?php

namespace Noo\CraftRemoteSync\Snapshots;

use Noo\CraftRemoteSync\Process\ProcessResult;
use Noo\CraftRemoteSync\Process\ProcessRunner;
use Noo\CraftRemoteSync\Process\SymfonyProcessRunner;
use Noo\CraftRemoteSync\Remotes\Connection;
use Noo\CraftRemoteSync\Remotes\RemoteInfo;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Database snapshot lifecycle over Craft's native remote-sync/db/backup and db/restore.
 *
 * Two kinds of files by prefix: an ephemeral transfer snapshot (remote-sync-),
 * always cleaned up, and a kept backup (pre-pull- or pre-push-) taken before a
 * side is overwritten. Transfer snapshots are stored plain (.sql) so their
 * MariaDB sandbox header can be stripped before restore; kept backups are zipped.
 */
class Snapshots
{
    /** @var list<string> Name prefixes of snapshots created by this package. */
    public const NAME_PREFIXES = ['remote-sync-', 'pre-pull-', 'pre-push-'];

    private ProcessRunner $runner;

    public function __construct(
        private Connection $connection,
        private RemoteInfo $info,
        ?ProcessRunner $runner = null,
    ) {
        $this->runner = $runner ?? new SymfonyProcessRunner();
    }

    public const ZIP_CHECK = <<<'PHP'
        $zip = new ZipArchive();
        if ($zip->open($argv[1], ZipArchive::CHECKCONS) !== true || $zip->numFiles !== 1) {
            exit(1);
        }
        $entry = $zip->statIndex(0);
        if (!$entry || !$entry['size'] || !str_ends_with($entry['name'], '.sql')) {
            exit(1);
        }
        $file = $zip->getStream($entry['name']);
        $hash = hash_init('crc32b');
        exit($file && hash_update_stream($hash, $file) === $entry['size']
            && hash_final($hash) === sprintf('%08x', $entry['crc']) ? 0 : 1);
        PHP;

    // Naming

    public static function transferName(): string
    {
        return static::uniqueName('remote-sync');
    }

    public static function pullBackupName(): string
    {
        return static::uniqueName('pre-pull');
    }

    public static function pushBackupName(): string
    {
        return static::uniqueName('pre-push');
    }

    private static function uniqueName(string $prefix): string
    {
        return $prefix.'-'.date('Y-m-d-H-i-s').'-'.bin2hex(random_bytes(4));
    }

    public static function isOwnSnapshot(string $name): bool
    {
        foreach (self::NAME_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }

    // Local storage

    public static function localDir(): string
    {
        return \Craft::$app->getPath()->getDbBackupPath();
    }

    public static function localPath(string $name): string
    {
        return static::localDir().DIRECTORY_SEPARATOR.$name.'.sql';
    }

    /**
     * Create a local database backup at a controlled name. Transfer snapshots
     * are left plain so they can be sanitised; kept backups are zipped.
     *
     * @return string the path of the created file
     */
    public function createLocal(string $name, bool $zip = false): string
    {
        $target = static::localDir().DIRECTORY_SEPARATOR.$name.'.sql';

        $args = [PHP_BINARY, static::craftBinary(), 'remote-sync/db/backup', $target, '--overwrite', '--interactive=0'];

        if ($zip) {
            $args[] = '--zip';
        }

        $result = $this->runner->run($args, $this->connection->transferTimeout());

        if (!$result->successful()) {
            throw new RuntimeException('Failed to create local backup: '.trim($result->errorOutput()));
        }

        $file = $zip ? "{$target}.zip" : $target;
        if (!is_file($file) || !filesize($file)) {
            throw new RuntimeException("Missing or empty database backup: {$file}");
        }

        return $file;
    }

    /**
     * List local snapshot files, newest first.
     *
     * @return array<int, array{name: string, path: string, mtime: int}>
     */
    public static function listLocal(): array
    {
        $dir = \Craft::$app->getPath()->getDbBackupPath(false);
        $sql = glob($dir.'/*.sql');
        $zip = glob($dir.'/*.sql.zip');
        $files = $sql === false || $zip === false ? false : array_merge($sql, $zip);
        if ($files === false || (file_exists($dir) && (!is_dir($dir) || !is_readable($dir) || !is_executable($dir)))) {
            throw new RuntimeException('Cannot list local snapshots.');
        }
        $snapshots = [];

        foreach ($files as $file) {
            if (!is_file($file) || is_link($file) || ($mtime = filemtime($file)) === false) {
                throw new RuntimeException('Invalid local snapshot inventory.');
            }
            $snapshots[] = [
                'name' => static::stripExtension(basename($file)),
                'path' => $file,
                'mtime' => $mtime,
            ];
        }

        usort($snapshots, fn (array $a, array $b) => [$b['mtime'], $b['path']] <=> [$a['mtime'], $a['path']]);

        return $snapshots;
    }

    public static function deleteLocal(string $name): bool
    {
        $deleted = false;

        foreach (['.sql', '.sql.zip', '.sql.sanitize.tmp'] as $extension) {
            $path = static::localDir().DIRECTORY_SEPARATOR.$name.$extension;

            if (file_exists($path)) {
                $deleted = unlink($path) || $deleted;
            }
        }

        return $deleted;
    }

    public function verifyIntegrity(string $name): bool
    {
        $path = static::localPath($name);

        return is_file($path) && filesize($path) > 0;
    }

    /**
     * Restore a downloaded transfer snapshot into the local database. Strips
     * the MariaDB sandbox header first, then drops all tables and restores.
     */
    public function restoreLocal(string $name): ProcessResult
    {
        $path = static::localPath($name);

        if (!$this->verifyIntegrity($name)) {
            throw new RuntimeException("Empty or missing backup: {$path}");
        }
        static::sanitize($path);

        $args = [PHP_BINARY, static::craftBinary(), 'db/restore', $path, '--drop-all-tables', '--interactive=0'];

        return $this->runner->run($args, $this->connection->transferTimeout());
    }

    // Remote storage

    public function remotePath(string $name): string
    {
        return $this->info->backupDir().'/'.$name.'.sql';
    }

    public function createRemote(string $name, bool $zip = false): ProcessResult
    {
        $this->ensureRemoteBackupDir();

        $target = escapeshellarg($this->info->backupDir().'/'.$name.'.sql');
        $arguments = 'remote-sync/db/backup '.$target.($zip ? ' --zip' : '').' --overwrite --interactive=0';

        return $this->connection->craft($this->info, $arguments, $this->connection->transferTimeout());
    }

    public function loadRemote(string $name): ProcessResult
    {
        $path = escapeshellarg($this->remotePath($name));

        return $this->connection->craft(
            $this->info,
            'db/restore '.$path.' --drop-all-tables --interactive=0',
            $this->connection->transferTimeout(),
        );
    }

    public function deleteRemote(string $name): ProcessResult
    {
        $sql = escapeshellarg($this->info->backupDir().'/'.$name.'.sql');
        $zip = escapeshellarg($this->info->backupDir().'/'.$name.'.sql.zip');

        return $this->connection->run("rm -f {$sql} {$zip}", $this->connection->remoteTimeout());
    }

    public function pruneRemoteFile(string $path): ProcessResult
    {
        $target = $this->info->backupDir().'/'.basename($path);

        return $this->connection->run('rm -f '.escapeshellarg($target), $this->connection->remoteTimeout());
    }

    public function download(string $name): ProcessResult
    {
        $dir = static::localDir();

        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $args = $this->rsyncBase();
        $args[] = $this->connection->sshTarget().':'.$this->remotePath($name);
        $args[] = $dir.DIRECTORY_SEPARATOR;

        return $this->runner->run($args, $this->connection->transferTimeout());
    }

    public function upload(string $name): ProcessResult
    {
        $this->ensureRemoteBackupDir();

        $args = $this->rsyncBase();
        $args[] = static::localPath($name);
        $args[] = $this->connection->sshTarget().':'.$this->info->backupDir().'/';

        return $this->runner->run($args, $this->connection->transferTimeout());
    }

    /**
     * List snapshot files in the remote backup directory, newest first.
     *
     * @return array<int, array{name: string, path: string, mtime: int}>
     */
    public function listRemote(): array
    {
        $dir = escapeshellarg($this->info->backupDir());
        $names = "\\( -name '*.sql' -o -name '*.sql.zip' \\)";
        $command = "if [ ! -e {$dir} ]; then test -x ".escapeshellarg($this->info->storagePath())."; exit $?; fi; "
            ."test -d {$dir} && test -r {$dir} && test -x {$dir} || exit 1; "
            ."if stat -c '%Y' {$dir} >/dev/null 2>&1; then fmt=\"-c\"; else fmt=\"-f\"; fi; "
            ."if [ \"\$fmt\" = -c ]; then find {$dir} -maxdepth 1 -type f {$names} -exec stat -c '%Y %n' {} +; "
            ."else find {$dir} -maxdepth 1 -type f {$names} -exec stat -f '%m %N' {} +; fi";

        $result = $this->connection->run($command, $this->connection->remoteTimeout());
        if (!$result->successful()) {
            throw new RuntimeException('Could not list remote snapshots.');
        }

        $snapshots = [];

        foreach (array_filter(explode("\n", trim($result->output()))) as $line) {
            $parts = preg_split('/\s+/', trim($line), 2);

            if (!$parts || count($parts) !== 2 || !ctype_digit($parts[0])) {
                throw new RuntimeException('Invalid remote snapshot inventory.');
            }

            [$mtime, $path] = $parts;
            $snapshots[] = [
                'name' => static::stripExtension(basename($path)),
                'path' => $path,
                'mtime' => (int) $mtime,
            ];
        }

        usort($snapshots, static fn ($a, $b) => [$b['mtime'], $b['path']] <=> [$a['mtime'], $a['path']]);

        return $snapshots;
    }

    // Helpers

    private function ensureRemoteBackupDir(): void
    {
        $result = $this->connection->run(
            'mkdir -p '.escapeshellarg($this->info->backupDir()),
            $this->connection->remoteTimeout(),
        );
        if (!$result->successful()) {
            throw new RuntimeException('Could not create remote backup directory '.$this->info->backupDir().': '.trim($result->errorOutput()));
        }
    }

    /**
     * @return list<string>
     */
    private function rsyncBase(): array
    {
        // Snapshot names are unique per run; a partial dump is never resumed.
        $args = ['rsync', '-az', '-e', $this->connection->shell()];

        return $args;
    }

    private static function stripExtension(string $filename): string
    {
        foreach (['.sql.zip', '.sql'] as $extension) {
            if (str_ends_with($filename, $extension)) {
                return substr($filename, 0, -strlen($extension));
            }
        }

        return $filename;
    }

    private static function craftBinary(): string
    {
        return \Craft::getAlias('@root').DIRECTORY_SEPARATOR.'craft';
    }

    /**
     * Only rewrite dumps with a MariaDB header. Never replace the source
     * until the complete, nonempty payload can be read back from disk.
     */
    public static function sanitize(string $path): void
    {
        if (!is_file($path)) {
            return;
        }

        $magic = file_get_contents($path, false, null, 0, 2);
        if ($magic === false) {
            throw new RuntimeException("Could not read backup: {$path}");
        }
        $gzip = $magic === "\x1f\x8b";
        if ($gzip) {
            self::verifyArchive($path);
        }
        $prefix = $gzip ? 'compress.zlib://' : '';
        $in = fopen($prefix.$path, 'rb');
        if ($in === false) {
            throw new RuntimeException("Could not read backup: {$path}");
        }

        $tmp = null;
        $out = null;
        try {
            $first = fgets($in, 1024);
            if ($first === false) {
                throw new RuntimeException("Empty or unreadable backup: {$path}");
            }
            if (!preg_match('~^/\*M?!999999\\\\-~', $first)) {
                return;
            }
            if (!str_ends_with($first, "\n")) {
                throw new RuntimeException("Incomplete MariaDB header: {$path}");
            }

            $tmp = $path.'.sanitize.tmp';
            $out = fopen($prefix.$tmp, 'wb');
            if ($out === false) {
                throw new RuntimeException("Could not open temporary backup: {$tmp}");
            }
            $hash = hash_init('sha256');
            $bytes = 0;
            while (!feof($in)) {
                $chunk = fread($in, 65536);
                if ($chunk === false || ($chunk === '' && !feof($in))) {
                    throw new RuntimeException("Could not read backup: {$path}");
                }
                if ($chunk === '') {
                    break;
                }
                if (fwrite($out, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException("Incomplete backup write: {$tmp}");
                }
                hash_update($hash, $chunk);
                $bytes += strlen($chunk);
            }
            if (!$gzip && $bytes + strlen($first) !== fstat($in)['size']) {
                throw new RuntimeException("Incomplete backup read: {$path}");
            }
            if (!fclose($out) || !fclose($in) || $bytes === 0) {
                throw new RuntimeException("Incomplete backup: {$path}");
            }
            if ($gzip) {
                self::verifyArchive($tmp);
            }
            if (hash_file('sha256', $prefix.$tmp) !== hash_final($hash) || !rename($tmp, $path)) {
                throw new RuntimeException("Could not publish verified backup: {$path}");
            }
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }
            if (is_resource($out)) {
                fclose($out);
            }
            if ($tmp !== null && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    private static function verifyArchive(string $path): void
    {
        (new Process(['gzip', '-t', '--', $path]))->setTimeout(null)->mustRun();
    }
}
