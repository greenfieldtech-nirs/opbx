<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination\Concurrency\Support;

use App\Jobs\PlaceCallOrigination;
use App\Models\CallOrigination;
use App\Scopes\OrganizationScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Tests\ConcurrencyTestCase;

/**
 * Base for the call-origination race tests (T-032). The rows are COMMITTED (no wrapping transaction), because
 * the children are separate OS processes with their own MySQL connections; the touched tables are truncated
 * before and after each test. The children talk to a fake provider (php -S) that records every request.
 */
abstract class OriginationRaceTestCase extends ConcurrencyTestCase
{
    use RefreshDatabase;

    /** No wrapping transaction: a child could not see uncommitted rows. */
    protected array $connectionsToTransact = [];

    protected string $providerUrl = '';

    private string $providerDir = '';

    /** @var resource|null */
    private $provider = null;

    /** @var list<array{proc: resource, pipes: array<int, resource>, buf: string, err: string}> */
    private array $children = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::allowStrayRequests(); // the in-process job talks to the fake provider on 127.0.0.1
        $this->truncateTouchedTables();
        Redis::connection('default')->flushdb();
        Redis::connection('cache')->flushdb();
        $this->startProvider();
        config(['cloudonix.api.base_url' => $this->providerUrl]);
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $i => $child) {
            $this->killChild($i);
        }
        $this->stopProvider();
        $this->truncateTouchedTables();

        parent::tearDown();
    }

    /** Tables written since their last truncate (AUTO_INCREMENT moved), so the cleanup is cheap. */
    private function truncateTouchedTables(): void
    {
        DB::statement('SET SESSION information_schema_stats_expiry = 0');
        $tables = DB::select(
            "SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND AUTO_INCREMENT > 1 AND TABLE_NAME <> 'migrations'"
        );
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $row) {
            DB::statement('TRUNCATE TABLE `'.str_replace('`', '', $row->t).'`');
        }
        DB::statement('SET FOREIGN_KEY_CHECKS = 1');
    }

    // ---- fake provider ----

    private function startProvider(): void
    {
        $this->providerDir = sys_get_temp_dir().'/fake-provider-'.bin2hex(random_bytes(4));
        mkdir($this->providerDir);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr((string) stream_socket_get_name($probe, false), strrpos((string) stream_socket_get_name($probe, false), ':') + 1);
        fclose($probe);

        $this->provider = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__.'/fake_provider.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            array_merge(getenv(), ['FAKE_PROVIDER_DIR' => $this->providerDir, 'PHP_CLI_SERVER_WORKERS' => '8']),
        );
        $this->assertIsResource($this->provider);

        $deadline = microtime(true) + 10;
        while (! ($sock = @fsockopen('127.0.0.1', $port))) {
            if (microtime(true) > $deadline) {
                $this->fail('the fake provider did not start');
            }
            usleep(50_000);
        }
        fclose($sock);
        $this->providerUrl = "http://127.0.0.1:{$port}";
    }

    private function stopProvider(): void
    {
        if ($this->provider !== null) {
            // PHP_CLI_SERVER_WORKERS forks workers that outlive a killed leader and keep the port: kill them first (collected by parent pid).
            $leader = (int) proc_get_status($this->provider)['pid'];
            $victims = array_merge($this->childPids($leader), [$leader]);
            foreach ($victims as $pid) {
                posix_kill($pid, SIGKILL);
            }
            proc_close($this->provider);
            $this->provider = null;
            $this->assertNoProviderProcess();
        }
        foreach (['log', 'mode', 'received'] as $file) {
            @unlink("{$this->providerDir}/{$file}");
        }
        @rmdir($this->providerDir);
    }

    /** @return list<int> direct children of $pid (Linux /proc: field 4 of /proc/N/stat is the parent pid, after the "(comm)" field) */
    private function childPids(int $pid): array
    {
        $children = [];
        foreach (glob('/proc/[0-9]*/stat') ?: [] as $stat) {
            $line = (string) @file_get_contents($stat);
            $after = substr($line, (int) strrpos($line, ')') + 2);
            if ((int) (explode(' ', $after)[1] ?? 0) === $pid) {
                $children[] = (int) basename(dirname($stat));
            }
        }

        return $children;
    }

    /** F-1 proof: no `php -S` for this provider's port is left running (a killed process may linger a moment as a zombie with an empty cmdline). */
    private function assertNoProviderProcess(): void
    {
        $needle = '127.0.0.1:'.parse_url($this->providerUrl, PHP_URL_PORT);
        $deadline = microtime(true) + 3;
        do {
            $left = array_filter(glob('/proc/[0-9]*/cmdline') ?: [], fn (string $f) => str_contains(str_replace("\0", ' ', (string) @file_get_contents($f)), "-S {$needle}"));
            if ($left === []) {
                return;
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);

        $this->fail('php -S processes for '.$needle.' are still running: '.implode(', ', array_map(fn ($f) => basename(dirname($f)), $left)));
    }

    /** Provider requests recorded so far. */
    protected function providerRequestCount(): int
    {
        $log = "{$this->providerDir}/log";

        return is_file($log) ? count(array_filter(explode("\n", (string) file_get_contents($log)))) : 0;
    }

    /** 'accept' (default) or 'hold' (the request stays open for 30 s after it is recorded). */
    protected function providerMode(string $mode): void
    {
        file_put_contents("{$this->providerDir}/mode", $mode);
    }

    protected function providerReceivedAHeldRequest(int $seconds = 10): bool
    {
        $deadline = microtime(true) + $seconds;
        while (! is_file("{$this->providerDir}/received")) {
            if (microtime(true) > $deadline) {
                return false;
            }
            usleep(20_000);
        }

        return true;
    }

    // ---- children ----

    /**
     * @param  'child'|'worker'  $kind
     * @param  array<string, string>  $env
     * @return int the child's index
     */
    protected function spawnChild(string $kind = 'child', array $env = []): int
    {
        $err = tempnam(sys_get_temp_dir(), 'orig-child-');
        $proc = proc_open(
            [PHP_BINARY, __DIR__.'/origination_child.php', $kind],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $err, 'w']],
            $pipes,
            null,
            array_merge(getenv(), ['CACHE_STORE' => 'redis', 'CLOUDONIX_API_BASE_URL' => $this->providerUrl], $env),
        );
        $this->assertIsResource($proc);
        $this->children[] = ['proc' => $proc, 'pipes' => $pipes, 'buf' => '', 'err' => $err];
        $index = array_key_last($this->children);
        $this->assertSame('READY', $this->childLine($index, 60), 'child '.$index.' failed to boot: '.(string) file_get_contents($err));

        return $index;
    }

    /** @return list<int> */
    protected function spawnChildren(int $count, array $env = []): array
    {
        return array_map(fn () => $this->spawnChild('child', $env), range(1, $count));
    }

    /** One row of the table, whatever organization it belongs to. */
    protected function row(int $id): CallOrigination
    {
        return CallOrigination::withoutGlobalScope(OrganizationScope::class)->findOrFail($id);
    }

    protected function rowCount(): int
    {
        return CallOrigination::withoutGlobalScope(OrganizationScope::class)->count();
    }

    protected function killChild(int $index): void
    {
        $child = &$this->children[$index];
        if (is_resource($child['proc'])) {
            proc_terminate($child['proc'], 9);
            @fclose($child['pipes'][0]);
            @fclose($child['pipes'][1]);
            proc_close($child['proc']);
        }
        @unlink($child['err']);
    }

    /** One line from the child's stdout, or a test failure after $seconds. */
    protected function childLine(int $index, int $seconds = 30): string
    {
        $child = &$this->children[$index];
        $deadline = microtime(true) + $seconds;
        while (($pos = strpos($child['buf'], "\n")) === false) {
            $read = [$child['pipes'][1]];
            $w = $e = null;
            $left = $deadline - microtime(true);
            if ($left <= 0 || stream_select($read, $w, $e, (int) $left, (int) (fmod($left, 1) * 1e6)) < 1) {
                $this->fail("child {$index} gave no line within {$seconds} s; stderr: ".(string) file_get_contents($child['err']));
            }
            $chunk = fread($child['pipes'][1], 8192);
            if ($chunk === '' || $chunk === false) {
                $this->fail("child {$index} closed its output; stderr: ".(string) file_get_contents($child['err']));
            }
            $child['buf'] .= $chunk;
        }
        $line = substr($child['buf'], 0, $pos);
        $child['buf'] = (string) substr($child['buf'], $pos + 1);

        return trim($line);
    }

    protected function sendToChild(int $index, array $command): void
    {
        fwrite($this->children[$index]['pipes'][0], json_encode($command)."\n");
    }

    /**
     * Send one command per child (the same barrier name), so all start together, and collect every result.
     *
     * @param  list<int>  $childIndexes
     * @param  list<array<string, mixed>>  $commands  one per child, in order
     * @return list<array<string, mixed>>
     */
    protected function race(array $childIndexes, array $commands, int $seconds = 30): array
    {
        $this->assertCount(count($childIndexes), $commands);
        $barrier = bin2hex(random_bytes(6));
        foreach ($childIndexes as $i => $index) {
            $this->sendToChild($index, $commands[$i] + ['barrier' => $barrier, 'parties' => count($childIndexes)]);
        }
        $results = [];
        foreach ($childIndexes as $index) {
            $results[] = json_decode($this->childLine($index, $seconds), true, flags: JSON_THROW_ON_ERROR);
        }
        foreach ($results as $result) {
            $this->assertArrayNotHasKey('error', $result, 'a child operation threw '.json_encode($result));
        }
        // The barrier did start them together (a sequential run would spread over the whole operation time).
        $starts = array_column($results, 'started');
        $this->assertLessThan(0.5, max($starts) - min($starts), 'the children did not start together');

        return $results;
    }

    /** Runs every PlaceCallOrigination job waiting on the real Redis queue, in this process, then returns. */
    protected function drainQueue(): void
    {
        Artisan::call('queue:work', ['connection' => 'redis', '--queue' => PlaceCallOrigination::QUEUE, '--stop-when-empty' => true, '--tries' => 1]);
    }
}
