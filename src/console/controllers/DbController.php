<?php

namespace Noo\CraftRemoteSync\console\controllers;

use Craft;
use craft\console\Controller;
use craft\console\controllers\DbController as CraftDb;
use Symfony\Component\Process\Process;

/** Use Craft's backup machinery without copying server-wide replication state. */
final class DbController extends Controller
{
    public bool $zip = false;
    public bool $overwrite = false;

    public function options($actionID): array
    {
        return [...parent::options($actionID), 'zip', 'overwrite'];
    }

    public function actionBackup(string $path): int
    {
        $config = Craft::$app->getConfig()->getGeneral();
        if ($config->backupCommand !== null) {
            throw new \RuntimeException('The standard Craft MySQL backup command is required.');
        }
        $version = (new Process(['mysqldump', '--version']))->mustRun()->getOutput();
        try {
            if (!str_contains($version, 'MariaDB')) {
                $config->backupCommand = static fn ($command) => $command->addArg('--set-gtid-purged=OFF');
            }
            $controller = new CraftDb('db', Craft::$app, [
                'interactive' => false, 'zip' => $this->zip, 'overwrite' => $this->overwrite,
            ]);

            return $controller->actionBackup($path);
        } finally {
            $config->backupCommand = null;
        }
    }
}
