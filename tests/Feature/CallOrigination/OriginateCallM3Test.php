<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\ExtensionType;
use App\Jobs\PlaceCallOrigination;
use App\Models\ApiKey;
use App\Models\CallOrigination;
use App\Models\CallQueue;
use App\Models\CallQueueAgent;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\InboundBlacklist;
use App\Models\IvrMenu;
use App\Models\IvrMenuOption;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Scopes\OrganizationScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\CallOrigination\Support\FakesCloudonixOrigination;
use Tests\TestCase;

/** External origin to an extension: the origin is rung first on its rule's trunk, then routed to the destination (S-006, SR-05, SR-06). */
final class OriginateCallM3Test extends TestCase
{
    use FakesCloudonixOrigination;
    use RefreshDatabase;

    private const ORIGIN = '+12025550123';

    private const OTHER_NUMBER = '+12025550177';

    private const TRUNK = 'carrier-a';

    private ApiKey $key;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrigination();
        Http::fake([
            '*/calls/*/application' => Http::response(['token' => self::PROVIDER_TOKEN], 200),
            'http://acd-worker:8084/*' => Http::response(['position' => 1], 200),
        ]);
        [$this->key, $this->token] = $this->keyWith([
            ['resource' => 'call-originations', 'level' => 'write'],
            ['resource' => 'call-originations-external', 'level' => 'write'],
        ]);
        $this->queueExtension500();
    }

    private function queueExtension500(): void
    {
        $queue = CallQueue::factory()->create(['organization_id' => $this->org->id, 'moh_recording_id' => null]);
        $agent = Extension::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('extension_number', '102')->firstOrFail();
        CallQueueAgent::factory()->create(['organization_id' => $this->org->id, 'call_queue_id' => $queue->id, 'user_id' => $agent->user_id]);
        Extension::factory()->create([
            'organization_id' => $this->org->id,
            'extension_number' => '500',
            'type' => ExtensionType::QUEUE,
            'configuration' => ['call_queue_id' => $queue->id],
        ]);
    }

    private function rule(array $attributes = []): OutboundWhitelist
    {
        return OutboundWhitelist::factory()->create($attributes + [
            'organization_id' => $this->org->id,
            'destination_country' => 'US',
            'destination_prefix' => null,
            'outbound_trunk_name' => self::TRUNK,
            'status' => 'active',
        ]);
    }

    private function did(string $number): DidNumber
    {
        return DidNumber::factory()->create(['organization_id' => $this->org->id, 'phone_number' => $number, 'status' => 'active']);
    }

    private function blacklist(string $number): InboundBlacklist
    {
        return InboundBlacklist::create([
            'organization_id' => $this->org->id, 'match_type' => 'exact', 'caller_id_pattern' => $number,
            'is_global' => true, 'rejection_strategy' => 'drop', 'status' => 'active',
        ]);
    }

    private function fromExternal(?string $token = null, string $destination = '500'): TestResponse
    {
        return $this->originate($token ?? $this->token, ['origin' => self::ORIGIN, 'destination' => $destination]);
    }

    /** @return array<string, mixed> the one origin-leg request the job sent */
    private function originLegPayload(): array
    {
        $requests = array_values(array_filter($this->providerRequests(), fn (Request $r) => str_contains($r->url(), '/application')));
        $this->assertCount(1, $requests);

        return $requests[0]->data();
    }

    private function runJob(int $id): void
    {
        app()->call([new PlaceCallOrigination($id), 'handle']);
    }

    private function assertRefusedAtPost(TestResponse $response, int $status, string $code): void
    {
        $response->assertStatus($status)->assertJsonPath('error.code', $code);
        $this->assertNoProviderRequest();
        $this->assertSame(0, CallOrigination::count());
    }

    public function test_the_origin_is_rung_on_the_rules_trunk_with_the_rule_did_as_caller_id(): void
    {
        $this->rule(['default_caller_id_did_id' => $this->did('+12025550111')->id]);

        $this->fromExternal()->assertStatus(202);

        $payload = $this->originLegPayload();
        $this->assertSame(self::ORIGIN, $payload['destination']);
        $this->assertSame(self::TRUNK, $payload['trunk']);
        $this->assertSame(3600, $payload['timeLimit']);
        $this->assertSame('+12025550111', $payload['caller-id']);
        $call = CallOrigination::firstOrFail();
        $this->assertSame('external', $call->origin_type->value);
        $this->assertSame('origin_ringing', $call->status->value);
    }

    public function test_caller_id_falls_back_to_the_organization_default_did(): void
    {
        $this->rule();
        $this->org->forceFill(['settings' => ['default_outbound_caller_id_did_id' => $this->did('+12025550113')->id]])->save();

        $this->fromExternal()->assertStatus(202);

        $this->assertSame('+12025550113', $this->originLegPayload()['caller-id']);
    }

    public function test_caller_id_is_unknown_when_nothing_is_configured(): void
    {
        $this->rule();

        $this->fromExternal()->assertStatus(202);

        $this->assertSame('Unknown', $this->originLegPayload()['caller-id']);
    }

    public function test_m1_and_m2_payloads_carry_no_trunk_and_the_internal_time_limit(): void
    {
        $this->rule();

        $this->originate($this->token, ['origin' => '101', 'destination' => '102'])->assertStatus(202);
        $this->originate($this->token, ['origin' => '101', 'destination' => self::OTHER_NUMBER])->assertStatus(202);

        $payloads = array_map(fn (Request $r) => $r->data(), $this->providerRequests());
        $this->assertCount(2, $payloads);
        foreach ($payloads as $payload) {
            $this->assertSame('101', $payload['destination']);
            $this->assertArrayNotHasKey('trunk', $payload);
            $this->assertSame(14400, $payload['timeLimit']);
        }
    }

    /** @return array<string, array{list<array{resource: string, level: string}>}> */
    public static function keysWithoutTheExternalWrite(): array
    {
        return [
            'no external permission' => [[['resource' => 'call-originations', 'level' => 'write']]],
            'external at read only' => [[['resource' => 'call-originations', 'level' => 'write'], ['resource' => 'call-originations-external', 'level' => 'read']]],
        ];
    }

    #[DataProvider('keysWithoutTheExternalWrite')]
    public function test_a_key_without_the_external_write_is_refused_and_keeps_m1_and_m2(array $permissions): void
    {
        $this->rule();
        $token = $this->keyWith($permissions)[1];

        $this->assertRefusedAtPost($this->fromExternal($token), 403, 'external_origin_not_permitted');

        $this->originate($token, ['origin' => '101', 'destination' => '102'])->assertStatus(202);
        $this->originate($token, ['origin' => '101', 'destination' => self::OTHER_NUMBER])->assertStatus(202);
    }

    public function test_an_origin_without_a_rule_is_origin_not_allowed(): void
    {
        $this->assertRefusedAtPost($this->fromExternal(), 422, 'origin_not_allowed');
    }

    public function test_a_blacklisted_origin_is_origin_blocked(): void
    {
        $this->rule();
        $this->blacklist(self::ORIGIN);

        $this->assertRefusedAtPost($this->fromExternal(), 422, 'origin_blocked');
    }

    public function test_a_rule_without_a_trunk_is_a_misconfigured_route_on_the_origin_field(): void
    {
        $this->rule(['outbound_trunk_name' => '']);

        $response = $this->fromExternal();

        $this->assertRefusedAtPost($response, 422, 'outbound_route_misconfigured');
        $response->assertJsonPath('error.details.field', 'origin');
    }

    public function test_the_connect_url_routes_the_destination_like_a_dialed_call(): void
    {
        $this->rule();
        $this->fromExternal()->assertStatus(202);
        $call = CallOrigination::firstOrFail();

        $connected = $this->postJson($this->originLegPayload()['url'], ['Session' => self::PROVIDER_TOKEN])->assertOk();

        $routed = $this->postJson('/api/voice/route', [
            'CallSid' => self::PROVIDER_TOKEN, 'Session' => self::PROVIDER_TOKEN,
            'From' => self::ORIGIN, 'To' => '500', 'Domain' => self::DOMAIN, 'Direction' => 'subscriber',
        ], ['Authorization' => 'Bearer '.self::KEY]);
        $this->assertSame($routed->getContent(), $connected->getContent());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/queue/enqueue') && $r['callId'] === self::PROVIDER_TOKEN);
        $this->assertSame('connected', $call->fresh()->status->value);
    }

    /** T-063: the signed connect, then the IVR digit callback of the same session; the second Dial keeps the outside origin's category. */
    #[DataProvider('followOnModes')]
    public function test_the_dial_after_an_ivr_digit_follows_the_outside_origin_category_end_to_end(string $mode, bool $records): void
    {
        $this->rule();
        CloudonixSettings::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $this->org->id)->update(['call_recording_mode' => $mode]);
        $agent = Extension::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('extension_number', '102')->firstOrFail();
        $menu = IvrMenu::factory()->active()->create(['organization_id' => $this->org->id, 'max_turns' => 3]);
        IvrMenuOption::create([
            'ivr_menu_id' => $menu->id, 'input_digits' => '1', 'description' => 'Agent',
            'destination_type' => 'extension', 'destination_id' => $agent->id, 'priority' => 1,
        ]);
        Extension::factory()->create([
            'organization_id' => $this->org->id, 'extension_number' => '600', 'type' => ExtensionType::IVR,
            'configuration' => ['ivr_menu_id' => $menu->id],
        ]);
        Redis::del('ivr:call:'.self::PROVIDER_TOKEN);

        try {
            $this->fromExternal(null, '600')->assertStatus(202);
            $connected = $this->postJson($this->originLegPayload()['url'], ['Session' => self::PROVIDER_TOKEN])->assertOk();
            $this->assertStringContainsString('<Gather', $connected->getContent());

            $digit = $this->postJson(route('voice.ivr-input', ['menu_id' => $menu->id], false), [
                'CallSid' => self::PROVIDER_TOKEN, 'Session' => self::PROVIDER_TOKEN, 'Digits' => '1',
                'From' => self::ORIGIN, 'To' => '600', 'Domain' => self::DOMAIN, 'Direction' => 'subscriber',
            ], ['Authorization' => 'Bearer '.self::KEY])->assertOk()->getContent();

            $this->assertStringContainsString('<Dial', $digit);
            $this->assertSame($records, str_contains($digit, 'record='));
        } finally {
            Redis::del('ivr:call:'.self::PROVIDER_TOKEN);
        }
    }

    /** @return array<string, array{string, bool}> */
    public static function followOnModes(): array
    {
        return ['outbound mode records' => ['outbound', true], 'inbound mode does not' => ['inbound', false]];
    }

    public function test_a_no_answer_ends_the_row_and_fetches_no_destination_cxml(): void
    {
        $this->rule();
        $this->fromExternal()->assertStatus(202);

        $this->postJson($this->originLegPayload()['callback'], ['status' => 'cancel', 'token' => self::PROVIDER_TOKEN])->assertNoContent();

        $call = CallOrigination::firstOrFail();
        $this->assertSame('ended', $call->status->value);
        $this->assertSame('no_answer', $call->outcome->value);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/queue/enqueue'));
    }

    /** @return array<string, array{mixed}> */
    public static function unusableCaps(): array
    {
        return ['zero' => [0], 'empty' => [''], 'non-numeric' => ['abc']];
    }

    #[DataProvider('unusableCaps')]
    public function test_an_unusable_external_cap_never_reaches_the_time_limit(mixed $configured): void
    {
        config(['call_origination.max_external_call_seconds' => $configured]);
        $this->rule();

        $this->fromExternal()->assertStatus(202);

        $this->assertSame(1, $this->originLegPayload()['timeLimit']);
        $this->assertSame(1, CallOrigination::firstOrFail()->call_cap_seconds);
    }

    /** The POST accepts and queues; the job decides again before the origin is rung. */
    private function queuedExternalCall(): CallOrigination
    {
        Queue::fake();
        $this->fromExternal()->assertStatus(202);

        return CallOrigination::firstOrFail();
    }

    public function test_a_rule_removed_between_the_202_and_the_job_ends_failed_origin_not_allowed(): void
    {
        $rule = $this->rule();
        $call = $this->queuedExternalCall();
        $rule->delete();

        $this->runJob($call->id);

        $this->assertSame('failed', $call->fresh()->status->value);
        $this->assertSame('origin_not_allowed', $call->fresh()->outcome->value);
        $this->assertNoProviderRequest();
    }

    public function test_an_origin_blacklisted_between_the_202_and_the_job_ends_failed_origin_blocked(): void
    {
        $this->rule();
        $call = $this->queuedExternalCall();
        $this->blacklist(self::ORIGIN);

        $this->runJob($call->id);

        $this->assertSame('origin_blocked', $call->fresh()->outcome->value);
        $this->assertNoProviderRequest();
    }

    public function test_the_trunk_cleared_between_the_202_and_the_job_ends_failed_route_misconfigured(): void
    {
        $rule = $this->rule();
        $call = $this->queuedExternalCall();
        $rule->update(['outbound_trunk_name' => '']);

        $this->runJob($call->id);

        $this->assertSame('outbound_route_misconfigured', $call->fresh()->outcome->value);
        $this->assertNoProviderRequest();
    }

    public function test_the_external_grant_removed_between_the_202_and_the_job_cancels_the_call(): void
    {
        $this->rule();
        $call = $this->queuedExternalCall();
        $this->key->permissions()->where('resource', 'call-originations-external')->delete();

        $this->runJob($call->id);

        $this->assertSame('failed', $call->fresh()->status->value);
        $this->assertSame('cancelled', $call->fresh()->outcome->value);
        $this->assertNoProviderRequest();
    }

    public function test_the_destination_is_checked_before_the_origin(): void
    {
        // An M4 row (no rule for either number): the destination refusal comes first.
        $call = $this->m4Row();

        $this->runJob($call->id);

        $this->assertSame('destination_not_allowed', $call->fresh()->outcome->value);
        $this->assertNoProviderRequest();
    }

    /** An external-to-external row built directly, with no rule for either number. */
    private function m4Row(): CallOrigination
    {
        return CallOrigination::factory()->create([
            'organization_id' => $this->org->id,
            'api_key_id' => $this->key->id,
            'status' => 'queued',
            'origin_type' => 'external',
            'origin' => self::ORIGIN,
            'destination_type' => 'external',
            'destination' => self::OTHER_NUMBER,
            'call_cap_seconds' => 3600,
        ]);
    }

    public function test_an_origin_in_a_region_the_rule_does_not_allow_is_origin_not_allowed(): void
    {
        $this->rule(['destination_country' => 'US']);

        $response = $this->originate($this->token, ['origin' => '+14165550123', 'destination' => '500']);

        $this->assertRefusedAtPost($response, 422, 'origin_not_allowed');
    }

    public function test_another_organizations_rule_does_not_allow_the_origin(): void
    {
        $this->rule(['organization_id' => Organization::factory()->create()->id]);

        $this->assertRefusedAtPost($this->fromExternal(), 422, 'origin_not_allowed');
    }

    public function test_another_organizations_blacklist_entry_does_not_block_the_origin(): void
    {
        $this->rule();
        InboundBlacklist::create([
            'organization_id' => Organization::factory()->create()->id, 'match_type' => 'exact', 'caller_id_pattern' => self::ORIGIN,
            'is_global' => true, 'rejection_strategy' => 'drop', 'status' => 'active',
        ]);

        $this->fromExternal()->assertStatus(202);
    }

    public function test_another_organizations_did_is_never_the_caller_id(): void
    {
        $foreign = DidNumber::factory()->create(['organization_id' => Organization::factory()->create()->id, 'phone_number' => '+12025550188', 'status' => 'active']);
        $this->rule(['default_caller_id_did_id' => $foreign->id]);
        $this->org->forceFill(['settings' => ['default_outbound_caller_id_did_id' => $foreign->id]])->save();

        $this->fromExternal()->assertStatus(202);

        $this->assertSame('Unknown', $this->originLegPayload()['caller-id']);
    }

    public function test_the_external_grant_removed_between_the_job_and_the_connect_refuses_the_connect(): void
    {
        $this->rule();
        $this->fromExternal()->assertStatus(202);
        $this->key->permissions()->where('resource', 'call-originations-external')->delete();

        $connected = $this->postJson($this->originLegPayload()['url'], ['Session' => self::PROVIDER_TOKEN])->assertOk();

        $this->assertStringNotContainsString('<Dial', $connected->getContent());
        $call = CallOrigination::firstOrFail();
        $this->assertSame('ended', $call->status->value);
        $this->assertSame('cancelled', $call->outcome->value);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/queue/enqueue'));
    }

    /**
     * N-2: a FORWARD extension dials an outside number, so it is an outward-dialing destination (D-2).
     * These M3 pins do not guard the destination-type rule: on M3 the external origin alone needs the grant.
     * The rule has its own pins with an extension origin: OriginateCallValidationTest (outwardDestinationTypes, POST),
     * PlaceCallOriginationJobTest (authorityLost, job) and CallOriginationCallbackTest (outwardDialingTypes, connect).
     */
    private function forwardExtension(): void
    {
        Extension::factory()->create([
            'organization_id' => $this->org->id,
            'extension_number' => '600',
            'type' => ExtensionType::FORWARD,
            'configuration' => ['forward_to' => self::OTHER_NUMBER],
        ]);
    }

    private function revokeExternalGrant(): void
    {
        $this->key->permissions()->where('resource', 'call-originations-external')->delete();
    }

    #[DataProvider('keysWithoutTheExternalWrite')]
    public function test_a_forward_destination_is_refused_for_a_key_without_the_external_write(array $permissions): void
    {
        $this->rule();
        $this->forwardExtension();

        $this->assertRefusedAtPost($this->fromExternal($this->keyWith($permissions)[1], '600'), 403, 'external_origin_not_permitted');
    }

    public function test_a_forward_destination_is_accepted_for_a_key_with_the_external_write(): void
    {
        $this->rule();
        $this->forwardExtension();

        $this->fromExternal(destination: '600')->assertStatus(202);
    }

    public function test_the_grant_removed_after_the_202_cancels_a_forward_destination_in_the_job(): void
    {
        $this->rule();
        $this->forwardExtension();
        Queue::fake();
        $this->fromExternal(destination: '600')->assertStatus(202);
        $call = CallOrigination::firstOrFail();
        $this->revokeExternalGrant();

        $this->runJob($call->id);

        $this->assertSame('cancelled', $call->fresh()->outcome->value);
        $this->assertNoProviderRequest();
    }

    public function test_the_grant_removed_after_the_202_refuses_a_forward_destination_at_the_connect_with_no_dial(): void
    {
        $this->rule();
        $this->forwardExtension();
        $this->fromExternal(destination: '600')->assertStatus(202);
        $this->revokeExternalGrant();

        $connected = $this->postJson($this->originLegPayload()['url'], ['Session' => self::PROVIDER_TOKEN])->assertOk();

        $this->assertStringNotContainsString('<Dial', $connected->getContent());
        $this->assertSame('cancelled', CallOrigination::firstOrFail()->outcome->value);
    }

    public function test_a_logging_fault_after_a_recorded_refusal_is_not_reported_as_a_failed_write(): void
    {
        $this->rule();
        $this->fromExternal()->assertStatus(202);
        $this->revokeExternalGrant();
        $log = Log::partialMock();
        $log->shouldReceive('info')->with('call_origination.connect', Mockery::any())->once()->andThrow(new RuntimeException('log sink down'));
        $log->shouldReceive('info')->withAnyArgs()->andReturnNull();
        $writeFailures = [];
        $log->shouldReceive('error')->andReturnUsing(function (string $message) use (&$writeFailures): void {
            if (str_contains($message, 'could not be recorded')) {
                $writeFailures[] = $message;
            }
        });

        $connected = $this->postJson($this->originLegPayload()['url'], ['Session' => self::PROVIDER_TOKEN])->assertOk();

        $this->assertSame([], $writeFailures);
        $this->assertStringNotContainsString('<Dial', $connected->getContent());
        $this->assertStringContainsString('are not allowed', $connected->getContent());
        $call = CallOrigination::firstOrFail();
        $this->assertSame('ended', $call->status->value);
        $this->assertSame('cancelled', $call->outcome->value);
    }

    private function setRecordingMode(string $mode): void
    {
        CloudonixSettings::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $this->org->id)
            ->firstOrFail()
            ->update(['call_recording_mode' => $mode]);
    }

    /** The connect answer's Dial `record` attribute, or null when the Dial carries none. */
    private function connectRecordAttribute(): ?string
    {
        $dial = simplexml_load_string($this->postJson($this->originLegPayload()['url'], ['Session' => self::PROVIDER_TOKEN])->assertOk()->getContent());
        $record = $dial->Dial['record'];

        return $record === null ? null : (string) $record;
    }

    /** @return array<string, array{string, string|null}> */
    public static function recordingModesForAnOutsideOrigin(): array
    {
        return [
            'outbound mode records' => ['outbound', 'record-from-answer'],
            'internal mode alone does not record' => ['internal', null],
            'inbound mode does not record' => ['inbound', null],
            'disabled records nothing' => ['disabled', null],
        ];
    }

    #[DataProvider('recordingModesForAnOutsideOrigin')]
    public function test_the_connect_recording_follows_the_outbound_mode_for_an_extension_destination(string $mode, ?string $expected): void
    {
        $this->rule();
        $this->setRecordingMode($mode);
        $this->fromExternal(destination: '102')->assertStatus(202);

        $this->assertSame($expected, $this->connectRecordAttribute());
    }

    #[DataProvider('recordingModesForAnOutsideOrigin')]
    public function test_the_connect_recording_follows_the_outbound_mode_for_an_own_did_destination(string $mode, ?string $expected): void
    {
        $this->rule();
        $this->did(self::OTHER_NUMBER)->update([
            'routing_type' => 'extension',
            'routing_config' => ['extension_id' => Extension::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('extension_number', '102')->firstOrFail()->id],
        ]);
        $this->setRecordingMode($mode);
        $this->fromExternal(destination: self::OTHER_NUMBER)->assertStatus(202);

        $this->assertSame($expected, $this->connectRecordAttribute());
    }

    // Pins the full-body replacement in connect() (caller input is dropped); a structural guard, not a test of the manager.
    public function test_a_category_field_in_the_connect_body_does_not_change_the_recording(): void
    {
        $this->rule();
        $this->setRecordingMode('internal');
        $this->fromExternal(destination: '102')->assertStatus(202);

        $dial = $this->postJson($this->originLegPayload()['url'], ['Session' => self::PROVIDER_TOKEN, '_call_category' => 'internal'])->assertOk()->getContent();

        $this->assertStringNotContainsString('record=', $dial);
    }

    // Pins the query clear in connect(): the signed URL still verifies with an extra parameter, so only the clear drops it.
    public function test_a_category_query_parameter_on_the_signed_connect_url_does_not_change_the_recording(): void
    {
        $this->rule();
        $this->setRecordingMode('internal');
        $this->fromExternal(destination: '102')->assertStatus(202);

        $url = $this->originLegPayload()['url'].'&_call_category=internal';
        $dial = $this->postJson($url, ['Session' => self::PROVIDER_TOKEN, '_call_category' => 'internal'])->assertOk()->getContent();

        $this->assertStringContainsString('<Dial', $dial);
        $this->assertStringNotContainsString('record=', $dial);
    }

    public function test_a_category_field_in_a_subscriber_webhook_does_not_make_it_outbound(): void
    {
        $this->setRecordingMode('outbound');

        $routed = $this->postJson('/api/voice/route', [
            'CallSid' => 'webhook-1', 'Session' => 'webhook-1', '_call_category' => 'outbound',
            'From' => '101', 'To' => '102', 'Domain' => self::DOMAIN, 'Direction' => 'subscriber',
        ], ['Authorization' => 'Bearer '.self::KEY])->assertOk()->getContent();

        $this->assertStringContainsString('<Dial', $routed);
        $this->assertStringNotContainsString('record=', $routed);
    }
}
