<?php

declare(strict_types=1);

namespace Tests\Feature\Logging;

use App\Models\CallQueue;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Models\QueueCall;
use App\Services\CloudonixClient\CloudonixCallsClient;
use App\Services\PhoneNumberService;
use App\Services\VoiceRouting\VoiceRoutingCacheService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * SR-12: no full phone number in any log message or context written by the
 * shared request path (Cloudonix client, voice request middleware, callbacks).
 */
class SharedLogMaskingTest extends TestCase
{
    use RefreshDatabase;

    private const NUMBER = '+15550100123';

    private const DIGITS = '15550100123';

    // A number libphonenumber accepts, for the routing paths that parse it.
    private const ROUTED_NUMBER = '+12025550123';

    private const ROUTED_DIGITS = '12025550123';

    /** @var array<int, string> */
    private array $captured = [];

    /** @var array<int, string> */
    private array $capturedAtEveryLevel = [];

    /** @var array<string, array<string, mixed>> last context per message */
    private array $contexts = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloudonix.api.base_url' => 'https://cx.test']);
        Cache::flush();
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            // SR-12 covers info and above; debug lines are off in production.
            if ($event->level !== 'debug') {
                $this->captured[] = $event->message.' '.json_encode($event->context);
            }
            $this->contexts[$event->message] = $event->context;
            $this->capturedAtEveryLevel[] = $event->message.' '.json_encode($event->context);
        });
    }

    private function assertNoFullNumberLogged(string $digits = self::DIGITS): void
    {
        $this->assertNotEmpty($this->captured, 'expected the path to log something');
        foreach ($this->captured as $line) {
            $this->assertStringNotContainsString($digits, preg_replace('/\D/', '', $line), $line);
        }
    }

    // Debug lines too: the DID step logs the dialed number at debug level.
    private function assertNoFullNumberLoggedAtAnyLevel(string $digits): void
    {
        $this->assertNotEmpty($this->capturedAtEveryLevel, 'expected the path to log something');
        // Report every leaking record at once, not only the first.
        $leaks = array_filter($this->capturedAtEveryLevel, fn (string $line) => str_contains(preg_replace('/\D/', '', $line), $digits));
        $this->assertSame([], array_values($leaks), 'full number logged by these records');
    }

    private function callsClient(): CloudonixCallsClient
    {
        return new CloudonixCallsClient(new CloudonixSettings(['domain_uuid' => 'dom-1', 'domain_api_key' => 'XI-test-key']));
    }

    public function test_single_origination_failure_logs_no_number(): void
    {
        Http::fake(['cx.test/*' => Http::response('bad '.self::NUMBER, 500)]);

        $this->callsClient()->originateApplicationCall(['destination' => self::NUMBER]);

        $this->assertNoFullNumberLogged();
    }

    public function test_initiate_call_sends_the_raw_numbers_to_the_provider(): void
    {
        Http::fake(['cx.test/*' => Http::response(['callId' => 'c1'], 200)]);

        $this->callsClient()->initiateCall('+15550100456', self::NUMBER, 'trunk-1');

        Http::assertSent(fn ($request) => $request['from'] === '+15550100456'
            && $request['to'] === self::NUMBER
            && $request['trunk'] === 'trunk-1');
    }

    public function test_initiate_call_failure_logs_no_number(): void
    {
        Http::fake(['cx.test/*' => Http::response('rejected '.self::NUMBER.' / +1 555 010 0123', 500)]);

        $this->callsClient()->initiateCall('+15550100456', self::NUMBER, 'trunk-1');

        $this->assertNoFullNumberLogged();
    }

    public function test_initiate_call_exception_logs_no_number(): void
    {
        Http::fake(['cx.test/*' => fn () => throw new \RuntimeException('cannot reach '.self::NUMBER)]);

        try {
            $this->callsClient()->initiateCall('+15550100456', self::NUMBER, 'trunk-1');
        } catch (\Throwable) {
            // the error log is what is under test
        }

        $this->assertNoFullNumberLogged();
    }

    public function test_voice_request_masks_phone_keys_and_formatted_numbers_but_keeps_correlation_keys(): void
    {
        $this->postJson('/api/voice/route', [
            'From' => 15550100123,
            'To' => '(555) 010-0123',
            'Caller' => 'anonymous',
            'Note' => 'call +1 555 010 0123 back',
            'Ext' => '8000',
            'session_token' => 'tok-1234567890',
            'CallSid' => 'sid-98765432100',
        ]);

        $this->assertNoFullNumberLogged();
        $log = implode("\n", $this->captured);
        $this->assertStringContainsString('"From":"***0123"', $log);
        $this->assertStringContainsString('"Caller":"***"', $log);
        $this->assertStringContainsString('"Ext":"8000"', $log);
        $payload = $this->requestEntryPayload();
        $this->assertSame('tok-1234567890', $payload['session_token']);
        $this->assertSame('sid-98765432100', $payload['CallSid']);
    }

    public function test_numeric_scalar_under_an_unknown_key_is_masked(): void
    {
        $this->postJson('/api/voice/route', ['Reference' => 15550100123, 'Count' => 42]);

        $this->assertNoFullNumberLogged();
        $payload = $this->requestEntryPayload();
        $this->assertSame('***0123', $payload['Reference']);
        $this->assertSame(42, $payload['Count']);
    }

    /** @return array<string, array{string}> */
    public static function phoneKeys(): array
    {
        $keys = ['From', 'To', 'Caller', 'Called', 'ForwardedFrom', 'Destination', 'CallerId', 'caller_number', 'called-number', 'from_number', 'to_number', 'dialed_number', 'Origin'];

        return array_combine($keys, array_map(fn (string $key) => [$key], $keys));
    }

    #[DataProvider('phoneKeys')]
    public function test_every_phone_key_is_masked_whole(string $key): void
    {
        $this->postJson('/api/voice/route', [$key => 'anonymous']);

        $this->assertSame('***', $this->requestEntryPayload()[$key]);
    }

    #[DataProvider('phoneKeys')]
    public function test_every_phone_key_keeps_a_short_extension_readable(string $key): void
    {
        $this->postJson('/api/voice/route', [$key => '1001']);

        $this->assertSame('1001', $this->requestEntryPayload()[$key]);
    }

    public function test_short_digit_runs_under_unknown_keys_are_masked_and_ids_stay_readable(): void
    {
        $this->postJson('/api/voice/route', [
            'Digits' => '12345',
            'Note' => 'call 555012 now',
            'ring_group_id' => '123456',
            'dialed_extension' => '10001',
            'SessionToken' => '123456',
            'Duration' => 1234,
            'Token' => 'a12345b',
            'To' => '+12025550123',
        ]);

        $payload = $this->requestEntryPayload();
        $this->assertSame('***', $payload['Digits']);
        $this->assertSame('call *** now', $payload['Note']);
        $this->assertSame('123456', $payload['ring_group_id']);
        $this->assertSame('10001', $payload['dialed_extension']);
        $this->assertSame('123456', $payload['SessionToken']);
        $this->assertSame(1234, $payload['Duration']);
        $this->assertSame('a12345b', $payload['Token']);
        $this->assertSame('***0123', $payload['To']);
    }

    /** @return array<string, array{string, string}> */
    public static function valuesThatMustStayReadable(): array
    {
        return [
            'time of day' => ['12:30:45', '12:30:45'],
            'four digit sip code' => ['4860', '4860'],
            'four digit extension' => ['8000', '8000'],
            'hex token' => ['deadbeef12345cafe', 'deadbeef12345cafe'],
            'uuid group' => ['f47ac10b-58cc-4372-a567-0e12345b2c3d', 'f47ac10b-58cc-4372-a567-0e12345b2c3d'],
            'letter after the run' => ['12345x', '12345x'],
        ];
    }

    #[DataProvider('valuesThatMustStayReadable')]
    public function test_short_digit_mask_leaves_non_matching_values_alone(string $value, string $expected): void
    {
        $this->postJson('/api/voice/route', ['Detail' => $value]);

        $this->assertSame($expected, $this->requestEntryPayload()['Detail']);
    }

    public function test_seven_digit_runs_keep_the_last_four_and_seven_plus_digit_ints_are_masked(): void
    {
        $this->postJson('/api/voice/route', ['Detail' => 'ref 1234567 and 98765', 'Reference' => 1234567, 'Count' => 9999]);

        $payload = $this->requestEntryPayload();
        $this->assertSame('ref ***4567 and ***', $payload['Detail']);
        $this->assertSame('***4567', $payload['Reference']);
        $this->assertSame(9999, $payload['Count']);
    }

    /** @return array<string, array{string, mixed}> */
    public static function secretKeyValues(): array
    {
        return [
            'digits string' => ['Digits', '1234567890'],
            'digits int' => ['Digits', 123456],
            'pin' => ['pin', '4321'],
            'otp' => ['OTP', '987654'],
            'code' => ['code', 1234],
        ];
    }

    #[DataProvider('secretKeyValues')]
    public function test_secret_keys_are_masked_whole_whatever_the_value(string $key, mixed $value): void
    {
        $this->postJson('/api/voice/route', [$key => $value]);

        $this->assertSame('***', $this->requestEntryPayload()[$key]);
    }

    /** @return array<string, array{string}> */
    public static function keysThatOnlyLookLikeIds(): array
    {
        return ['paid' => ['paid'], 'valid' => ['valid'], 'Void' => ['Void']];
    }

    #[DataProvider('keysThatOnlyLookLikeIds')]
    public function test_keys_merely_ending_in_id_do_not_keep_short_numbers_readable(string $key): void
    {
        $this->postJson('/api/voice/route', [$key => '12345']);

        $this->assertSame('***', $this->requestEntryPayload()[$key]);
    }

    /** @return array<string, array{string}> */
    public static function idKeys(): array
    {
        $keys = ['id', 'ring_group_id', 'ring-group-id', 'ringGroupId', 'RingGroupID', 'member_ids'];

        return array_combine($keys, array_map(fn (string $key) => [$key], $keys));
    }

    #[DataProvider('idKeys')]
    public function test_id_keys_keep_short_numbers_readable(string $key): void
    {
        $this->postJson('/api/voice/route', [$key => '12345']);

        $this->assertSame('12345', $this->requestEntryPayload()[$key]);
    }

    public function test_list_elements_inherit_the_id_exemption_of_their_key(): void
    {
        $this->postJson('/api/voice/route', ['member_ids' => ['12345', 23456], 'Members' => ['12345', 23456]]);

        $payload = $this->requestEntryPayload();
        $this->assertSame(['12345', 23456], $payload['member_ids']);
        $this->assertSame(['***', '***'], $payload['Members']);
    }

    public function test_list_elements_inherit_the_secret_key(): void
    {
        $this->postJson('/api/voice/route', ['pin' => ['1234', 5678]]);

        $this->assertSame(['***', '***'], $this->requestEntryPayload()['pin']);
    }

    public function test_five_digit_int_under_an_unknown_key_is_masked_like_its_string_form(): void
    {
        $this->postJson('/api/voice/route', ['Account' => 123456, 'ring_group_id' => 123456]);

        $payload = $this->requestEntryPayload();
        $this->assertSame('***', $payload['Account']);
        $this->assertSame(123456, $payload['ring_group_id']);
    }

    public function test_phone_key_ending_in_id_is_still_masked_as_a_phone_key(): void
    {
        $this->postJson('/api/voice/route', ['CallerId' => '15550100123', 'caller_id' => 'anonymous']);

        $payload = $this->requestEntryPayload();
        $this->assertSame('***0123', $payload['CallerId']);
        $this->assertSame('***', $payload['caller_id']);
    }

    /** @return array<string, array{string, mixed, mixed}> */
    public static function edgeValues(): array
    {
        return [
            'null under unknown key' => ['Misc', null, null],
            'bool under unknown key' => ['Misc', true, true],
            'null under secret key' => ['Digits', null, null],
            'negative 6 digit int' => ['Misc', -123456, '-***'],
            'negative 4 digit int' => ['Misc', -1234, -1234],
            'sip code int' => ['Misc', 486, 486],
            'epoch seconds int' => ['timestamp', 1765800000, '***0000'],
            'kebab caller id' => ['Caller-ID', '12345', '12345'],
            'call sid stays' => ['CallSid', '123456', '123456'],
            'extension number key' => ['dialed_extension', 12345, 12345],
            // Known limit: an all-caps id key is not recognised, so it errs on the masking side.
            'all caps id key' => ['RINGGROUPID', '12345', '***'],
        ];
    }

    #[DataProvider('edgeValues')]
    public function test_edge_values_are_masked_or_kept_as_designed(string $key, mixed $value, mixed $expected): void
    {
        $this->postJson('/api/voice/route', [$key => $value]);

        $this->assertSame($expected, $this->requestEntryPayload()[$key]);
    }

    public function test_secret_key_holding_a_nested_map_masks_every_leaf(): void
    {
        $this->postJson('/api/voice/route', ['pin' => ['a' => ['b' => '12', 'c' => [1, 'x']], 'd' => 7]]);

        $this->assertSame(['a' => ['b' => '***', 'c' => ['***', '***']], 'd' => '***'], $this->requestEntryPayload()['pin']);
    }

    public function test_id_key_keeps_nested_map_values_readable_but_phone_leaf_is_still_masked(): void
    {
        $this->postJson('/api/voice/route', ['member_ids' => ['x' => '12345', 'To' => '+12025550123', 'pin' => '12345']]);

        $this->assertSame(['x' => '12345', 'To' => '***0123', 'pin' => '***'], $this->requestEntryPayload()['member_ids']);
    }

    public function test_very_long_digit_string_is_masked_without_error(): void
    {
        $this->postJson('/api/voice/route', ['Blob' => str_repeat('7', 200000), 'Note' => str_repeat('12345 ', 20000)]);

        $payload = $this->requestEntryPayload();
        $this->assertStringNotContainsString('7777777', $payload['Blob']);
        $this->assertStringNotContainsString('12345', $payload['Note']);
    }

    public function test_session_data_json_string_has_short_digit_runs_masked(): void
    {
        $this->postJson('/api/voice/route', ['session_data' => json_encode(['call_queue_id' => 12345, 'call_id' => 'call-1'])]);

        $this->assertStringNotContainsString('12345', $this->requestEntryPayload()['session_data']);
    }

    public function test_voice_auth_failure_logs_no_number(): void
    {
        $org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $org->id,
            'domain_name' => 'a.example.com',
            'domain_requests_api_key' => 'tokenA',
        ]);

        $this->postJson('/api/voice/route', ['Domain' => 'a.example.com', 'To' => self::NUMBER], ['Authorization' => 'Bearer wrong'])
            ->assertStatus(401);

        $this->assertLogged('Voice webhook authentication failed');
        $this->assertNoFullNumberLogged();
    }

    public function test_voice_auth_unknown_domain_logs_no_number(): void
    {
        $this->postJson('/api/voice/route', ['Domain' => 'nope.example.com', 'To' => self::NUMBER], ['Authorization' => 'Bearer x'])
            ->assertStatus(401);

        $this->assertLogged('Voice webhook: Organization not found for domain');
        $this->assertNoFullNumberLogged();
    }

    private function voiceOrg(): Organization
    {
        $org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $org->id,
            'domain_name' => 'a.example.com',
            'domain_requests_api_key' => 'tokenA',
        ]);
        Extension::factory()->create(['organization_id' => $org->id, 'extension_number' => '1001', 'status' => 'active']);
        Extension::factory()->create(['organization_id' => $org->id, 'extension_number' => '1002', 'status' => 'active']);

        return $org;
    }

    private function routeSubscriberCall(string $to, string $from): void
    {
        $this->postJson('/api/voice/route', [
            'Domain' => 'a.example.com',
            'Direction' => 'subscriber',
            'To' => $to,
            'From' => $from,
            'CallSid' => 'call-1',
        ], ['Authorization' => 'Bearer tokenA'])->assertOk();
    }

    public function test_subscriber_call_to_external_number_logs_no_number(): void
    {
        $org = $this->voiceOrg();
        OutboundWhitelist::factory()->create([
            'organization_id' => $org->id,
            'destination_country' => 'US',
            'destination_prefix' => '+1',
            'outbound_trunk_name' => 'trunk-us',
            'status' => 'active',
        ]);

        $this->routeSubscriberCall(self::ROUTED_NUMBER, '1001');

        $this->assertLogged('OutboundRoutingService: Routing outbound call via trunk');
        $this->assertNoFullNumberLogged(self::ROUTED_DIGITS);
    }

    public function test_subscriber_call_to_external_number_logs_no_number_at_any_level_and_masks_the_did_lookup_target(): void
    {
        $org = $this->voiceOrg();
        OutboundWhitelist::factory()->create([
            'organization_id' => $org->id,
            'destination_country' => 'US',
            'destination_prefix' => '+1',
            'outbound_trunk_name' => 'trunk-us',
            'status' => 'active',
        ]);

        $this->routeSubscriberCall(self::ROUTED_NUMBER, '1001');

        $message = 'InboundRoutingService: Checking for DID';
        $this->assertLogged($message);
        $this->assertSame('***0123', $this->contexts[$message]['to']);
        $this->assertNoFullNumberLoggedAtAnyLevel(self::ROUTED_DIGITS);
    }

    public function test_cache_failure_warning_masks_the_number_in_the_exception_message(): void
    {
        $org = $this->voiceOrg();
        Cache::shouldReceive('remember')->andThrow(new \RuntimeException('cache down for '.self::ROUTED_NUMBER));

        app(VoiceRoutingCacheService::class)->getExtension($org->id, self::ROUTED_NUMBER);

        $this->assertLogged('Voice routing cache: Cache unavailable, falling back to database');
        $this->assertNoFullNumberLoggedAtAnyLevel(self::ROUTED_DIGITS);
    }

    /** @return array<string, array{string}> */
    public static function ownDidRoutingTypes(): array
    {
        return ['routed DID' => ['ring_group'], 'call tracking DID' => ['call_tracking']];
    }

    #[DataProvider('ownDidRoutingTypes')]
    public function test_call_to_own_did_logs_the_did_masked(string $routingType): void
    {
        $org = $this->voiceOrg();
        DidNumber::factory()->create([
            'organization_id' => $org->id,
            'phone_number' => self::ROUTED_NUMBER,
            'routing_type' => $routingType,
            'routing_config' => ['ring_group_id' => 1],
            'status' => 'active',
        ]);

        $this->postJson('/api/voice/route', [
            'Domain' => 'a.example.com',
            'Direction' => 'subscriber',
            'To' => self::ROUTED_NUMBER,
            'From' => '1001',
            'CallSid' => 'call-1',
        ], ['Authorization' => 'Bearer tokenA']);

        foreach (['InboundRoutingService: DID lookup result', 'InboundRoutingService: routeDidCall started'] as $message) {
            $this->assertLogged($message);
            $this->assertSame('***0123', $this->contexts[$message]['did_phone_number'], $message);
        }
        $this->assertNoFullNumberLogged(self::ROUTED_DIGITS);
    }

    public function test_outbound_caller_id_is_logged_masked(): void
    {
        $org = $this->voiceOrg();
        OutboundWhitelist::factory()->create([
            'organization_id' => $org->id,
            'destination_country' => 'US',
            'destination_prefix' => '+1',
            'outbound_trunk_name' => 'trunk-us',
            'status' => 'active',
        ]);
        $callerDid = DidNumber::factory()->create([
            'organization_id' => $org->id,
            'phone_number' => '+12025550199',
            'routing_type' => 'ring_group',
            'routing_config' => ['ring_group_id' => 1],
            'status' => 'active',
        ]);
        Extension::withoutGlobalScopes()->where('organization_id', $org->id)->where('extension_number', '1001')
            ->update(['default_caller_id_did_id' => $callerDid->id]);

        $this->routeSubscriberCall(self::ROUTED_NUMBER, '1001');

        $message = 'OutboundRoutingService: Resolved outbound caller ID';
        $this->assertLogged($message);
        $this->assertSame('***0199', $this->contexts[$message]['caller_id']);
    }

    /** @return array<string, array{0: string, 1: string}> branch => [where the caller-ID DID is configured, log message] */
    public static function callerIdBranches(): array
    {
        return [
            'extension DID' => ['extension', 'OutboundCallerIdResolver: resolved from extension caller ID'],
            'whitelist rule DID' => ['whitelist', 'OutboundCallerIdResolver: resolved from whitelist caller ID'],
            'organization default DID' => ['organization', 'OutboundCallerIdResolver: resolved from organization default caller ID'],
        ];
    }

    #[DataProvider('callerIdBranches')]
    public function test_caller_id_resolver_logs_no_full_caller_id(string $branch, string $message): void
    {
        $org = $this->voiceOrg();
        $whitelist = OutboundWhitelist::factory()->create([
            'organization_id' => $org->id,
            'destination_country' => 'US',
            'destination_prefix' => '+1',
            'outbound_trunk_name' => 'trunk-us',
            'status' => 'active',
        ]);
        $callerDid = DidNumber::factory()->create([
            'organization_id' => $org->id,
            'phone_number' => '+12025550199',
            'routing_type' => 'ring_group',
            'routing_config' => ['ring_group_id' => 1],
            'status' => 'active',
        ]);
        match ($branch) {
            'extension' => Extension::withoutGlobalScopes()->where('organization_id', $org->id)
                ->where('extension_number', '1001')->update(['default_caller_id_did_id' => $callerDid->id]),
            'whitelist' => $whitelist->update(['default_caller_id_did_id' => $callerDid->id]),
            'organization' => $org->update(['settings' => ['default_outbound_caller_id_did_id' => $callerDid->id]]),
        };

        $this->routeSubscriberCall(self::ROUTED_NUMBER, '1001');

        $this->assertLogged($message);
        $this->assertSame('***0199', $this->contexts[$message]['caller_id']);
        $this->assertNoFullNumberLogged('12025550199');
    }

    public function test_switch_voice_application_logs_the_url_without_its_query(): void
    {
        Http::fake(['cx.test/*' => Http::response('nope', 500)]);

        $this->callsClient()->switchVoiceApplication('tok', 'https://app.test/api/voice/x?sd='.self::ROUTED_DIGITS.'&sig=abc123');

        $this->assertLogged('CloudonixClient: Switching voice application');
        $this->assertLogged('CloudonixClient: Failed to switch voice application');
        $this->assertSame('https://app.test/api/voice/x', $this->contexts['CloudonixClient: Failed to switch voice application']['url']);
        foreach ($this->captured as $line) {
            $this->assertStringNotContainsString('sd=', $line);
            $this->assertStringNotContainsString('sig=', $line);
        }
        $this->assertNoFullNumberLogged(self::ROUTED_DIGITS);
    }

    public function test_provider_exception_message_is_logged_masked(): void
    {
        Http::fake(['cx.test/*' => fn () => throw new \RuntimeException('cannot reach '.self::ROUTED_NUMBER)]);

        try {
            $this->callsClient()->getCallStatus('c1');
        } catch (\RuntimeException) {
            // The client rethrows after logging; the log line is what this test checks.
        }

        $this->assertLogged('Exception while getting call status from Cloudonix');
        $this->assertNoFullNumberLogged(self::ROUTED_DIGITS);
    }

    public function test_list_calls_filters_are_logged_masked(): void
    {
        Http::fake(['cx.test/*' => Http::response('nope', 500)]);

        $this->callsClient()->listCalls(['to' => self::ROUTED_NUMBER]);

        $this->assertLogged('Failed to list calls from Cloudonix');
        $this->assertStringContainsString('***0123', json_encode($this->contexts['Failed to list calls from Cloudonix']));
        $this->assertNoFullNumberLogged(self::ROUTED_DIGITS);
    }

    public function test_rejected_subscriber_call_to_external_number_logs_no_number(): void
    {
        $this->voiceOrg();

        $this->routeSubscriberCall(self::ROUTED_NUMBER, '1001');

        $this->assertLogged('OutboundRoutingService: Call rejected - destination not in outbound whitelist');
        $this->assertNoFullNumberLogged(self::ROUTED_DIGITS);
    }

    public function test_subscriber_call_to_extension_logs_no_number(): void
    {
        $this->voiceOrg();

        $this->routeSubscriberCall('1002', self::ROUTED_NUMBER);

        $this->assertLogged('VoiceRoutingManager: Subscriber direction call');
        $this->assertNoFullNumberLogged(self::ROUTED_DIGITS);
    }

    /** @return array<string, array{0: \Closure, 1: string}> */
    public static function failingClientCalls(): array
    {
        return [
            'call status' => [fn ($c) => $c->getCallStatus('c1'), 'Failed to get call status from Cloudonix'],
            'cdr' => [fn ($c) => $c->getCallCdr('c1'), 'Failed to get CDR from Cloudonix'],
            'hangup' => [fn ($c) => $c->hangupCall('c1'), 'Failed to hangup call'],
            'list calls' => [fn ($c) => $c->listCalls(), 'Failed to list calls from Cloudonix'],
            'end session' => [fn ($c) => $c->endSession('tok'), 'CloudonixClient: Failed to end session'],
            'fork call' => [fn ($c) => $c->forkCall('tok', ['number' => self::ROUTED_NUMBER], ['number' => self::ROUTED_NUMBER]), 'CloudonixClient: Failed to fork call'],
            'switch voice app' => [fn ($c) => $c->switchVoiceApplication('tok', 'https://app.test/x'), 'CloudonixClient: Failed to switch voice application'],
        ];
    }

    #[DataProvider('failingClientCalls')]
    public function test_failing_provider_response_body_is_logged_masked(\Closure $call, string $message): void
    {
        Http::fake(['cx.test/*' => Http::response('error for '.self::ROUTED_NUMBER, 500)]);

        $call($this->callsClient());

        $this->assertLogged($message);
        $this->assertStringContainsString('***0123', json_encode($this->contexts[$message]));
        $this->assertNoFullNumberLogged(self::ROUTED_DIGITS);
    }

    public function test_unparseable_number_in_phone_service_logs_no_number(): void
    {
        $tooLong = self::NUMBER.'4567890123';
        $service = app(PhoneNumberService::class);

        $this->assertNull($service->extractCallingCode($tooLong));
        $this->assertNull($service->validateAndFormatPhoneNumber($tooLong));

        $this->assertLogged('Failed to parse phone number for calling code extraction');
        $this->assertLogged('Failed to validate phone number');
        $this->assertNoFullNumberLogged();
    }

    private function assertLogged(string $message): void
    {
        $this->assertArrayHasKey($message, $this->contexts, "expected a '{$message}' log entry");
    }

    /** @return array<string, mixed> */
    private function requestEntryPayload(): array
    {
        $this->assertLogged('Voice app request received');

        return $this->contexts['Voice app request received']['payload'];
    }

    public function test_batch_origination_failure_logs_no_number(): void
    {
        Http::fake(['cx.test/*' => Http::response('bad '.self::NUMBER, 500)]);

        $this->callsClient()->originateApplicationCalls([['destination' => self::NUMBER]]);

        $this->assertNoFullNumberLogged();
    }

    public function test_voice_route_request_logs_no_number(): void
    {
        $this->postJson('/api/voice/route', [
            'Session' => 'sess-1',
            'From' => self::NUMBER,
            'To' => self::NUMBER,
            'Caller' => 'sip:'.self::NUMBER.'@x.io',
            'Called' => self::NUMBER,
            'Extra' => ['nested' => self::NUMBER],
        ]);

        $this->assertNoFullNumberLogged();
        $this->assertStringContainsString('***0123', implode("\n", $this->captured));
    }

    public function test_signed_queue_callback_logs_no_number(): void
    {
        $org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $org->id,
            'domain_name' => 'a.example.com',
            'domain_requests_api_key' => 'tokenA',
        ]);
        $queue = CallQueue::factory()->create(['organization_id' => $org->id]);
        QueueCall::factory()->create([
            'organization_id' => $org->id,
            'call_queue_id' => $queue->id,
            'call_id' => 'call-1',
        ]);

        $this->postJson('/api/callbacks/voice/queue-dial-callback', [
            'CallSid' => 'call-1',
            'CallStatus' => 'failed',
            'Domain' => 'a.example.com',
            'From' => self::NUMBER,
            'To' => self::NUMBER,
            'session_data' => json_encode([
                'call_queue_id' => $queue->id,
                'call_id' => 'call-1',
                'organization_id' => $org->id,
            ]),
        ], ['Authorization' => 'Bearer tokenA']);

        $this->assertNoFullNumberLogged();
    }
}
