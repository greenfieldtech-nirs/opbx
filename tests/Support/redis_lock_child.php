<?php

declare(strict_types=1);

// Child process for the concurrency lane. Usage: php redis_lock_child.php hold|try <lock-name>
// hold: take the lock, print ACQUIRED (or BLOCKED), keep the lock until a line arrives on stdin.
// try:  attempt the lock once without waiting, print ACQUIRED or BLOCKED, then the configured API base URL.
// The same safety guard as Tests\TestCase runs right after the app boots: a child that would reach a
// non-test database or Redis refuses to start (exit 255).
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Tests\Support\TestEnvironmentGuard;

require __DIR__.'/../../vendor/autoload.php';

if (($argv[1] ?? '') !== 'hold' && ($argv[1] ?? '') !== 'try' || ($argv[2] ?? '') === '') {
    fwrite(STDERR, "usage: redis_lock_child.php hold|try <lock-name>\n");
    exit(2);
}
[, $mode, $name] = $argv;

// Caught and exited explicitly: once the app has booted, Laravel's exception handler would print the
// error but let the process exit 0.
try {
    TestEnvironmentGuard::assertEnvironment();
    $app = require __DIR__.'/../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    TestEnvironmentGuard::assertConnections();
    TestEnvironmentGuard::assertRedis();
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}

$lock = Cache::lock($name, 30);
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
