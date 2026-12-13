<?php

declare(strict_types=1);

namespace Tests\Unit\CallOrigination;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CallOriginationConfigTest extends TestCase
{
    private const KEYS = [
        // key => [env var, default]
        'max_concurrent' => ['CALL_ORIGINATION_MAX_CONCURRENT', 10],
        'max_per_minute' => ['CALL_ORIGINATION_MAX_PER_MINUTE', 30],
        'ring_timeout' => ['CALL_ORIGINATION_RING_TIMEOUT', 30],
        'idempotency_ttl' => ['CALL_ORIGINATION_IDEMPOTENCY_TTL', 86400],
        'max_call_seconds' => ['CALL_ORIGINATION_MAX_CALL_SECONDS', 14400],
        'max_external_call_seconds' => ['CALL_ORIGINATION_MAX_EXTERNAL_CALL_SECONDS', 3600],
        'max_queue_seconds' => ['CALL_ORIGINATION_MAX_QUEUE_SECONDS', 30],
        'provider_timeout' => ['CALL_ORIGINATION_PROVIDER_TIMEOUT', 5],
        'lock_wait_seconds' => ['CALL_ORIGINATION_LOCK_WAIT_SECONDS', 3],
    ];

    protected function tearDown(): void
    {
        foreach (self::KEYS as [$env]) {
            putenv($env);
            unset($_ENV[$env], $_SERVER[$env]);
        }

        parent::tearDown();
    }

    /** @return array<string, array{string, int}> */
    public static function queueSecondsCases(): array
    {
        return [
            'zero clamps up to 1' => ['0', 1],
            'above the ceiling clamps to 120' => ['500', 120],
            'empty gives 30' => ['', 30],
            'non-numeric gives 30' => ['soon', 30],
            'in range is kept' => ['45', 45],
        ];
    }

    #[DataProvider('queueSecondsCases')]
    public function test_max_queue_seconds_is_clamped_in_the_config_file(string $env, int $expected): void
    {
        $_ENV['CALL_ORIGINATION_MAX_QUEUE_SECONDS'] = $_SERVER['CALL_ORIGINATION_MAX_QUEUE_SECONDS'] = $env;
        putenv("CALL_ORIGINATION_MAX_QUEUE_SECONDS={$env}");

        $this->assertSame($expected, $this->loadConfig()['max_queue_seconds']);
    }

    public function test_the_config_has_exactly_the_nine_keys(): void
    {
        $this->assertEqualsCanonicalizing(array_keys(self::KEYS), array_keys($this->loadConfig()));
    }

    public function test_every_key_has_its_default(): void
    {
        $config = $this->loadConfig();

        foreach (self::KEYS as $key => [, $default]) {
            $this->assertSame($default, $config[$key], "default of {$key}");
        }
    }

    public function test_every_key_follows_its_env_var(): void
    {
        foreach (self::KEYS as [$env]) {
            $_ENV[$env] = $_SERVER[$env] = '7';
            putenv("{$env}=7");
        }

        $config = $this->loadConfig();

        foreach (array_keys(self::KEYS) as $key) {
            $this->assertSame(7, $config[$key], "env override of {$key}");
        }
    }

    /**
     * @return array<string, int>
     */
    private function loadConfig(): array
    {
        return require config_path('call_origination.php');
    }
}
