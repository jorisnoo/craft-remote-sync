<?php

use Noo\CraftRemoteSync\Support\CleanupStack;
use Noo\CraftRemoteSync\Sync\Run;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$run = new Run('pull', true, sys_get_temp_dir(), fn () => null);
exit($run->dispatch(function () use ($argv) {
    $cleanup = new CleanupStack();
    $cleanup->push('probe', static fn () => print("cleanup performed\n"));
    try {
        $child = pcntl_fork();
        if ($child < 0) {
            throw new RuntimeException('fork failed');
        }
        if ($child === 0) {
            exit(0);
        }
        pcntl_waitpid($child, $status);
        posix_kill(getmypid(), constant($argv[1]));
    } finally {
        $cleanup->run();
    }
}, fn ($json) => print($json), fn () => null));
