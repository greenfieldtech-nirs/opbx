<?php

declare(strict_types=1);

namespace Tests;

/**
 * Base for the concurrency lane (T-030). Concrete tests carry #[Group('concurrency')]; the default
 * run excludes that group (phpunit.xml.dist) and the lane selects it with --group=concurrency
 * (scripts/test-concurrency.sh). phpunit.xml.dist forces CACHE_STORE=array for every other test,
 * so this class switches the cache to Redis itself and gives each child the same setting.
 */
abstract class ConcurrencyTestCase extends TestCase
{
    /** The only env a test may add to a child besides the cache store (it ends in _URL but is not a connection). */
    private const ALLOWED_EXTRA_ENV = ['CLOUDONIX_API_BASE_URL'];

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'redis']);
        app('cache')->forgetDriver('redis');
    }

    /**
     * Spawn tests/Support/redis_lock_child.php. Rejects env overrides of DB_*, REDIS_*, APP_ENV and *_URL
     * (the child inherits the parent's checked test environment and runs the same guard on boot).
     *
     * @param  array<string, string>  $extraEnv
     * @return array{proc: resource, pipes: array<int, resource>}
     */
    protected function spawn(string $mode, string $lockName, array $extraEnv = []): array
    {
        foreach (array_keys($extraEnv) as $key) {
            if (in_array($key, self::ALLOWED_EXTRA_ENV, true)) {
                continue;
            }
            if (preg_match('/^(DB_|REDIS_)|^APP_ENV$|_URL$/', (string) $key) === 1) {
                throw new \InvalidArgumentException("A concurrency child may not override [{$key}].");
            }
        }

        return $this->spawnUnchecked($mode, $lockName, $extraEnv);
    }

    /**
     * No override filter: only for the test that proves the child's own guard refuses a bad environment.
     *
     * @param  array<string, string>  $extraEnv
     * @return array{proc: resource, pipes: array<int, resource>}
     */
    protected function spawnUnchecked(string $mode, string $lockName, array $extraEnv = []): array
    {
        $env = array_merge(getenv(), ['CACHE_STORE' => 'redis'], $extraEnv);
        $proc = proc_open(
            [PHP_BINARY, __DIR__.'/Support/redis_lock_child.php', $mode, $lockName],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        $this->assertIsResource($proc);

        return ['proc' => $proc, 'pipes' => $pipes];
    }

    /** First line from a child's stdout, or a failure after $seconds (the child is terminated). */
    protected function readLine(array $child, int $seconds = 30): string
    {
        $out = $child['pipes'][1];
        $deadline = microtime(true) + $seconds;
        $buf = '';
        while (! str_contains($buf, "\n")) {
            if (! $this->waitReadable($out, $deadline)) {
                $this->terminate($child);
                $this->fail("child produced no line within {$seconds} s");
            }
            $chunk = fread($out, 8192);
            if ($chunk === '' || $chunk === false) {
                break;
            }
            $buf .= $chunk;
        }

        return trim($buf);
    }

    /**
     * Wait for the child to exit and collect its output; terminate it and fail after $seconds.
     *
     * @return array{code: int, out: string, err: string}
     */
    protected function finish(array $child, int $seconds = 30): array
    {
        $deadline = microtime(true) + $seconds;
        $streams = [1 => $child['pipes'][1], 2 => $child['pipes'][2]];
        $data = [1 => '', 2 => ''];
        while ($streams !== []) {
            if (! $this->waitReadable($streams, $deadline)) {
                $this->terminate($child);
                $this->fail("child did not finish within {$seconds} s");
            }
            foreach ($streams as $i => $stream) {
                $chunk = fread($stream, 8192);
                if ($chunk === '' || $chunk === false) {
                    unset($streams[$i]);
                } else {
                    $data[$i] .= $chunk;
                }
            }
        }
        @fclose($child['pipes'][0]);

        return ['code' => proc_close($child['proc']), 'out' => trim($data[1]), 'err' => trim($data[2])];
    }

    protected function terminate(array $child): void
    {
        proc_terminate($child['proc']);
        proc_close($child['proc']);
    }

    /** @param  resource|array<int, resource>  $streams */
    private function waitReadable($streams, float $deadline): bool
    {
        $read = is_array($streams) ? $streams : [$streams];
        $w = $e = null;
        $left = $deadline - microtime(true);
        if ($left <= 0) {
            return false;
        }

        return stream_select($read, $w, $e, (int) $left, (int) (fmod($left, 1) * 1e6)) > 0;
    }
}
