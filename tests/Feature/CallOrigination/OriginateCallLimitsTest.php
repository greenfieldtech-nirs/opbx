<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationPartyType;
use App\Enums\CallOriginationStatus;
use App\Models\CallDetailRecord;
use App\Models\CallOrigination;
use App\Models\CloudonixSettings;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Scopes\OrganizationScope;
use App\Services\CallOrigination\OriginationLimiter;
use Illuminate\Cache\ArrayStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Feature\CallOrigination\Support\FakesCloudonixOrigination;
use Tests\TestCase;

/** T-019: per-organization concurrent and per-minute limits (ADR-0003 decisions 3, 4 and 7; SR-09, SR-10, SR-19). */
final class OriginateCallLimitsTest extends TestCase
{
    use FakesCloudonixOrigination;
    use RefreshDatabase;

    private const START = '2026-12-12 10:00:00';

    // ring_timeout 30, provider_timeout 5, max_queue_seconds 30 (config defaults): the short window is 30 + 5 + 30 + 60.
    private const SHORT_WINDOW = 125;

    // max_queue_seconds + 60: how long a queued row counts.
    private const QUEUED_WINDOW = 90;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::START);
        $this->setUpOrigination();
        config(['call_origination.lock_wait_seconds' => 0]);
        // One stub for the whole test: Http::fake keeps the first matching stub, so the answer is switched here.
        Http::fake(['*/calls/*/application' => fn () => match ($this->providerAnswer) {
            'refuse' => Http::response(['error' => 'no'], 500),
            'time out' => throw new ConnectionException('timed out'),
            default => Http::response(['token' => self::PROVIDER_TOKEN], 200),
        }]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $attributes */
    private function rows(int $count, string $state, array $attributes = [], ?Organization $org = null): void
    {
        CallOrigination::factory()->count($count)->{$state}()->create(['organization_id' => ($org ?? $this->org)->id] + $attributes);
    }

    private function assertRefused(string $code, ?string $retryAfter = null): void
    {
        $response = $this->originate($this->token);
        $response->assertStatus(429)->assertJsonPath('error.code', $code)->assertHeader('Retry-After', $retryAfter);
        $this->assertNoProviderRequest();
    }

    private string $token;

    private string $providerAnswer = 'accept';

    private function limits(int $concurrent = 10, int $perMinute = 30): void
    {
        config(['call_origination.max_concurrent' => $concurrent, 'call_origination.max_per_minute' => $perMinute]);
        $this->token = $this->grantedToken();
    }

    public function test_the_eleventh_request_is_refused_until_a_slot_frees(): void
    {
        $this->limits();
        $this->rows(10, 'connected');

        $this->assertRefused('concurrent_call_limit', '30');
        $this->assertSame(10, CallOrigination::count());

        CallOrigination::query()->limit(1)->update(['status' => CallOriginationStatus::ENDED->value]);
        $this->originate($this->token)->assertStatus(202);
    }

    public function test_the_thirty_first_request_in_sixty_seconds_is_refused_until_the_window_passes(): void
    {
        $this->limits();
        $this->rows(30, 'ended', ['created_at' => now()->subSeconds(20)]);

        $this->assertRefused('rate_limit', '40');

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(41));
        $this->originate($this->token)->assertStatus(202);
    }

    public function test_the_concurrent_cap_comes_from_config(): void
    {
        $this->limits(concurrent: 2);
        $this->rows(2, 'connected');

        $this->assertRefused('concurrent_call_limit', '30');
    }

    public function test_one_organization_at_its_limit_does_not_block_another(): void
    {
        $this->limits(concurrent: 2);
        $this->rows(2, 'connected');
        $this->assertRefused('concurrent_call_limit', '30');

        // The helper uses one fixed (unique) domain name: free it for the second organization.
        CloudonixSettings::where('organization_id', $this->org->id)->update(['domain_name' => 'a.cloudonix.net']);
        $this->org = $this->createOrganizationWithExtensions();

        $tokenOfB = $this->grantedToken();
        $this->app['auth']->forgetGuards(); // a test process keeps the previous request's authenticated organization

        $this->originate($tokenOfB)->assertStatus(202);
    }

    public function test_an_external_origin_row_counts_toward_the_limit(): void
    {
        // An external origin (M3) cannot be placed through HTTP before T-016, so the row is inserted directly.
        $this->limits(concurrent: 2);
        $this->rows(2, 'connected', ['origin_type' => CallOriginationPartyType::EXTERNAL, 'origin' => '+12025550123', 'call_cap_seconds' => 3600]);

        $this->assertRefused('concurrent_call_limit', '30');
    }

    public function test_a_422_creates_no_row_and_does_not_move_the_count(): void
    {
        $this->limits(concurrent: 1);

        $this->originate($this->token, ['origin' => '101', 'destination' => '999'])->assertStatus(422);

        $this->assertSame(0, CallOrigination::count());
        $this->originate($this->token)->assertStatus(202);
    }

    public function test_a_refused_placement_holds_no_slot_and_is_not_in_the_window(): void
    {
        $this->limits(concurrent: 1, perMinute: 1);
        $this->providerAnswer = 'refuse';
        // The POST only queues; the job (inline here) meets the refusal and ends the row.
        $this->originate($this->token)->assertStatus(202);
        $this->assertSame(CallOriginationStatus::FAILED, CallOrigination::first()->status);
        $this->assertSame(CallOriginationOutcome::PROVIDER_ERROR, CallOrigination::first()->outcome);

        $this->providerAnswer = 'accept';

        $this->originate($this->token)->assertStatus(202);
    }

    public function test_an_unknown_placement_holds_a_slot_until_the_short_window_ends(): void
    {
        $this->limits(concurrent: 1);
        $this->providerAnswer = 'time out';
        // The job's provider call throws, so the outcome is unknown: the row stays placing with no token.
        $this->originate($this->token)->assertStatus(202);
        $this->assertSame(CallOriginationStatus::PLACING, CallOrigination::first()->status);
        $this->assertNull(CallOrigination::first()->session_token);
        $this->providerAnswer = 'accept';

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(self::SHORT_WINDOW - 1));
        $this->assertRefused('concurrent_call_limit', '30');

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(self::SHORT_WINDOW + 1));
        $this->originate($this->token)->assertStatus(202);
    }

    public function test_ten_queued_rows_refuse_the_eleventh_request(): void
    {
        $this->limits();
        $this->rows(10, 'placing', ['status' => CallOriginationStatus::QUEUED]);

        $this->assertRefused('concurrent_call_limit', '30');
    }

    public function test_a_queued_row_stops_counting_after_the_queue_wait_plus_a_minute(): void
    {
        $this->limits(concurrent: 1);
        $this->rows(1, 'placing', ['status' => CallOriginationStatus::QUEUED]);

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(self::QUEUED_WINDOW - 1));
        $this->assertRefused('concurrent_call_limit', '30');

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(self::QUEUED_WINDOW + 1));
        $this->originate($this->token)->assertStatus(202);
    }

    public function test_a_queued_row_aged_exactly_the_queued_window_still_counts(): void
    {
        $this->limits(concurrent: 1);
        $this->rows(1, 'placing', ['status' => CallOriginationStatus::QUEUED]);

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(self::QUEUED_WINDOW));

        $this->assertRefused('concurrent_call_limit', '30');
    }

    public function test_a_tokenless_placing_row_aged_exactly_the_short_window_still_counts(): void
    {
        $this->limits(concurrent: 1);
        $this->rows(1, 'placing', ['session_token' => null]);

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(self::SHORT_WINDOW));

        $this->assertRefused('concurrent_call_limit', '30');
    }

    public function test_a_tokenless_placing_row_counts_through_the_short_window_and_not_after(): void
    {
        $this->limits(concurrent: 1);
        $this->rows(1, 'placing', ['session_token' => null]);

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(self::SHORT_WINDOW - 1));
        $this->assertRefused('concurrent_call_limit', '30');

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(self::SHORT_WINDOW + 1));
        $this->originate($this->token)->assertStatus(202);
    }

    public function test_a_connected_row_counts_through_the_long_window_and_not_after(): void
    {
        $this->limits(concurrent: 1);
        $this->rows(1, 'connected', ['call_cap_seconds' => 3600]);
        $longWindow = 3600 + 30 + 30 + 60;

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds($longWindow - 1));
        $this->assertRefused('concurrent_call_limit', '30');

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds($longWindow + 1));
        $this->originate($this->token)->assertStatus(202);
    }

    public function test_an_external_origin_row_stops_counting_after_its_own_cap_plus_ring_timeout_plus_a_minute(): void
    {
        $this->limits(concurrent: 1);
        $this->rows(1, 'connected', ['origin_type' => CallOriginationPartyType::EXTERNAL, 'call_cap_seconds' => 3600]);

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(3600 + 30 + 30 + 60 - 1));
        $this->assertRefused('concurrent_call_limit', '30');

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(3600 + 30 + 30 + 60 + 1));
        $this->originate($this->token)->assertStatus(202);
    }

    public function test_an_extension_origin_row_keeps_counting_for_its_longer_cap(): void
    {
        $this->limits(concurrent: 1);
        $this->rows(1, 'connected', ['call_cap_seconds' => 14400]);

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(3600 + 30 + 30 + 60 + 1));
        $this->assertRefused('concurrent_call_limit', '30');

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(14400 + 30 + 30 + 60 + 1));
        $this->originate($this->token)->assertStatus(202);
    }

    public function test_a_connected_row_whose_cdr_has_arrived_does_not_count(): void
    {
        $this->limits(concurrent: 1);
        $this->rows(1, 'connected', ['session_token' => 'tok-1']);
        $this->assertRefused('concurrent_call_limit', '30');

        CallDetailRecord::factory()->create(['organization_id' => $this->org->id, 'session_token' => 'tok-1']);

        $this->originate($this->token)->assertStatus(202);
    }

    public function test_a_cdr_of_another_organization_with_the_same_token_does_not_free_the_slot(): void
    {
        $this->limits(concurrent: 1);
        $this->rows(1, 'connected', ['session_token' => 'tok-1']);
        CallDetailRecord::factory()->create(['organization_id' => Organization::factory()->create()->id, 'session_token' => 'tok-1']);

        $this->assertRefused('concurrent_call_limit', '30');
    }

    public function test_an_unknown_placement_that_connected_without_a_token_keeps_counting_for_its_cap(): void
    {
        $this->limits(concurrent: 1);
        $this->rows(1, 'placing', ['status' => CallOriginationStatus::CONNECTED, 'session_token' => null, 'call_cap_seconds' => 14400]);

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(self::SHORT_WINDOW + 5));
        $this->assertRefused('concurrent_call_limit', '30');

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(14400 + 30 + 30 + 60 - 1));
        $this->assertRefused('concurrent_call_limit', '30');

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(14400 + 30 + 30 + 60 + 1));
        $this->originate($this->token)->assertStatus(202);
    }

    public function test_an_unknown_placement_that_started_ringing_without_a_token_keeps_counting_past_the_short_window(): void
    {
        $this->limits(concurrent: 1);
        $this->rows(1, 'placing', ['status' => CallOriginationStatus::ORIGIN_RINGING, 'session_token' => null]);

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(self::SHORT_WINDOW + 5));

        $this->assertRefused('concurrent_call_limit', '30');
    }

    public function test_a_held_limits_lock_answers_503_service_busy_with_no_row_and_no_provider_request(): void
    {
        $this->limits();
        $lock = Cache::lock("call-origination:limits:{$this->org->id}", 10);
        $this->assertTrue($lock->get());

        $this->originate($this->token)
            ->assertStatus(503)
            ->assertHeader('Retry-After', '1')
            ->assertJsonPath('error.code', 'service_busy');

        $this->assertSame(0, CallOrigination::count());
        $this->assertNoProviderRequest();

        $lock->release();
        $this->originate($this->token)->assertStatus(202);
    }

    public function test_external_destination_requests_count_toward_the_concurrent_limit(): void
    {
        $this->limits(concurrent: 2);
        $this->allowUsDestinations();

        $this->originate($this->token, ['origin' => '101', 'destination' => '+12025550123'])->assertStatus(202);
        $this->originate($this->token, ['origin' => '102', 'destination' => '+12025550124'])->assertStatus(202);
        $this->originate($this->token, ['origin' => '101', 'destination' => '+12025550125'])
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'concurrent_call_limit');

        $this->assertSame(2, CallOrigination::count());
        $this->assertCount(2, $this->providerRequests());
    }

    public function test_external_destination_requests_count_toward_the_per_minute_limit(): void
    {
        $this->limits(concurrent: 50, perMinute: 2);
        $this->allowUsDestinations();

        $this->originate($this->token, ['origin' => '101', 'destination' => '+12025550123'])->assertStatus(202);
        $this->originate($this->token, ['origin' => '101', 'destination' => '+12025550124'])->assertStatus(202);
        $this->originate($this->token, ['origin' => '101', 'destination' => '+12025550125'])
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'rate_limit');

        $this->assertSame(2, CallOrigination::count());
        $this->assertCount(2, $this->providerRequests());
    }

    private function allowUsDestinations(): void
    {
        OutboundWhitelist::factory()->create([
            'organization_id' => $this->org->id,
            'destination_country' => 'US',
            'destination_prefix' => null,
            'outbound_trunk_name' => 'carrier-a',
            'status' => 'active',
        ]);
    }

    public function test_a_cap_below_one_is_raised_to_one(): void
    {
        $cases = [
            'max_concurrent' => 'concurrent_call_limit',
            'max_per_minute' => 'rate_limit',
        ];
        foreach ($cases as $capKey => $code) {
            foreach ([0, '', 'abc'] as $configured) {
                CallOrigination::query()->delete();
                config(['call_origination.max_concurrent' => 100, 'call_origination.max_per_minute' => 100, "call_origination.{$capKey}" => $configured]);
                $token = $this->grantedToken();

                $this->originate($token)->assertStatus(202);
                $this->originate($token)->assertStatus(429)->assertJsonPath('error.code', $code);
            }
        }
    }

    public function test_the_tenth_request_is_admitted_and_the_eleventh_refused(): void
    {
        $this->limits(perMinute: 100);

        foreach (range(1, 10) as $ignored) {
            $this->originate($this->token)->assertStatus(202);
        }

        $this->originate($this->token)->assertStatus(429)->assertJsonPath('error.code', 'concurrent_call_limit');
        $this->assertCount(10, $this->providerRequests());
        $this->assertSame(10, CallOrigination::count());
    }

    public function test_a_replay_at_a_full_limit_is_not_refused_and_creates_no_row(): void
    {
        $this->limits(concurrent: 1, perMinute: 1);
        $keyed = fn (string $key) => $this->withToken($this->token)->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/call-originations', ['origin' => '101', 'destination' => '102']);
        $first = $keyed('k-1')->assertStatus(202);
        $keyed('k-2')->assertStatus(429)->assertJsonPath('error.code', 'concurrent_call_limit');

        $replay = $keyed('k-1');

        $replay->assertStatus(202)->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json('data.id'), $replay->json('data.id'));
        $this->assertSame(1, CallOrigination::count());
    }

    public function test_a_cache_error_on_the_limits_lock_answers_503_service_busy_and_places_nothing(): void
    {
        $this->limits();
        Cache::extend('failing', fn () => Cache::repository(new class extends ArrayStore
        {
            // Only the limits lock fails: the route's rate limiter and the other keys use the same store.
            public function lock($name, $seconds = 0, $owner = null)
            {
                return str_starts_with($name, 'call-origination:limits:') ? throw new RuntimeException('redis down') : parent::lock($name, $seconds, $owner);
            }
        }));
        config(['cache.stores.failing' => ['driver' => 'failing'], 'cache.default' => 'failing']);
        Cache::forgetDriver('failing');

        $this->originate($this->token)
            ->assertStatus(503)
            ->assertHeader('Retry-After', '1')
            ->assertJsonPath('error.code', 'service_busy');

        $this->assertSame(0, CallOrigination::count());
        $this->assertNoProviderRequest();
    }

    public function test_the_limiter_filters_by_organization_itself_when_the_global_scope_is_bypassed(): void
    {
        $this->limits(concurrent: 2, perMinute: 2);
        $this->rows(2, 'connected');
        $other = Organization::factory()->create();

        $admitted = OrganizationScope::bypass(fn () => app(OriginationLimiter::class)->admit(
            $other->id,
            fn () => CallOrigination::factory()->create(['organization_id' => $other->id]),
        ));

        $this->assertSame($other->id, $admitted->organization_id);
    }

    public function test_a_row_exactly_at_the_edge_of_its_longest_window_still_counts(): void
    {
        // The sargable lower bound must never exclude a row the per-row window still counts.
        $this->limits(concurrent: 1);
        $this->rows(1, 'connected', ['call_cap_seconds' => 14400, 'created_at' => now()->subSeconds(14400 + 30 + 30 + 60)]);

        $this->assertRefused('concurrent_call_limit', '30');

        CallOrigination::query()->update(['created_at' => now()->subSeconds(14400 + 30 + 30 + 60 + 1)]);
        $this->originate($this->token)->assertStatus(202);
    }

    public function test_the_in_progress_count_has_a_lower_bound_on_created_at(): void
    {
        $this->limits();
        DB::enableQueryLog();

        $this->originate($this->token)->assertStatus(202);

        $count = collect(DB::getQueryLog())->first(fn (array $query) => str_contains($query['query'], 'call_detail_records'));
        $this->assertNotNull($count);
        $this->assertStringContainsString('`created_at` >= ?', $count['query']);
        $bindings = array_map(fn ($binding) => $binding instanceof \DateTimeInterface ? $binding->format('Y-m-d H:i:s') : $binding, $count['bindings']);
        $this->assertContains(now()->subSeconds(14400 + 30 + 30 + 60)->toDateTimeString(), $bindings);
    }

    public function test_the_per_minute_count_is_a_negation_of_failed_not_a_list_of_statuses(): void
    {
        $this->limits();
        DB::enableQueryLog();

        $this->originate($this->token)->assertStatus(202);

        $window = collect(DB::getQueryLog())->first(fn (array $query) => str_contains($query['query'], 'min(created_at)'));
        $this->assertNotNull($window);
        $this->assertStringContainsString('`status` <> ?', $window['query']);
        $this->assertStringNotContainsString(' in (', $window['query']);
        $this->assertContains('failed', $window['bindings']);
    }
}
