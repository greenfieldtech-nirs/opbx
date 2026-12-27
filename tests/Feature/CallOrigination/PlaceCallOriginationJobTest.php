<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationPartyType;
use App\Enums\CallOriginationStatus;
use App\Enums\ExtensionType;
use App\Enums\UserStatus;
use App\Jobs\PlaceCallOrigination;
use App\Models\ApiKey;
use App\Models\CallOrigination;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\InboundBlacklist;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Services\CallOrigination\CallOriginationTransitions;
use App\Services\VoiceRouting\OutboundRoutingService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\CallOrigination\Support\FakesCloudonixOrigination;
use Tests\TestCase;

/** T-053: the job places the origin leg of a queued row, once, and only while the caller still has the authority. */
final class PlaceCallOriginationJobTest extends TestCase
{
    use FakesCloudonixOrigination;
    use RefreshDatabase;

    private const NUMBER = '+12025550123';

    private const DIGITS = '2025550123';

    private ApiKey $key;

    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrigination();
        $this->key = $this->keyWith([['resource' => 'call-originations', 'level' => 'write']])[0];
        Log::listen(function (MessageLogged $event): void {
            $this->logged[] = $event;
        });
    }

    /** @param  array<string, mixed>  $attributes */
    private function queued(array $attributes = []): CallOrigination
    {
        return CallOrigination::factory()->create($attributes + [
            'organization_id' => $this->org->id,
            'api_key_id' => $this->key->id,
            'status' => CallOriginationStatus::QUEUED,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function queuedExternal(array $attributes = []): CallOrigination
    {
        return $this->queued($attributes + ['destination_type' => CallOriginationPartyType::EXTERNAL, 'destination' => self::NUMBER]);
    }

    private function runJob(CallOrigination|int $call): void
    {
        $id = $call instanceof CallOrigination ? $call->id : $call;
        app()->call([new PlaceCallOrigination($id), 'handle']);
    }

    private function allowRule(string $trunk = 'carrier-a'): OutboundWhitelist
    {
        return OutboundWhitelist::factory()->create([
            'organization_id' => $this->org->id,
            'destination_country' => 'US',
            'destination_prefix' => null,
            'outbound_trunk_name' => $trunk,
            'status' => 'active',
        ]);
    }

    private function assertEnds(CallOrigination $call, CallOriginationStatus $status, ?CallOriginationOutcome $outcome = null): void
    {
        $call->refresh();
        $this->assertSame($status, $call->status);
        $this->assertSame($outcome, $call->outcome);
    }

    private function assertNoNumberLogged(): void
    {
        foreach ($this->logged as $event) {
            $this->assertStringNotContainsString(self::DIGITS, $event->message.json_encode($event->context));
        }
    }

    private function loggedAt(string $level): int
    {
        return count(array_filter($this->logged, fn (MessageLogged $e) => $e->level === $level && (str_starts_with($e->message, 'PlaceCallOrigination') || $e->message === 'call_origination.placement')));
    }

    // M1 and M2 allowed

    public function test_an_extension_to_extension_row_places_one_request_and_ends_origin_ringing_with_the_token(): void
    {
        $this->fakeProviderAccepts();
        $call = $this->queued();

        $this->runJob($call);

        $requests = $this->providerRequests();
        $this->assertCount(1, $requests);
        $payload = $requests[0]->data();
        $this->assertSame('101', $payload['destination']);
        $this->assertSame('102', $payload['caller-id']);
        $this->assertSame('connected', $payload['execute']);
        $this->assertSame(self::PROVIDER_TOKEN, $call->refresh()->session_token);
        $this->assertEnds($call, CallOriginationStatus::ORIGIN_RINGING);
    }

    public function test_the_accepted_placement_moves_the_row_and_stores_the_token_in_one_update(): void
    {
        $this->fakeProviderAccepts();
        $call = $this->queued();
        $updates = [];
        DB::listen(function (QueryExecuted $query) use (&$updates): void {
            if (str_starts_with($query->sql, 'update `call_originations`') && str_contains($query->sql, '`session_token`')) {
                $updates[] = $query->sql;
            }
        });

        $this->runJob($call);

        $this->assertCount(1, $updates);
        $this->assertStringContainsString('`status`', $updates[0]);
        $this->assertSame(self::PROVIDER_TOKEN, $call->refresh()->session_token);
        $this->assertSame(CallOriginationStatus::ORIGIN_RINGING, $call->status);
    }

    public function test_a_row_a_callback_already_moved_is_left_alone_and_the_job_ends_without_error(): void
    {
        $call = $this->queued(['status' => CallOriginationStatus::CONNECTED, 'session_token' => 'callback-token']);

        $accepted = app(CallOriginationTransitions::class)->acceptOrigin($call->id, self::PROVIDER_TOKEN);

        $this->assertFalse($accepted);
        $call->refresh();
        $this->assertSame(CallOriginationStatus::CONNECTED, $call->status);
        $this->assertSame('callback-token', $call->session_token);
    }

    /** The status guard alone must hold: a token-less row in any other state takes neither the status nor the token. */
    public function test_a_token_less_row_in_any_state_but_placing_is_not_touched_by_an_accept(): void
    {
        foreach ([CallOriginationStatus::QUEUED, CallOriginationStatus::ORIGIN_RINGING, CallOriginationStatus::CONNECTED, CallOriginationStatus::ENDED, CallOriginationStatus::FAILED] as $state) {
            $call = $this->queued(['status' => $state, 'session_token' => null]);

            $accepted = app(CallOriginationTransitions::class)->acceptOrigin($call->id, self::PROVIDER_TOKEN);

            $call->refresh();
            $this->assertFalse($accepted, $state->value);
            $this->assertSame($state, $call->status);
            $this->assertNull($call->session_token, $state->value);
        }
    }

    public function test_the_token_is_set_once_a_second_accept_does_not_overwrite_it(): void
    {
        $call = $this->queued(['status' => CallOriginationStatus::PLACING]);
        $transitions = app(CallOriginationTransitions::class);

        $first = $transitions->acceptOrigin($call->id, self::PROVIDER_TOKEN);
        $second = $transitions->acceptOrigin($call->id, 'another-token');

        $this->assertTrue($first);
        $this->assertFalse($second);
        $this->assertSame(self::PROVIDER_TOKEN, $call->refresh()->session_token);
    }

    public function test_the_whole_job_on_a_row_a_callback_already_connected_changes_nothing_and_places_nothing(): void
    {
        $this->fakeProviderAccepts();
        $call = $this->queued(['status' => CallOriginationStatus::CONNECTED, 'session_token' => 'callback-token']);

        $this->runJob($call);

        $call->refresh();
        $this->assertSame(CallOriginationStatus::CONNECTED, $call->status);
        $this->assertSame('callback-token', $call->session_token);
        $this->assertNull($call->outcome);
        Http::assertNothingSent();
    }

    public function test_a_placing_row_that_already_holds_the_same_token_moves_to_origin_ringing_and_keeps_it(): void
    {
        $call = $this->queued(['status' => CallOriginationStatus::PLACING, 'session_token' => self::PROVIDER_TOKEN]);

        $this->assertTrue(app(CallOriginationTransitions::class)->acceptOrigin($call->id, self::PROVIDER_TOKEN));

        $call->refresh();
        $this->assertSame(CallOriginationStatus::ORIGIN_RINGING, $call->status);
        $this->assertSame(self::PROVIDER_TOKEN, $call->session_token);
    }

    public function test_a_placing_row_that_holds_a_different_token_keeps_it_stays_placing_and_warns_without_the_token(): void
    {
        $call = $this->queued(['status' => CallOriginationStatus::PLACING, 'session_token' => 'stored-first']);

        $this->assertFalse(app(CallOriginationTransitions::class)->acceptOrigin($call->id, self::PROVIDER_TOKEN));

        $call->refresh();
        $this->assertSame(CallOriginationStatus::PLACING, $call->status);
        $this->assertSame('stored-first', $call->session_token);
        $this->assertTrue(app(CallOriginationTransitions::class)->connect($call->id));
        $warnings = array_values(array_filter($this->logged, fn (MessageLogged $e) => str_starts_with($e->message, 'Call origination accept left the row placing')));
        $this->assertCount(1, $warnings);
        $this->assertSame($call->id, $warnings[0]->context['call_origination_id']);
        foreach ($this->logged as $event) {
            $logged = $event->message.json_encode($event->context);
            $this->assertStringNotContainsString(self::PROVIDER_TOKEN, $logged);
            $this->assertStringNotContainsString(substr(self::PROVIDER_TOKEN, 0, 15), $logged);
            $this->assertStringNotContainsString(substr('stored-first', 0, 15), $logged);
        }
    }

    public function test_a_token_differing_only_in_case_is_a_different_token(): void
    {
        $call = $this->queued(['status' => CallOriginationStatus::PLACING, 'session_token' => 'AbC']);

        $this->assertFalse(app(CallOriginationTransitions::class)->acceptOrigin($call->id, 'abc'));
        $this->assertSame(CallOriginationStatus::PLACING, $call->refresh()->status);
        $this->assertSame('AbC', $call->session_token);
    }

    public function test_a_token_less_acceptance_still_moves_the_row_to_origin_ringing(): void
    {
        $call = $this->queued(['status' => CallOriginationStatus::PLACING]);

        $this->assertTrue(app(CallOriginationTransitions::class)->acceptOrigin($call->id, null));
        $this->assertEnds($call, CallOriginationStatus::ORIGIN_RINGING);
        $this->assertNull($call->session_token);
    }

    public function test_an_external_destination_with_a_rule_places_one_request(): void
    {
        $this->fakeProviderAccepts();
        $this->allowRule();
        $call = $this->queuedExternal();

        $this->runJob($call);

        $this->assertCount(1, $this->providerRequests());
        $this->assertEnds($call, CallOriginationStatus::ORIGIN_RINGING);
    }

    public function test_an_own_did_destination_needs_no_rule(): void
    {
        $this->fakeProviderAccepts();
        DidNumber::factory()->create(['organization_id' => $this->org->id, 'phone_number' => self::NUMBER]);
        $call = $this->queued(['destination_type' => CallOriginationPartyType::OWN_DID, 'destination' => self::NUMBER]);

        $this->runJob($call);

        $this->assertCount(1, $this->providerRequests());
        $this->assertEnds($call, CallOriginationStatus::ORIGIN_RINGING);
    }

    // Authority changed after the POST

    /** @return array<string, array{0: callable(self): void}> */
    public static function authorityLost(): array
    {
        return [
            'key revoked' => [fn (self $t) => $t->key->update(['revoked_at' => now()])],
            'key deleted' => [fn (self $t) => $t->key->delete()],
            'grant removed' => [fn (self $t) => $t->key->permissions()->delete()],
            'external grant missing for a forward destination' => [fn (self $t) => Extension::withoutGlobalScopes()->where('extension_number', '102')->update(['type' => ExtensionType::FORWARD])],
            'organization suspended' => [fn (self $t) => $t->org->update(['status' => 'suspended'])],
            'origin extension deactivated' => [fn (self $t) => Extension::withoutGlobalScopes()->where('extension_number', '101')->update(['status' => UserStatus::INACTIVE])],
            'origin type cannot call out' => [fn (self $t) => Extension::withoutGlobalScopes()->where('extension_number', '101')->update(['type' => ExtensionType::CONFERENCE])],
            'voice settings cleared' => [fn (self $t) => CloudonixSettings::withoutGlobalScopes()->where('organization_id', $t->org->id)->update(['domain_api_key' => null])],
        ];
    }

    /** @param  callable(self): void  $lose */
    #[DataProvider('authorityLost')]
    public function test_authority_lost_after_the_post_cancels_the_row_with_no_provider_request(callable $lose): void
    {
        Http::fake();
        $call = $this->queued();
        $lose($this);

        $this->runJob($call);

        $this->assertNoProviderRequest();
        $this->assertEnds($call, CallOriginationStatus::FAILED, CallOriginationOutcome::CANCELLED);
        $this->assertSame(1, $this->loggedAt('info'));
    }

    // Destination refused

    /** @return array<string, array{0: string}> */
    public static function refusals(): array
    {
        return [
            'no rule' => ['destination_not_allowed'],
            'inactive rule' => ['destination_not_allowed'],
            'empty trunk' => ['outbound_route_misconfigured'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refused_destination_fails_with_its_outcome_and_no_provider_request(string $outcome): void
    {
        Http::fake();
        match ($this->dataName()) {
            'no rule' => null,
            'inactive rule' => $this->allowRule()->update(['status' => 'inactive']),
            'empty trunk' => $this->allowRule(''),
        };
        $call = $this->queuedExternal();

        $this->runJob($call);

        $this->assertNoProviderRequest();
        $this->assertEnds($call, CallOriginationStatus::FAILED, CallOriginationOutcome::from($outcome));
    }

    /** @return array<string, array{0: string, 1: string, 2: bool}> match type, stored pattern, DID-scoped (the forms of FindAnyActiveMatchTest, SR-08) */
    public static function blacklistEntries(): array
    {
        return [
            'exact +E.164' => ['exact', self::NUMBER, false],
            'exact digits with country code' => ['exact', '12025550123', false],
            'exact national digits' => ['exact', '2025550123', false],
            'exact 00 form' => ['exact', '0012025550123', false],
            'prefix national' => ['prefix', '202555', false],
            'prefix with country code' => ['prefix', '1202555', false],
            'wildcard +E.164' => ['wildcard', '+1202555*', false],
            'wildcard national' => ['wildcard', '202555*', false],
            'did-scoped exact' => ['exact', self::NUMBER, true],
            'did-scoped prefix national' => ['prefix', '202555', true],
        ];
    }

    #[DataProvider('blacklistEntries')]
    public function test_a_blacklisted_destination_in_any_stored_form_fails_destination_blocked(string $type, string $stored, bool $didScoped): void
    {
        Http::fake();
        $this->allowRule();
        $entry = InboundBlacklist::create([
            'organization_id' => $this->org->id,
            'match_type' => $type,
            'caller_id_pattern' => $stored,
            'is_global' => ! $didScoped,
            'rejection_strategy' => 'drop',
            'status' => 'active',
        ]);
        if ($didScoped) {
            $entry->didNumbers()->attach(DidNumber::factory()->create(['organization_id' => $this->org->id])->id);
        }
        $call = $this->queuedExternal();

        $this->runJob($call);

        $this->assertNoProviderRequest();
        $this->assertEnds($call, CallOriginationStatus::FAILED, CallOriginationOutcome::DESTINATION_BLOCKED);
        $this->assertSame(0, $entry->fresh()->blocked_count);
    }

    public function test_an_own_did_removed_after_the_post_is_checked_as_external(): void
    {
        Http::fake();
        $call = $this->queued(['destination_type' => CallOriginationPartyType::OWN_DID, 'destination' => self::NUMBER]);

        $this->runJob($call);

        $this->assertNoProviderRequest();
        $this->assertEnds($call, CallOriginationStatus::FAILED, CallOriginationOutcome::DESTINATION_NOT_ALLOWED);
    }

    public function test_an_own_did_deactivated_after_the_post_is_checked_as_external(): void
    {
        Http::fake();
        DidNumber::factory()->inactive()->create(['organization_id' => $this->org->id, 'phone_number' => self::NUMBER]);
        $call = $this->queued(['destination_type' => CallOriginationPartyType::OWN_DID, 'destination' => self::NUMBER]);

        $this->runJob($call);

        $this->assertNoProviderRequest();
        $this->assertEnds($call, CallOriginationStatus::FAILED, CallOriginationOutcome::DESTINATION_NOT_ALLOWED);
    }

    public function test_a_did_of_another_organization_does_not_make_the_destination_own(): void
    {
        Http::fake();
        DidNumber::factory()->create(['organization_id' => Organization::factory()->create()->id, 'phone_number' => self::NUMBER]);
        $call = $this->queued(['destination_type' => CallOriginationPartyType::OWN_DID, 'destination' => self::NUMBER]);

        $this->runJob($call);

        $this->assertNoProviderRequest();
        $this->assertEnds($call, CallOriginationStatus::FAILED, CallOriginationOutcome::DESTINATION_NOT_ALLOWED);
    }

    // Origin

    public function test_a_row_with_an_outside_origin_and_no_rule_is_refused(): void
    {
        Http::fake();
        $key = $this->keyWith([
            ['resource' => 'call-originations', 'level' => 'write'],
            ['resource' => 'call-originations-external', 'level' => 'write'],
        ])[0];
        $call = $this->queued([
            'api_key_id' => $key->id,
            'origin_type' => CallOriginationPartyType::EXTERNAL,
            'origin' => '+12025550199',
        ]);

        $this->runJob($call);

        $this->assertNoProviderRequest();
        $this->assertEnds($call, CallOriginationStatus::FAILED, CallOriginationOutcome::ORIGIN_NOT_ALLOWED);
    }

    // Errors before the provider

    public function test_a_lookup_error_holding_the_number_fails_internal_error_without_leaking_it(): void
    {
        Http::fake();
        $this->mock(OutboundRoutingService::class)->shouldReceive('findOutboundWhitelistEntry')
            ->andThrow(new QueryException('mysql', 'select * from t where n = ?', [self::NUMBER], new RuntimeException('x')));
        $call = $this->queuedExternal();

        $this->runJob($call);

        $this->assertNoProviderRequest();
        $this->assertEnds($call, CallOriginationStatus::FAILED, CallOriginationOutcome::INTERNAL_ERROR);
        $this->assertSame(1, $this->loggedAt('error'));
        $this->assertSame(1, $this->loggedAt('warning')); // the placement line, outcome internal_error
        $contexts = array_map(fn (MessageLogged $e) => $e->context['exception'] ?? null, $this->logged);
        $this->assertContains(QueryException::class, $contexts);
        $this->assertNoNumberLogged();
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    // Provider outcomes

    public function test_a_refused_provider_call_fails_provider_error(): void
    {
        Http::fake(['*/calls/*/application' => Http::response([], 403)]);
        $call = $this->queued();

        $this->runJob($call);

        $this->assertEnds($call, CallOriginationStatus::FAILED, CallOriginationOutcome::PROVIDER_ERROR);
    }

    public function test_an_unknown_provider_outcome_leaves_the_row_placing_with_a_warning(): void
    {
        Http::fake(['*/calls/*/application' => fn () => throw new ConnectionException('timed out')]);
        $call = $this->queuedExternal();
        $this->allowRule();

        $this->runJob($call);

        $this->assertEnds($call, CallOriginationStatus::PLACING);
        $this->assertGreaterThanOrEqual(1, $this->loggedAt('warning'));
        $this->assertNoNumberLogged();
    }

    /** @return array<string, array{0: int, 1: string, 2: CallOriginationStatus, 3: ?CallOriginationOutcome}> */
    public static function responseShapes(): array
    {
        return [
            '500 with a body' => [500, '{"error":"boom"}', CallOriginationStatus::FAILED, CallOriginationOutcome::PROVIDER_ERROR],
            '503 with no body' => [503, '', CallOriginationStatus::FAILED, CallOriginationOutcome::PROVIDER_ERROR],
            '429' => [429, '{}', CallOriginationStatus::FAILED, CallOriginationOutcome::PROVIDER_ERROR],
            '200 with a non-JSON body' => [200, 'not json', CallOriginationStatus::ORIGIN_RINGING, null],
            '200 with an empty body' => [200, '', CallOriginationStatus::ORIGIN_RINGING, null],
        ];
    }

    /** The client maps every non-2xx to refused and a 2xx without a token to accepted: only a transport failure is unknown. */
    #[DataProvider('responseShapes')]
    public function test_each_provider_response_shape_ends_as_the_client_maps_it(int $status, string $body, CallOriginationStatus $expected, ?CallOriginationOutcome $outcome): void
    {
        Http::fake(['*/calls/*/application' => Http::response($body, $status)]);
        $call = $this->queued();

        $this->runJob($call);

        $this->assertEnds($call, $expected, $outcome);
        $this->assertNull($call->session_token);
    }

    public function test_a_row_exactly_at_the_cutoff_is_claimed_and_one_second_older_expires(): void
    {
        config(['call_origination.max_queue_seconds' => 30]);
        Carbon::setTestNow('2026-01-01 12:00:30');
        $this->fakeProviderAccepts();
        $atCutoff = $this->queued(['created_at' => '2026-01-01 12:00:00']);
        $past = $this->queued(['created_at' => '2026-01-01 11:59:59']);

        $this->runJob($atCutoff);
        $this->runJob($past);

        $this->assertEnds($atCutoff, CallOriginationStatus::ORIGIN_RINGING);
        $this->assertEnds($past, CallOriginationStatus::FAILED, CallOriginationOutcome::EXPIRED);
        $this->assertCount(1, $this->providerRequests());
    }

    public function test_a_throwable_from_the_client_leaves_the_row_placing_with_a_warning(): void
    {
        Http::fake(['*/calls/*/application' => fn () => throw new RuntimeException('boom '.self::NUMBER)]);
        $call = $this->queued();

        $this->runJob($call);

        $this->assertEnds($call, CallOriginationStatus::PLACING);
        $this->assertGreaterThanOrEqual(1, $this->loggedAt('warning'));
        $this->assertNoNumberLogged();
    }

    // Once only

    public function test_two_runs_on_one_row_send_one_request(): void
    {
        $this->fakeProviderAccepts();
        $call = $this->queued();

        $this->runJob($call);
        $this->runJob($call);

        $this->assertCount(1, $this->providerRequests());
    }

    /** @return array<string, array{0: CallOriginationStatus}> */
    public static function notQueued(): array
    {
        return [
            'placing' => [CallOriginationStatus::PLACING],
            'failed' => [CallOriginationStatus::FAILED],
            'ended' => [CallOriginationStatus::ENDED],
        ];
    }

    #[DataProvider('notQueued')]
    public function test_a_row_that_is_not_queued_is_left_alone(CallOriginationStatus $status): void
    {
        Http::fake();
        $call = $this->queued(['status' => $status]);

        $this->runJob($call);

        $this->assertNoProviderRequest();
        $this->assertSame($status, $call->refresh()->status);
    }

    public function test_a_row_older_than_the_cutoff_expires_with_no_provider_request(): void
    {
        Http::fake();
        $call = $this->queued(['created_at' => now()->subSeconds((int) config('call_origination.max_queue_seconds') + 5)]);

        $this->runJob($call);

        $this->assertNoProviderRequest();
        $this->assertEnds($call, CallOriginationStatus::FAILED, CallOriginationOutcome::EXPIRED);
    }

    public function test_failed_expires_a_queued_row(): void
    {
        $call = $this->queued();

        (new PlaceCallOrigination($call->id))->failed(new RuntimeException('timeout'));

        $this->assertEnds($call, CallOriginationStatus::FAILED, CallOriginationOutcome::EXPIRED);
    }

    public function test_failed_leaves_a_placing_row(): void
    {
        $call = $this->queued(['status' => CallOriginationStatus::PLACING]);

        (new PlaceCallOrigination($call->id))->failed(new RuntimeException('timeout'));

        $this->assertEnds($call, CallOriginationStatus::PLACING);
    }

    public function test_an_unknown_id_logs_a_warning_and_returns(): void
    {
        Http::fake();

        $this->runJob(999999);

        $this->assertNoProviderRequest();
        $this->assertSame(1, $this->loggedAt('warning'));
    }

    // Payload and queue

    public function test_the_serialized_job_holds_the_id_only(): void
    {
        $call = $this->queuedExternal();

        $serialized = serialize(new PlaceCallOrigination($call->id));

        $this->assertStringContainsString((string) $call->id, $serialized);
        $this->assertStringNotContainsString(self::DIGITS, $serialized);
        $this->assertStringNotContainsString('101', str_replace((string) $call->id, '', $serialized));
    }

    public function test_dispatch_pushes_to_redis_on_the_origination_queue_even_with_the_sync_default(): void
    {
        Queue::fake();
        config(['queue.default' => 'sync']);

        PlaceCallOrigination::dispatch(7);

        Queue::assertPushed(PlaceCallOrigination::class, fn (PlaceCallOrigination $job) => $job->connection === 'redis' && $job->queue === 'call-origination');
    }

    public function test_the_job_settings_are_fixed(): void
    {
        $job = new PlaceCallOrigination(1);

        $this->assertSame(1, $job->tries);
        $this->assertSame(15, $job->timeout);
        $this->assertTrue($job->failOnTimeout);
        $this->assertSame('call-origination', PlaceCallOrigination::QUEUE);
    }
}
