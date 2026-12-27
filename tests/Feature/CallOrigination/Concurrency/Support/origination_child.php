<?php

declare(strict_types=1);

// Persistent child process for the call-origination race tests (T-032). A separate OS process, so it
// has its own MySQL connection and Redis connection. Usage: php origination_child.php child|worker
//
// child:  boots, prints READY, then reads one JSON command per stdin line and prints one JSON result line.
//         Every command carries "barrier" and "parties": the child increments a Redis counter and spins
//         until all parties arrived, so the operations start together. Commands (op):
//           place  {id}                         handle PlaceCallOrigination for the row, inline
//           sweep                               run call-origination:expire-queued
//           http   {token, key, body}           POST /api/v1/call-originations through the HTTP kernel
// worker: runs the real `queue:work redis --queue=call-origination` loop and prints the worker-token
//         config it sees when the first job starts (SR-27).
// The same safety guard as Tests\TestCase runs after the app boots (exit 1 on an unsafe environment).
use App\Jobs\PlaceCallOrigination;
use App\Services\CallOrigination\CallOriginationTransitions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Tests\Support\TestEnvironmentGuard;

require __DIR__.'/../../../../../vendor/autoload.php';

try {
    TestEnvironmentGuard::assertEnvironment();
    $app = require __DIR__.'/../../../../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    TestEnvironmentGuard::assertConnections();
    TestEnvironmentGuard::assertRedis();
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}

$tokens = static fn (): array => [
    'dialer' => config('services.dialer_worker.token'),
    'dialer_secondary' => config('services.dialer_worker.token_secondary'),
    'amd' => config('services.amd_worker.api_token'),
    'acd' => config('services.acd_worker.api_token'),
];

if (($argv[1] ?? '') === 'worker') {
    Event::listen(JobProcessing::class, static function () use ($tokens): void {
        echo json_encode(['worker_tokens' => $tokens()])."\n";
    });
    echo "READY\n";
    Artisan::call('queue:work', ['connection' => 'redis', '--queue' => PlaceCallOrigination::QUEUE, '--sleep' => 1, '--tries' => 1, '--timeout' => 20, '--max-time' => 120]);
    exit(0);
}

// Warm up: own DB connection open, container bindings resolved, so the timed part is only the operation.
DB::select('select 1');
app(CallOriginationTransitions::class);
Redis::connection('default')->ping();
echo "READY\n";

while (($line = fgets(STDIN)) !== false) {
    $cmd = json_decode($line, true);
    if (! is_array($cmd)) {
        continue;
    }

    $barrier = 'barrier:'.$cmd['barrier'];
    Redis::connection('default')->incr($barrier);
    $deadline = microtime(true) + 10;
    while ((int) Redis::connection('default')->get($barrier) < (int) $cmd['parties'] && microtime(true) < $deadline) {
        usleep(100);
    }
    $started = microtime(true);
    if (($cmd['delay_ms'] ?? 0) > 0) {
        usleep((int) $cmd['delay_ms'] * 1000);
    }

    $result = ['op' => $cmd['op']];
    try {
        switch ($cmd['op']) {
            case 'place':
                app()->call([new PlaceCallOrigination((int) $cmd['id']), 'handle']);
                break;
            case 'sweep':
                $result['exit'] = Artisan::call('call-origination:expire-queued');
                break;
            case 'http':
                app('auth')->forgetGuards();
                $request = Request::create('/api/v1/call-originations', 'POST', [], [], [], [
                    'CONTENT_TYPE' => 'application/json',
                    'HTTP_ACCEPT' => 'application/json',
                    'HTTP_AUTHORIZATION' => 'Bearer '.$cmd['token'],
                    'HTTP_IDEMPOTENCY_KEY' => (string) ($cmd['key'] ?? ''),
                ], json_encode($cmd['body']));
                $response = app(HttpKernel::class)->handle($request);
                $result['status'] = $response->getStatusCode();
                $result['replayed'] = $response->headers->get('Idempotent-Replayed');
                $result['body'] = json_decode((string) $response->getContent(), true);
                break;
            default:
                throw new RuntimeException('unknown op');
        }
    } catch (Throwable $e) {
        // SQLSTATE 40001 on the claim: MySQL chose it as the deadlock victim (not retried). Reported apart, so the race test can still check its invariants.
        // The sweep retries its own deadlocks (T-057); one that survives the retries is a real error and falls through to the error report below.
        if ($cmd['op'] === 'place' && str_contains($e->getMessage(), 'SQLSTATE[40001]')) {
            $result['deadlock'] = $cmd['op'];
            // As the worker does for a failed job (tries = 1): failed() expires the row if it is still queued.
            (new PlaceCallOrigination((int) $cmd['id']))->failed($e);
            $result['started'] = $started;
            echo json_encode($result)."\n";

            continue;
        }
        $result['error'] = $e::class;
        $result['code'] = $e instanceof PDOException ? $e->getCode() : ($e->getPrevious() instanceof PDOException ? $e->getPrevious()->getCode() : null);
    }
    $result['started'] = $started;

    echo json_encode($result)."\n";
}
