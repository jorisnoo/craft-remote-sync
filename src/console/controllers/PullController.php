<?php

namespace Noo\CraftRemoteSync\console\controllers;

use Noo\CraftRemoteSync\Sync\Direction;

/** Pull a database, storage files or both. Use --dry-run --json for a preview. */
class PullController extends SyncController
{
    protected Direction $direction = Direction::Pull;
}
