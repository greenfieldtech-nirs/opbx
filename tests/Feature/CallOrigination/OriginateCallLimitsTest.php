<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\CallOriginationPartyType;
use App\Enums\CallOriginationStatus;
use App\Models\CallDetailRecord;
use App\Models\CallOrigination;
use App\Models\CloudonixSettings;
use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\CallOrigination\Support\FakesCloudonixOrigination;
use Tests\TestCase;

/** T-019: per-organization concurrent and per-minute limits (ADR-0003 decisions 3, 4 and 7; SR-09, SR-10, SR-19). */
final class OriginateCallLimitsTest extends TestCase
{
    use FakesCloudonixOrigination;
    use RefreshDatabase;

    private const START = '2026-12-12 10:00:00';

    // ring_timeout 30 (config default), provider_timeout 5: the short window is 30 + 5 + 60.
    private const SHORT_WINDOW = 95;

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
        $this->originate($this->token)->assertStatus(503)->assertJsonPath('error.code', 'voice_provider_unavailable');
        $this->assertSame(CallOriginationStatus::FAILED, CallOrigination::first()->status);

        $this->providerAnswer = 'accept';

        $this->originate($this->token)->assertStatus(202);
    }

    public function test_an_unknown_placement_holds_a_slot_until_the_short_window_ends(): void
    {
        $this->limits(concurrent: 1);
        $this->providerAnswer = 'time out';
        $this->originate($this->token)->assertStatus(503)->assertJsonPath('error.code', 'voice_provider_timeout');
        $this->providerAnswer = 'accept';

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(self::SHORT_WINDOW - 1));
        $this->assertRefused('concurrent_call_limit', '30');

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(self::SHORT_WINDOW + 1));
        $this->originate($this->token)->assertStatus(202);
    }

    public function test_an_external_origin_row_stops_counting_after_its_own_cap_plus_ring_timeout_plus_a_minute(): void
    {
        $this->limits(concurrent: 1);
        $this->rows(1, 'connected', ['origin_type' => CallOriginationPartyType::EXTERNAL, 'call_cap_seconds' => 3600]);

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(3600 + 30 + 60 - 1));
        $this->assertRefused('concurrent_call_limit', '30');

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(3600 + 30 + 60 + 1));
        $this->originate($this->token)->assertStatus(202);
    }

    public function test_an_extension_origin_row_keeps_counting_for_its_longer_cap(): void
    {
        $this->limits(concurrent: 1);
        $this->rows(1, 'connected', ['call_cap_seconds' => 14400]);

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(3600 + 30 + 60 + 1));
        $this->assertRefused('concurrent_call_limit', '30');

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(14400 + 30 + 60 + 1));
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

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(14400 + 30 + 60 - 1));
        $this->assertRefused('concurrent_call_limit', '30');

        Carbon::setTestNow(Carbon::parse(self::START)->addSeconds(14400 + 30 + 60 + 1));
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

    public function test_a_cap_below_one_is_raised_to_one(): void
    {
        foreach ([0, '', 'abc'] as $configured) {
            CallOrigination::query()->delete();
            config(['call_origination.max_concurrent' => $configured, 'call_origination.max_per_minute' => $configured]);
            $token = $this->grantedToken();

            $this->originate($token)->assertStatus(202);
            $this->originate($token)->assertStatus(429);
        }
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
