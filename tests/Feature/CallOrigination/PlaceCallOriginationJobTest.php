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
use App\Models\OutboundWhitelist;
use App\Services\CallOrigination\OutsideLegPolicy;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Log\Events\MessageLogged;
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
        return count(array_filter($this->logged, fn (MessageLogged $e) => $e->level === $level && str_starts_with($e->message, 'PlaceCallOrigination')));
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
            'global exact blacklist entry' => ['destination_blocked'],
            'did-scoped blacklist entry' => ['destination_blocked'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_a_refused_destination_fails_with_its_outcome_and_no_provider_request(string $outcome): void
    {
        Http::fake();
        $name = $this->dataName();
        match ($name) {
            'no rule' => null,
            'inactive rule' => $this->allowRule()->update(['status' => 'inactive']),
            'empty trunk' => $this->allowRule(''),
            default => $this->blockedNumber($name === 'did-scoped blacklist entry'),
        };
        $call = $this->queuedExternal();
        $blockedBefore = (int) InboundBlacklist::sum('blocked_count');

        $this->runJob($call);

        $this->assertNoProviderRequest();
        $this->assertEnds($call, CallOriginationStatus::FAILED, CallOriginationOutcome::from($outcome));
        $this->assertSame($blockedBefore, (int) InboundBlacklist::sum('blocked_count'));
    }

    private function blockedNumber(bool $didScoped): void
    {
        $this->allowRule();
        $entry = InboundBlacklist::create([
            'organization_id' => $this->org->id,
            'match_type' => 'exact',
            'caller_id_pattern' => self::NUMBER,
            'is_global' => ! $didScoped,
            'rejection_strategy' => 'drop',
            'status' => 'active',
        ]);
        if ($didScoped) {
            $did = DidNumber::factory()->create(['organization_id' => $this->org->id]);
            $entry->didNumbers()->attach($did->id);
        }
    }

    public function test_an_own_did_removed_after_the_post_is_checked_as_external(): void
    {
        Http::fake();
        $call = $this->queued(['destination_type' => CallOriginationPartyType::OWN_DID, 'destination' => self::NUMBER]);

        $this->runJob($call);

        $this->assertNoProviderRequest();
        $this->assertEnds($call, CallOriginationStatus::FAILED, CallOriginationOutcome::DESTINATION_NOT_ALLOWED);
    }

    // Errors before the provider

    public function test_a_lookup_error_holding_the_number_fails_internal_error_without_leaking_it(): void
    {
        Http::fake();
        $this->mock(OutsideLegPolicy::class)->shouldReceive('evaluateDestination')
            ->andThrow(new QueryException('mysql', 'select * from t where n = ?', [self::NUMBER], new RuntimeException('x')));
        $call = $this->queuedExternal();

        $this->runJob($call);

        $this->assertNoProviderRequest();
        $this->assertEnds($call, CallOriginationStatus::FAILED, CallOriginationOutcome::INTERNAL_ERROR);
        $this->assertSame(1, $this->loggedAt('warning'));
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
