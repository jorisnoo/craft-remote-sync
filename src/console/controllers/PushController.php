<?php

namespace Noo\CraftRemoteSync\console\controllers;

use Noo\CraftRemoteSync\Sync\Direction;

/** Push a database, storage files or both. Use --dry-run --json for a preview. */
class PushController extends SyncController
{
    protected Direction $direction = Direction::Push;
}
