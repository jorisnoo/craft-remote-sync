<?php

namespace Noo\CraftRemoteSync\console\controllers;

use craft\console\Controller;
use Noo\CraftRemoteSync\Snapshots\Inventory;

/** Read-only capability probe used by the other endpoint. */
class InfoController extends Controller
{
    public $defaultAction = 'index';

    public function actionIndex(): int
    {
        $this->stdout('REMOTE_SYNC_JSON='.json_encode(Inventory::capture(), JSON_THROW_ON_ERROR)."\n");

        return 0;
    }
}
