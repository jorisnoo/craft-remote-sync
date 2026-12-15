<?php

namespace Noo\CraftRemoteSync\Snapshots;

use Craft;
use Noo\CraftRemoteSync\Sync\SyncFailure;

final class Inventory
{
    public static function capture(): array
    {
        $db = Craft::$app->getDb();
        if (!$db->getIsMysql() || $db->getIsMaria()) {
            throw new SyncFailure('unsupported_driver', 'Craft database sync requires MySQL on both endpoints.');
        }
        $config = Craft::$app->getConfig()->getGeneral();
        if ($config->backupCommand !== null || $config->restoreCommand !== null) {
            throw new SyncFailure('unsupported_format', 'Use the default Craft MySQL backup and restore commands.');
        }
        $tables = $db->getSchema()->getTableNames('', true);
        sort($tables);

        return [
            'protocol' => 1,
            'driver' => 'mysql',
            'environment' => Craft::$app->env,
            'database_id' => hash('sha256', $db->dsn),
            'tables' => $tables,
            'ignored_data' => $db->getIgnoredBackupTables(),
        ];
    }
}
