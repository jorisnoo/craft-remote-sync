<?php

// Minimal Craft console for the private MySQL fixture. No site or project config is read.
use craft\console\controllers\DbController;
use craft\db\Connection;
use craft\db\mysql\Schema;
use craft\services\Path;
use Noo\CraftRemoteSync\Module;
use yii\console\Application;

error_reporting(E_ALL & ~E_DEPRECATED);
require dirname(__DIR__, 2).'/vendor/autoload.php';
require dirname(__DIR__).'/Pest.php';

$root = getcwd();
$site = basename($root);
$base = dirname($root);
if (!in_array($site, ['local', 'staging'], true) || !is_file($base.'/fixture')) {
    exit(2);
}

$app = new class ([
    'id' => 'fixture', 'basePath' => $root, 'language' => 'en',
    'aliases' => ['@root' => $root, '@storage' => $root.'/storage'],
    'components' => [
        'db' => ['class' => Connection::class, 'username' => 'root', 'password' => '',
            'dsn' => "mysql:unix_socket=$base/mysql.sock;dbname=$site", 'schemaMap' => ['mysql' => Schema::class]],
        'path' => Path::class, 'cache' => \yii\caching\ArrayCache::class,
    ],
]) extends Application {
    public string $env = 'staging';

    public function getPath(): Path
    {
        return $this->get('path');
    }

    public function getConfig(): object
    {
        return new class () {
            public function getGeneral(): object
            {
                static $general;

                return $general ??= (object) ['useFileLocks' => false, 'backupCommand' => null, 'restoreCommand' => null, 'maxBackups' => false, 'defaultDirMode' => 0775, 'defaultFileMode' => null];
            }

            public function getDb(): object
            {
                return new class () {
                    public function getCharset(): string
                    {
                        return 'utf8mb4';
                    }
                };
            }

            public function getConfigFromFile($file): array
            {
                return ['remotes' => ['staging' => ['path' => dirname(getcwd()).'/staging', 'host' => 'fixture.test', 'push' => true]]];
            }
        };
    }
};
Craft::setAlias('@app', realpath(dirname(__DIR__, 2).'/vendor/craftcms/cms/src'));
$module = new Module('remote-sync', $app);
$app->setModule('remote-sync', $module);
if ($argv[1] === 'db/restore') {
    $app->controllerMap['db'] = DbController::class;
} elseif (in_array($argv[1], ['up', 'clear-caches/all'], true)) {
    // No project migrations or cache in this fixture.
    exit(0);
}
exit($app->run());
