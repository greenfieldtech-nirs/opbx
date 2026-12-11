<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * T-030 placeholder for the concurrency lane (phpunit.concurrency.xml, scripts/test-concurrency.sh).
 * Proves the lane's two promises: Redis locks are shared between real processes, and
 * env set for a child process reaches its config.
 */
#[Group('concurrency')]
class RedisLockSharedBetweenProcessesTest extends TestCase
{
    private const BASE_URL = 'https://concurrency-lane.invalid';

    public function test_lock_held_by_process_a_blocks_process_b_and_child_env_reaches_config(): void
    {
        // Proves the concurrency configuration is the one in use (phpunit.xml.dist forces array).
        $this->assertSame('redis', config('cache.default'));

        $name = 'concurrency-lane-'.bin2hex(random_bytes(4));
        $a = $this->spawn('hold', $name);

        try {
            stream_set_timeout($a['pipes'][1], 30);
            $this->assertSame('ACQUIRED', trim((string) fgets($a['pipes'][1])), 'process A takes the lock');

            $b = $this->runToEnd('try', $name);
            $this->assertSame('BLOCKED '.self::BASE_URL, $b, 'process B is blocked while A holds the lock');

            fwrite($a['pipes'][0], "\n"); // A releases
            fclose($a['pipes'][0]);
            $this->assertSame(0, proc_close($a['proc']));
            $a = null;

            $c = $this->runToEnd('try', $name);
            $this->assertSame('ACQUIRED '.self::BASE_URL, $c, 'the lock is free again after A releases');
        } finally {
            if ($a !== null) {
                proc_terminate($a['proc']);
                proc_close($a['proc']);
            }
        }
    }

    /** @return array{proc: resource, pipes: array<int, resource>} */
    private function spawn(string $mode, string $lockName): array
    {
        $env = array_merge(getenv(), ['CLOUDONIX_API_BASE_URL' => self::BASE_URL]);
        $proc = proc_open(
            [PHP_BINARY, __DIR__.'/../../Support/redis_lock_child.php', $mode, $lockName],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        $this->assertIsResource($proc);

        return ['proc' => $proc, 'pipes' => $pipes];
    }

    private function runToEnd(string $mode, string $lockName): string
    {
        $p = $this->spawn($mode, $lockName);
        stream_set_timeout($p['pipes'][1], 30);
        $out = trim((string) stream_get_contents($p['pipes'][1]));
        $err = trim((string) stream_get_contents($p['pipes'][2]));
        $this->assertSame(0, proc_close($p['proc']), "child failed: {$err}");

        return $out;
    }
}
