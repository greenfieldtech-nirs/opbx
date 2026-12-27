<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Jobs\PlaceCallOrigination;
use App\Models\CallOrigination;
use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\CallOrigination\Support\FakesCloudonixOrigination;
use Tests\TestCase;

/** The POST pushes onto the real redis queue connection (no sync override, no Queue::fake). */
final class OriginateCallRealRedisPushTest extends TestCase
{
    use FakesCloudonixOrigination;
    use RefreshDatabase;

    private const NUMBER = '+12025550123';

    private Organization $org;

    public function test_the_post_pushes_one_job_on_the_call_origination_queue_holding_only_the_id(): void
    {
        $redisConfig = config('queue.connections.redis');
        $this->setUpOrigination();
        config(['queue.connections.redis' => $redisConfig]); // undo the sync override
        $this->assertSame('redis', $redisConfig['driver']);

        $this->fakeProviderAccepts();
        $redis = Queue::connection('redis')->getConnection();
        $key = 'queues:'.PlaceCallOrigination::QUEUE;
        $redis->del($key);

        try {
            $response = $this->originate($this->grantedToken(), ['origin' => '101', 'destination' => self::NUMBER]);

            $response->assertStatus(202)->assertJsonPath('data.status', 'queued');
            $call = CallOrigination::firstOrFail();
            $this->assertSame('queued', $call->status->value);
            $this->assertSame(1, $redis->llen($key));
            $raw = $redis->lindex($key, 0);
            $payload = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(PlaceCallOrigination::class, $payload['displayName']);
            $this->assertSame(PlaceCallOrigination::QUEUE, $payload['data']['queue'] ?? PlaceCallOrigination::QUEUE);
            $job = unserialize($payload['data']['command']);
            $this->assertInstanceOf(PlaceCallOrigination::class, $job);
            $this->assertSame($call->id, $job->callOriginationId);
            $this->assertStringNotContainsString(self::NUMBER, $raw);
            $this->assertStringNotContainsString('2025550123', $raw);
            $this->assertNoProviderRequest();
        } finally {
            $redis->del($key);
        }
    }
}
