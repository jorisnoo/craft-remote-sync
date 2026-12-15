<?php

namespace Noo\CraftRemoteSync\console\controllers;

use Craft;
use craft\console\Controller;
use Noo\CraftRemoteSync\Sync\Run;

/** Read a local run receipt as JSON. */
class StatusController extends Controller
{
    public $defaultAction = 'index';
    public bool $json = true;

    public function options($actionID): array
    {
        return [...parent::options($actionID), 'json'];
    }

    public function actionIndex(string $id): int
    {
        return Run::status(Craft::$app->getPath()->getStoragePath(false), $id, fn ($data) => $this->stdout($data."\n"));
    }
}
