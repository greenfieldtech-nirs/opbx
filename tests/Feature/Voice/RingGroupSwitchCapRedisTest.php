<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Services\VoiceRouting\RingGroupSwitchCap;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** T-076: production caches in Redis; the increment and the one-hour expiry must work there, not only in the array store. */
class RingGroupSwitchCapRedisTest extends TestCase
{
    private const KEY = 'ringgroup:switches:1:cap-redis-call';

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'redis']);
        Cache::forgetDriver('redis');
        Cache::forget(self::KEY);
    }

    protected function tearDown(): void
    {
        Cache::forget(self::KEY);
        parent::tearDown();
    }

    public function test_the_cap_counts_and_expires_in_redis(): void
    {
        $cap = new RingGroupSwitchCap;
        $request = new Request(['Session' => 'cap-redis-call']);

        $results = array_map(fn () => $cap->allows(1, $request), range(1, 6));

        $this->assertSame([true, true, true, true, true, false], $results);
        $this->assertSame(6, (int) Cache::get(self::KEY));
        $ttl = Cache::getStore()->connection()->ttl(config('cache.prefix').self::KEY);
        $this->assertGreaterThan(3500, $ttl, 'The counter must expire (about an hour), and an increment must not drop the expiry.');
        $this->assertLessThanOrEqual(3600, $ttl);
    }
}
