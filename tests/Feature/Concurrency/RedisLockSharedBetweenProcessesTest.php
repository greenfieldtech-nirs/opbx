<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use PHPUnit\Framework\Attributes\Group;
use Tests\ConcurrencyTestCase;

/**
 * T-030 placeholder for the concurrency lane (scripts/test-concurrency.sh, --group=concurrency).
 * Proves the lane's promises: Redis locks are shared between real processes, env set for a
 * child reaches its config, and a child with an unsafe environment refuses to start.
 */
#[Group('concurrency')]
class RedisLockSharedBetweenProcessesTest extends ConcurrencyTestCase
{
    private const BASE_URL = 'https://concurrency-lane.invalid';

    public function test_lock_held_by_process_a_blocks_process_b_and_child_env_reaches_config(): void
    {
        $this->assertSame('redis', config('cache.default'));

        $name = 'concurrency-lane-'.bin2hex(random_bytes(4));
        $env = ['CLOUDONIX_API_BASE_URL' => self::BASE_URL];
        $a = $this->spawn('hold', $name, $env);

        try {
            $this->assertSame('ACQUIRED', $this->readLine($a), 'process A takes the lock');

            $b = $this->finish($this->spawn('try', $name, $env));
            $this->assertSame(0, $b['code'], $b['err']);
            $this->assertSame('BLOCKED '.self::BASE_URL, $b['out'], 'process B is blocked while A holds the lock');

            fwrite($a['pipes'][0], "\n"); // A releases
            $this->assertSame(0, $this->finish($a)['code']);
            $a = null;

            $c = $this->finish($this->spawn('try', $name, $env));
            $this->assertSame('ACQUIRED '.self::BASE_URL, $c['out'], 'the lock is free again after A releases');
        } finally {
            if ($a !== null) {
                $this->terminate($a);
            }
        }
    }

    public function test_spawn_rejects_connection_overrides(): void
    {
        foreach (['DB_HOST', 'DB_DATABASE', 'REDIS_HOST', 'REDIS_URL', 'APP_ENV', 'DB_URL'] as $key) {
            try {
                $this->spawn('try', 'x', [$key => 'other']);
                $this->fail("spawn accepted an override of {$key}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_child_guard_refuses_a_non_test_database_host(): void
    {
        $r = $this->finish($this->spawnUnchecked('try', 'guard-'.bin2hex(random_bytes(4)), ['DB_HOST' => 'other']));

        $this->assertNotSame(0, $r['code'], 'child output: '.$r['out'].' | '.$r['err']);
        $this->assertStringContainsString('Refusing to run tests', $r['out'].$r['err']);
    }
}
