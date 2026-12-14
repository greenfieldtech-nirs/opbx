<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\CallOriginationOutcome;
use App\Jobs\PlaceCallOrigination;
use App\Models\CallOrigination;
use App\Models\CloudonixSettings;
use App\Models\Organization;
use App\Scopes\OrganizationScope;
use App\Services\CallOrigination\CallOriginationService;
use Illuminate\Cache\ArrayStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\CallOrigination\Support\ClaimThenThrowQueue;
use Tests\Feature\CallOrigination\Support\FakesCloudonixOrigination;
use Tests\TestCase;

final class OriginateCallIdempotencyTest extends TestCase
{
    use FakesCloudonixOrigination;
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrigination();
        config(['call_origination.lock_wait_seconds' => 0]);
    }

    /** @param  array<string, mixed>  $body */
    private function withKey(string $token, string $idempotencyKey, array $body = ['origin' => '101', 'destination' => '102']): TestResponse
    {
        return $this->withToken($token)->withHeader('Idempotency-Key', $idempotencyKey)->postJson('/api/v1/call-originations', $body);
    }

    /** An in-memory store that throws like a dead Redis on one operation: 'lock', 'get' or 'put'. */
    private function useCacheThatFailsOn(string $operation): void
    {
        Cache::extend('failing', fn () => Cache::repository(new class($operation) extends ArrayStore
        {
            public function __construct(private readonly string $failing)
            {
                parent::__construct();
            }

            // Only the idempotency keys fail: the route's rate limiter uses the same store.
            public function get($key)
            {
                return $this->failing === 'get' && str_starts_with($key, 'idem:') ? throw new RuntimeException('redis down') : parent::get($key);
            }

            public function put($key, $value, $seconds)
            {
                return $this->failing === 'put' && str_starts_with($key, 'idem:') ? throw new RuntimeException('redis down') : parent::put($key, $value, $seconds);
            }

            public function lock($name, $seconds = 0, $owner = null)
            {
                return $this->failing === 'lock' ? throw new RuntimeException('redis down') : parent::lock($name, $seconds, $owner);
            }
        }));
        config(['cache.stores.failing' => ['driver' => 'failing'], 'cache.default' => 'failing']);
        Cache::forgetDriver('failing');
    }

    public function test_the_same_key_and_body_replays_the_first_call_and_places_nothing_more(): void
    {
        $this->fakeProviderAccepts();
        $token = $this->grantedToken();

        $first = $this->withKey($token, 'k1');
        $second = $this->withKey($token, 'k1');

        $second->assertStatus(202)->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertNull($first->headers->get('Idempotent-Replayed'));
        $this->assertCount(1, $this->providerRequests());
        $this->assertSame(1, CallOrigination::count());
    }

    public function test_the_body_hash_covers_the_normalized_values(): void
    {
        $this->fakeProviderAccepts();
        $token = $this->grantedToken();

        $first = $this->withKey($token, 'k1', ['origin' => ' 101', 'destination' => '102']);
        $second = $this->withKey($token, 'k1', ['origin' => '101', 'destination' => '102']);

        $second->assertStatus(202)->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
    }

    public function test_the_body_hash_uses_the_classifier_output_not_the_trimmed_string(): void
    {
        $this->fakeProviderAccepts();
        [$apiKey] = $this->keyWith([['resource' => 'call-originations', 'level' => 'write']]);
        $service = app(CallOriginationService::class);
        // Called directly, so the request's own trim cannot do the work: the classifier's output must be what is hashed.
        // (Only the trim is reachable through HTTP today: external numbers are not placeable before T-015/T-016.)
        [$first] = OrganizationScope::bypass(fn () => $service->originate($apiKey, " 101\n", '102', 'k1'));

        [$second, $replayed] = OrganizationScope::bypass(fn () => $service->originate($apiKey, '101', "\t102", 'k1'));

        $this->assertTrue($replayed);
        $this->assertSame($first->uuid, $second->uuid);
    }

    public function test_an_empty_or_whitespace_key_header_means_no_idempotency(): void
    {
        $this->fakeProviderAccepts();
        $token = $this->grantedToken();

        $this->withKey($token, '')->assertStatus(202);
        $this->withKey($token, '   ')->assertStatus(202)->assertHeaderMissing('Idempotent-Replayed');

        $this->assertCount(2, $this->providerRequests());
    }

    public function test_a_stored_key_whose_row_is_gone_places_a_new_call(): void
    {
        $this->fakeProviderAccepts();
        $token = $this->grantedToken();
        $first = $this->withKey($token, 'k1');
        CallOrigination::where('uuid', $first->json('data.id'))->delete();

        $second = $this->withKey($token, 'k1');

        $second->assertStatus(202)->assertHeaderMissing('Idempotent-Replayed');
        $this->assertNotSame($first->json('data.id'), $second->json('data.id'));
    }

    public function test_a_cache_error_on_the_lock_answers_503_service_busy_and_places_nothing(): void
    {
        $this->fakeProviderAccepts();
        $token = $this->grantedToken();
        $this->useCacheThatFailsOn('lock');

        $this->withKey($token, 'k1')
            ->assertStatus(503)
            ->assertHeader('Retry-After', '1')
            ->assertJsonPath('error.code', 'service_busy');

        $this->assertNoProviderRequest();
        $this->assertSame(0, CallOrigination::count());
    }

    public function test_a_cache_error_on_the_lookup_answers_503_service_busy_and_places_nothing(): void
    {
        $this->fakeProviderAccepts();
        $token = $this->grantedToken();
        $this->useCacheThatFailsOn('get');

        $this->withKey($token, 'k1')->assertStatus(503)->assertJsonPath('error.code', 'service_busy');

        $this->assertNoProviderRequest();
        $this->assertSame(0, CallOrigination::count());
    }

    public function test_a_failed_store_after_the_call_was_placed_still_answers_202_and_logs_a_warning(): void
    {
        $this->fakeProviderAccepts();
        $token = $this->grantedToken();
        $this->useCacheThatFailsOn('put');
        Log::spy();

        $this->withKey($token, 'k1')->assertStatus(202);

        $this->assertSame(1, CallOrigination::count());
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => $context === ['exception' => RuntimeException::class])->once();
    }

    public function test_the_same_key_with_a_different_body_answers_409_and_places_nothing(): void
    {
        $this->fakeProviderAccepts();
        $token = $this->grantedToken();
        $this->withKey($token, 'k1')->assertStatus(202);

        $this->withKey($token, 'k1', ['origin' => '102', 'destination' => '101'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'idempotency_key_reused');

        $this->assertCount(1, $this->providerRequests());
    }

    public function test_a_held_lock_answers_503_service_busy_and_stores_nothing_then_the_retry_places(): void
    {
        $this->fakeProviderAccepts();
        [$apiKey, $token] = $this->keyWith([['resource' => 'call-originations', 'level' => 'write']]);
        $scope = $this->org->id.':'.$apiKey->id.':'.hash('sha256', 'k1');
        $lock = Cache::lock("call-origination:idem:{$scope}", 10);
        $this->assertTrue($lock->get());

        $this->withKey($token, 'k1')
            ->assertStatus(503)
            ->assertHeader('Retry-After', '1')
            ->assertJsonPath('error.code', 'service_busy');

        $this->assertNoProviderRequest();
        $this->assertSame(0, CallOrigination::count());
        $this->assertNull(Cache::get("idem:call-origination:{$scope}"));

        $lock->release();
        $this->withKey($token, 'k1')->assertStatus(202);
    }

    public function test_another_api_key_of_the_same_organization_is_processed_on_its_own(): void
    {
        $this->fakeProviderAccepts();

        $first = $this->withKey($this->grantedToken(), 'k1');
        $second = $this->withKey($this->grantedToken(), 'k1');

        $second->assertStatus(202);
        $this->assertNull($second->headers->get('Idempotent-Replayed'));
        $this->assertNotSame($first->json('data.id'), $second->json('data.id'));
        $this->assertCount(2, $this->providerRequests());
    }

    public function test_another_organization_is_processed_on_its_own(): void
    {
        $this->fakeProviderAccepts();
        $first = $this->withKey($this->grantedToken(), 'k1');

        // The helper's domain name is unique per settings row.
        CloudonixSettings::forOrganization($this->org->id)->update(['domain_name' => 'first.cloudonix.net']);
        $this->org = $this->createOrganizationWithExtensions();
        $token = $this->grantedToken();
        $this->app['auth']->forgetGuards(); // the test app keeps the first request's user otherwise
        $second = $this->withKey($token, 'k1');

        $second->assertStatus(202);
        $this->assertNull($second->headers->get('Idempotent-Replayed'));
        $this->assertNotSame($first->json('data.id'), $second->json('data.id'));
        $this->assertCount(2, $this->providerRequests());
    }

    public function test_a_422_with_a_key_is_not_stored_so_the_valid_retry_places(): void
    {
        $this->fakeProviderAccepts();
        $token = $this->grantedToken();
        $this->withKey($token, 'k1', ['origin' => '101', 'destination' => '999'])->assertStatus(422);

        $this->withKey($token, 'k1')->assertStatus(202)->assertHeaderMissing('Idempotent-Replayed');

        $this->assertCount(1, $this->providerRequests());
    }

    public function test_a_replay_of_a_queued_call_answers_202_queued_with_the_same_id_and_pushes_nothing_more(): void
    {
        Queue::fake();
        $token = $this->grantedToken();
        $first = $this->withKey($token, 'k1')->assertStatus(202)->assertJsonPath('data.status', 'queued');

        $replay = $this->withKey($token, 'k1');

        $replay->assertStatus(202)
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.id', $first->json('data.id'))
            ->assertJsonPath('data.status', 'queued');
        Queue::assertPushed(PlaceCallOrigination::class, 1);
        $this->assertSame(1, CallOrigination::count());
    }

    /** @return array<string, array{CallOriginationOutcome}> */
    public static function endedWithoutAConnection(): array
    {
        return [
            'expired' => [CallOriginationOutcome::EXPIRED],
            'provider error' => [CallOriginationOutcome::PROVIDER_ERROR],
        ];
    }

    #[DataProvider('endedWithoutAConnection')]
    public function test_a_replay_after_the_call_failed_answers_202_with_that_row_and_places_no_new_call(CallOriginationOutcome $outcome): void
    {
        Queue::fake();
        $token = $this->grantedToken();
        $id = $this->withKey($token, 'k1')->json('data.id');
        CallOrigination::where('uuid', $id)->update(['status' => 'failed', 'outcome' => $outcome->value]);

        $this->withKey($token, 'k1')->assertStatus(202)
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.id', $id)
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.outcome', $outcome->value);
        Queue::assertPushed(PlaceCallOrigination::class, 1);
        $this->assertSame(1, CallOrigination::count());
    }

    public function test_the_same_body_with_a_new_key_creates_a_new_row(): void
    {
        Queue::fake();
        $token = $this->grantedToken();
        $first = $this->withKey($token, 'k1');

        $second = $this->withKey($token, 'k2');

        $second->assertStatus(202)->assertHeaderMissing('Idempotent-Replayed');
        $this->assertNotSame($first->json('data.id'), $second->json('data.id'));
        Queue::assertPushed(PlaceCallOrigination::class, 2);
    }

    public function test_a_failed_push_of_a_queued_row_answers_503_expires_the_row_and_stores_nothing(): void
    {
        Queue::swap(new ClaimThenThrowQueue($this->app, claimFirst: false));
        [$apiKey, $token] = $this->keyWith([['resource' => 'call-originations', 'level' => 'write']]);

        $this->withKey($token, 'k1')->assertStatus(503)->assertJsonPath('error.code', 'service_busy');

        $call = CallOrigination::firstOrFail();
        $this->assertSame('failed', $call->status->value);
        $this->assertSame('expired', $call->outcome->value);
        $scope = $this->org->id.':'.$apiKey->id.':'.hash('sha256', 'k1');
        $this->assertNull(Cache::get("idem:call-origination:{$scope}"));
    }

    public function test_a_push_failure_whose_expire_also_throws_answers_202_queued_and_stores_the_record(): void
    {
        Queue::swap(new ClaimThenThrowQueue($this->app, claimFirst: false));
        [$apiKey, $token] = $this->keyWith([['resource' => 'call-originations', 'level' => 'write']]);
        // The only UPDATE of call_originations in this flow is expire(); the transitions class is final, so fail it at the query,
        // before it runs (a listener would fire after the update, leaving the row failed).
        $expireAttempts = 0;
        DB::beforeExecuting(function (string $sql) use (&$expireAttempts): void {
            if (str_starts_with($sql, 'update `call_originations`')) {
                $expireAttempts++;

                throw new RuntimeException('db down');
            }
        });

        $first = $this->withKey($token, 'k1');

        $first->assertStatus(202)->assertJsonPath('data.status', 'queued');
        $scope = $this->org->id.':'.$apiKey->id.':'.hash('sha256', 'k1');
        $this->assertNotNull(Cache::get("idem:call-origination:{$scope}"));
        $this->withKey($token, 'k1')->assertStatus(202)
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertJsonPath('data.id', $first->json('data.id'))
            ->assertJsonPath('data.status', 'queued');
        $this->assertSame(1, CallOrigination::count());
        $this->assertSame(1, $expireAttempts, 'the replay must not dispatch or expire again');
    }

    public function test_a_push_failure_after_a_claim_whose_refresh_throws_answers_202_and_stores_the_record(): void
    {
        Queue::swap(new ClaimThenThrowQueue($this->app, claimFirst: true));
        [$apiKey, $token] = $this->keyWith([['resource' => 'call-originations', 'level' => 'write']]);
        // The worker's claim is the only UPDATE here; the first read of the row after it (the refresh) fails, once.
        $claimed = false;
        DB::beforeExecuting(function (string $sql) use (&$claimed): void {
            if (str_starts_with($sql, 'update `call_originations`')) {
                $claimed = true;
            } elseif ($claimed && str_starts_with($sql, 'select') && str_contains($sql, 'from `call_originations`')) {
                $claimed = false;

                throw new RuntimeException('db down');
            }
        });

        $this->withKey($token, 'k1')->assertStatus(202);

        $scope = $this->org->id.':'.$apiKey->id.':'.hash('sha256', 'k1');
        $this->assertNotNull(Cache::get("idem:call-origination:{$scope}"));
        $this->assertSame(1, CallOrigination::count());
    }

    public function test_a_push_that_fails_after_a_worker_claimed_the_row_answers_202_placing_and_stores_the_record(): void
    {
        Queue::swap(new ClaimThenThrowQueue($this->app, claimFirst: true));
        [$apiKey, $token] = $this->keyWith([['resource' => 'call-originations', 'level' => 'write']]);

        $first = $this->withKey($token, 'k1');

        $first->assertStatus(202)->assertJsonPath('data.status', 'placing');
        $scope = $this->org->id.':'.$apiKey->id.':'.hash('sha256', 'k1');
        $this->assertNotNull(Cache::get("idem:call-origination:{$scope}"));
        $replay = $this->withKey($token, 'k1');
        $replay->assertStatus(202)->assertHeader('Idempotent-Replayed', 'true')->assertJsonPath('data.id', $first->json('data.id'));
        $this->assertSame(1, CallOrigination::count());
    }

    public function test_after_the_ttl_the_same_key_places_a_new_call(): void
    {
        $this->fakeProviderAccepts();
        $token = $this->grantedToken();
        $first = $this->withKey($token, 'k1');

        $this->travel(config('call_origination.idempotency_ttl') + 1)->seconds();
        $second = $this->withKey($token, 'k1');

        $second->assertStatus(202)->assertHeaderMissing('Idempotent-Replayed');
        $this->assertNotSame($first->json('data.id'), $second->json('data.id'));
        $this->assertCount(2, $this->providerRequests());
    }

    public function test_a_key_of_255_characters_is_accepted_and_256_answers_422(): void
    {
        $this->fakeProviderAccepts();
        $token = $this->grantedToken();

        $this->withKey($token, str_repeat('a', 255))->assertStatus(202);
        $this->withKey($token, str_repeat('a', 256))->assertStatus(422)->assertJsonValidationErrors('idempotency_key');
    }

    public function test_a_replay_is_answered_while_the_organization_is_at_its_concurrent_limit(): void
    {
        $this->fakeProviderAccepts();
        $token = $this->grantedToken();
        $first = $this->withKey($token, 'k1');
        config(['call_origination.max_concurrent' => 1]);

        $this->withKey($token, 'k1')->assertStatus(202)->assertJsonPath('data.id', $first->json('data.id'));
    }
}
