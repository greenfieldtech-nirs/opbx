<?php

declare(strict_types=1);

// Child process for the concurrency lane. Usage: php redis_lock_child.php hold|try <lock-name>
// hold: take the lock, print ACQUIRED, keep it until a line arrives on stdin.
// try:  attempt the lock once without waiting, print ACQUIRED or BLOCKED, then the configured API base URL.
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

[, $mode, $name] = $argv;
$lock = Illuminate\Support\Facades\Cache::lock($name, 30);
$got = $lock->get();

if ($mode === 'hold') {
    echo ($got ? 'ACQUIRED' : 'BLOCKED')."\n";
    if ($got) {
        fgets(STDIN);
        $lock->release();
    }

    exit(0);
}

echo ($got ? 'ACQUIRED' : 'BLOCKED').' '.config('cloudonix.api.base_url')."\n";
if ($got) {
    $lock->release();
}
