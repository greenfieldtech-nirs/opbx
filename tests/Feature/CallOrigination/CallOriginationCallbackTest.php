<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\CallOriginationPartyType;
use App\Enums\CallOriginationStatus;
use App\Enums\ExtensionType;
use App\Models\ApiKey;
use App\Models\CallOrigination;
use App\Models\CallQueue;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\InboundBlacklist;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Models\QueueCall;
use App\Services\CallOrigination\OutsideLegPolicy;
use App\Services\CallQueue\ConferenceOfferService;
use App\Services\VoiceRouting\VoiceRoutingManager;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\CallOrigination\Support\BuildsOriginationCallbacks;
use Tests\TestCase;

class CallOriginationCallbackTest extends TestCase
{
    use BuildsOriginationCallbacks;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = $this->createOrganizationWithExtensions();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_m1_connect_returns_the_cxml_of_a_dialed_call_and_marks_the_row_connected(): void
    {
        $call = $this->placingCall();

        $routed = $this->postJson('/api/voice/route', [
            'CallSid' => 'CAorig1', 'From' => '101', 'To' => '102', 'Domain' => self::DOMAIN, 'Direction' => 'subscriber',
        ], ['Authorization' => 'Bearer '.self::KEY]);
        $connected = $this->postConnect($call);

        $routed->assertOk();
        $this->assertStringContainsString('<Dial', $routed->getContent());
        $this->assertSame($routed->getContent(), $connected->getContent());
        $call->refresh();
        $this->assertSame(CallOriginationStatus::CONNECTED, $call->status);
        $this->assertNotNull($call->answered_at);
    }

    /** Cloudonix percent-encodes the stored callback URL again, so any %XX in it arrives double-encoded. */
    #[DataProvider('callIdsOfEveryPaddingLength')]
    public function test_a_status_callback_whose_url_was_encoded_twice_still_ends_the_call(int $id): void
    {
        $call = $this->placingCall(null, 'connected', ['id' => $id]);

        $this->postJson(str_replace('%', '%25', $this->signer()->statusUrl($call)), ['status' => 'connected', 'action' => 'deleted', 'token' => $call->session_token])->assertNoContent();

        $this->assertSame(CallOriginationStatus::ENDED, $call->refresh()->status);
    }

    /** @return array<string, array{int}> */
    public static function callIdsOfEveryPaddingLength(): array
    {
        return ['nine digits' => [900000001], 'ten digits' => [9000000001], 'eleven digits' => [90000000001]];
    }

    public function test_the_request_body_cannot_change_who_is_called_or_the_tenant(): void
    {
        $other = $this->createOtherOrganizationWithExtension105();
        $baseline = $this->postConnect($this->placingCall())->getContent();

        $tampered = $this->postConnect($this->placingCall(), ['From' => '105', 'To' => '105', '_organization_id' => $other->id, 'Direction' => 'inbound']);

        $this->assertSame($baseline, $tampered->getContent());
    }

    public function test_only_the_verified_session_token_reaches_routing_whatever_else_the_request_carries(): void
    {
        $stored = 'tok-'.uniqid();
        $call = $this->placingCall(null, 'originRinging');
        $call->forceFill(['session_token' => $stored])->save();
        $baseline = $this->postConnect($this->placingCall())->getContent();
        $hostileCallSid = 'evil-'.uniqid();
        $url = $this->signer()->connectUrl($call).'&CallSid='.$hostileCallSid.'&rr_start=3';

        $response = $this->postJson($url, [
            'Session' => $stored,
            'CallSid' => $hostileCallSid,
            'SessionData' => ['attempt_number' => 7, 'callback_type' => 'x'],
            'rr_start' => 5,
            'Domain' => self::DOMAIN,
        ]);

        $this->assertSame($baseline, $response->getContent());
        $this->assertTrue((bool) Redis::exists("cdr:answerer:{$this->org->id}:{$stored}"));
        $this->assertFalse((bool) Redis::exists("cdr:answerer:{$this->org->id}:{$hostileCallSid}"));
    }

    public function test_routing_receives_only_the_row_values_and_the_verified_token(): void
    {
        $call = $this->placingCall(null, 'originRinging');
        $captured = new \ArrayObject;
        $this->mock(VoiceRoutingManager::class, fn ($mock) => $mock->shouldReceive('handleInbound')->once()
            ->andReturnUsing(function ($request) use ($captured) {
                $captured['request'] = $request;

                return response('<Response/>');
            }));

        $this->postJson($this->signer()->connectUrl($call).'&SessionData[attempt_number]=7&rr_start=3&CallSid=evil', [
            'Session' => $call->session_token,
            'CallSid' => 'evil',
            'SessionData' => ['attempt_number' => 7],
            'rr_start' => 5,
            'Domain' => self::DOMAIN,
            'From' => '105',
        ]);
        $seen = $captured['request'] ?? null;
        $this->assertNotNull($seen);
        $expected = [
            'Direction' => 'subscriber', 'From' => '101', 'To' => '102', '_organization_id' => $this->org->id,
            'Session' => $call->session_token, 'CallSid' => $call->session_token,
        ];
        $received = $seen->all();
        ksort($expected);
        ksort($received);
        $this->assertSame($expected, $received);
        $this->assertSame([], $seen->query->all());
    }

    public function test_an_array_valued_signature_parameter_is_refused_not_a_server_error(): void
    {
        $call = $this->placingCall();
        $query = (string) parse_url($this->signer()->connectUrl($call), PHP_URL_QUERY);
        parse_str($query, $parts);

        $connect = $this->postJson(route('voice.call-origination-connect', ['sd' => [$parts['sd']], 'sig' => [$parts['sig']]], false), []);
        $status = $this->postJson(route('voice.call-origination-status', ['sd' => $parts['sd'], 'sig' => [$parts['sig']]], false), []);

        $connect->assertOk();
        $this->assertStringContainsString('unavailable', strtolower($connect->getContent()));
        $status->assertForbidden();
    }

    public function test_a_validly_signed_url_for_an_unknown_call_is_refused_on_both_routes(): void
    {
        $call = $this->placingCall();
        $ghost = $call->replicate();
        $ghost->id = $call->id + 1000;

        $connect = $this->postJson($this->signer()->connectUrl($ghost), ['Domain' => self::DOMAIN]);
        $status = $this->postJson($this->signer()->statusUrl($ghost), ['status' => 'busy']);

        $this->assertStringContainsString('unavailable', strtolower($connect->getContent()));
        $status->assertForbidden();
    }

    public function test_an_exception_inside_connect_still_answers_cxml(): void
    {
        $this->mock(VoiceRoutingManager::class, fn ($mock) => $mock->shouldReceive('handleInbound')->andThrow(new RuntimeException('routing exploded')));

        $response = $this->postConnect($this->placingCall());

        $response->assertOk();
        $this->assertStringContainsString('application/xml', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('<Hangup', $response->getContent());
    }

    public function test_a_payload_re_signed_with_another_organization_for_this_row_is_refused(): void
    {
        $rowOfB = $this->placingCall($this->org);
        $orgA = Organization::factory()->create();
        $forged = $rowOfB->replicate();
        $forged->id = $rowOfB->id;
        $forged->organization_id = $orgA->id;

        $response = $this->postJson($this->signer()->connectUrl($forged), ['CallSid' => 'CAorig1', 'Domain' => self::DOMAIN]);

        $this->assertStringContainsString('unavailable', strtolower($response->getContent()));
        $this->assertSame(CallOriginationStatus::PLACING, $rowOfB->fresh()->status);
    }

    public function test_a_tampered_signature_is_refused_on_both_routes_and_logged(): void
    {
        Log::spy();
        $call = $this->placingCall();

        $this->postJson($this->tamper($this->signer()->connectUrl($call)), ['Domain' => self::DOMAIN])->assertOk();
        $this->postJson($this->tamper($this->signer()->statusUrl($call)), ['status' => 'busy'])->assertForbidden();

        $this->assertConnectRefusedStatusUntouched($call);
        Log::shouldHaveReceived('warning')->atLeast()->times(2);
    }

    public function test_an_expired_signature_is_refused_and_one_just_inside_the_window_is_accepted(): void
    {
        $now = Carbon::parse('2026-12-12 10:00:00');
        Carbon::setTestNow($now);
        $connectTtl = (int) config('call_origination.ring_timeout') + 60;
        $call = $this->placingCall();
        $connectUrl = $this->signer()->connectUrl($call);
        $statusUrl = $this->signer()->statusUrl($call);

        Carbon::setTestNow($now->copy()->addSeconds($connectTtl + 1));
        $this->assertStringContainsString('unavailable', strtolower($this->postJson($connectUrl, ['Domain' => self::DOMAIN])->getContent()));
        $this->assertSame(CallOriginationStatus::PLACING, $call->fresh()->status);

        Carbon::setTestNow($now->copy()->addSeconds($connectTtl));
        $this->assertStringContainsString('<Dial', $this->postJson($connectUrl, ['Domain' => self::DOMAIN, 'CallSid' => 'CAorig1'])->getContent());

        $statusTtl = $call->call_cap_seconds + $connectTtl;
        Carbon::setTestNow($now->copy()->addSeconds($statusTtl + 1));
        $this->postJson($statusUrl, ['status' => 'busy'])->assertForbidden();
        Carbon::setTestNow($now->copy()->addSeconds($statusTtl));
        $this->postJson($statusUrl, ['status' => 'busy'])->assertNoContent();
    }

    public function test_a_url_of_the_other_purpose_is_refused(): void
    {
        $call = $this->placingCall();

        $statusUrlAtConnect = str_replace('/status?', '/connect?', $this->signer()->statusUrl($call));
        $connectUrlAtStatus = str_replace('/connect?', '/status?', $this->signer()->connectUrl($call));

        $this->assertStringContainsString('unavailable', strtolower($this->postJson($statusUrlAtConnect, ['Domain' => self::DOMAIN])->getContent()));
        $this->postJson($connectUrlAtStatus, ['status' => 'busy'])->assertForbidden();
        $this->assertSame(CallOriginationStatus::PLACING, $call->fresh()->status);
    }

    public function test_a_url_signed_by_the_conference_offer_service_is_refused(): void
    {
        $call = $this->placingCall();
        $queue = (new CallQueue)->forceFill(['id' => 1, 'organization_id' => $this->org->id, 'agent_ring_timeout' => 30]);
        $queueCall = (new QueueCall)->forceFill(['call_id' => 'qc-1']);
        $foreign = app(ConferenceOfferService::class)->signedUrl('voice.queue-conference-join', $queue, $queueCall);
        parse_str((string) parse_url($foreign, PHP_URL_QUERY), $query);

        $connect = $this->postJson(route('voice.call-origination-connect', $query, false), ['Domain' => self::DOMAIN]);
        $status = $this->postJson(route('voice.call-origination-status', $query, false), ['status' => 'busy']);

        $this->assertStringContainsString('unavailable', strtolower($connect->getContent()));
        $status->assertForbidden();
        $this->assertSame(CallOriginationStatus::PLACING, $call->fresh()->status);
    }

    public function test_a_get_request_is_not_allowed(): void
    {
        $call = $this->placingCall();

        $this->getJson($this->signer()->connectUrl($call))->assertStatus(405);
        $this->getJson($this->signer()->statusUrl($call))->assertStatus(405);
    }

    public function test_the_logged_request_context_carries_no_signature_credentials(): void
    {
        Log::spy();
        $call = $this->placingCall();
        $url = $this->signer()->statusUrl($call);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->postJson($url, ['status' => 'ringing'])->assertNoContent();

        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []) => $message === 'Voice app request received'
            && ! array_key_exists('sd', $context['payload'])
            && ! array_key_exists('sig', $context['payload'])
            && $context['route'] === 'voice.call-origination-status')->once();
        Log::shouldNotHaveReceived('info', [Mockery::any(), Mockery::on(fn ($context) => str_contains(json_encode($context), $query['sig']))]);
    }

    private const NUMBER = '+12025550123';

    private function connectedToExternal(array $attributes = []): CallOrigination
    {
        return $this->placingCall(null, 'placing', $attributes + ['destination_type' => CallOriginationPartyType::EXTERNAL, 'destination' => self::NUMBER]);
    }

    private function rule(array $attributes = []): OutboundWhitelist
    {
        return OutboundWhitelist::factory()->create($attributes + [
            'organization_id' => $this->org->id,
            'destination_country' => 'US',
            'destination_prefix' => null,
            'outbound_trunk_name' => 'carrier-a',
            'status' => 'active',
        ]);
    }

    /** The connect answers unavailable with no Dial, the row ends with the outcome and keeps answered_at, and a later status callback changes nothing. */
    private function assertConnectRefused(CallOrigination $call, string $outcome, string $text): void
    {
        $response = $this->postConnect($call);

        $response->assertOk();
        $this->assertStringContainsString($text, $response->getContent());
        $this->assertStringNotContainsString('<Dial', $response->getContent());
        $row = $call->fresh();
        $this->assertSame(CallOriginationStatus::ENDED, $row->status);
        $this->assertSame($outcome, $row->outcome->value);
        $this->assertNotNull($row->answered_at);
        $this->assertNotNull($row->ended_at);
        $this->postStatus($call, ['status' => 'no-answer'])->assertNoContent();
        $this->assertSame($outcome, $call->fresh()->outcome->value);
        $this->assertSame(CallOriginationStatus::ENDED, $call->fresh()->status);
    }

    public function test_a_rule_deactivated_before_the_connect_refuses_it(): void
    {
        $rule = $this->rule();
        $call = $this->connectedToExternal();
        $rule->update(['status' => 'inactive']);

        $this->assertConnectRefused($call, 'destination_not_allowed', 'Outbound calls to this destination are not allowed');
    }

    public function test_a_trunk_cleared_before_the_connect_refuses_it(): void
    {
        $rule = $this->rule();
        $call = $this->connectedToExternal();
        $rule->update(['outbound_trunk_name' => '']);

        $this->assertConnectRefused($call, 'outbound_route_misconfigured', 'Outbound route configuration error');
    }

    public function test_a_number_blacklisted_before_the_connect_refuses_it(): void
    {
        $this->rule();
        $call = $this->connectedToExternal();
        InboundBlacklist::create([
            'organization_id' => $this->org->id, 'match_type' => 'exact', 'caller_id_pattern' => self::NUMBER,
            'is_global' => true, 'rejection_strategy' => 'drop', 'status' => 'active',
        ]);

        $this->assertConnectRefused($call, 'destination_blocked', 'Outbound calls to this destination are not allowed');
    }

    public function test_an_external_destination_still_allowed_gets_the_cxml_of_normal_routing(): void
    {
        $this->rule();
        $call = $this->connectedToExternal();

        $routed = $this->postJson('/api/voice/route', [
            'CallSid' => 'CAorig1', 'From' => '101', 'To' => self::NUMBER, 'Domain' => self::DOMAIN, 'Direction' => 'subscriber',
        ], ['Authorization' => 'Bearer '.self::KEY]);
        $connected = $this->postConnect($call);

        $this->assertStringContainsString('<Dial', $routed->getContent());
        $this->assertSame($routed->getContent(), $connected->getContent());
        $this->assertSame(CallOriginationStatus::CONNECTED, $call->fresh()->status);
    }

    public function test_an_own_did_removed_before_the_connect_is_refused_when_no_rule_allows_it(): void
    {
        $call = $this->connectedToExternal(['destination_type' => CallOriginationPartyType::OWN_DID]);

        $this->assertConnectRefused($call, 'destination_not_allowed', 'Outbound calls to this destination are not allowed');
    }

    public function test_an_own_did_still_active_needs_no_rule_at_the_connect(): void
    {
        DidNumber::factory()->create(['organization_id' => $this->org->id, 'phone_number' => self::NUMBER, 'status' => 'active']);
        $call = $this->connectedToExternal(['destination_type' => CallOriginationPartyType::OWN_DID]);

        $this->postConnect($call)->assertOk();

        $this->assertSame(CallOriginationStatus::CONNECTED, $call->fresh()->status);
    }

    public function test_a_key_revoked_between_the_claim_and_the_connect_gets_a_hangup_and_no_outside_leg(): void
    {
        $this->rule();
        $call = $this->connectedToExternal();
        ApiKey::findOrFail($call->api_key_id)->forceFill(['revoked_at' => now()])->save();

        $this->assertConnectRefused($call, 'cancelled', 'Goodbye');
    }

    public function test_a_key_that_lost_the_origination_grant_is_refused_at_the_connect(): void
    {
        $call = $this->placingCall(null, 'placing', [], [['resource' => 'call-originations-external', 'level' => 'write']]);

        $this->assertConnectRefused($call, 'cancelled', 'Goodbye');
    }

    public static function outwardDialingTypes(): array
    {
        return ['forward' => [ExtensionType::FORWARD], 'custom logic' => [ExtensionType::CUSTOM_LOGIC]];
    }

    #[DataProvider('outwardDialingTypes')]
    public function test_a_key_that_lost_the_external_grant_is_refused_for_a_destination_that_dials_outward(ExtensionType $type): void
    {
        Extension::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('extension_number', '102')->update(['type' => $type]);
        $call = $this->placingCall(null, 'placing', [], [['resource' => 'call-originations', 'level' => 'write']]);

        $this->assertConnectRefused($call, 'cancelled', 'Goodbye');
    }

    public function test_an_own_did_that_moved_to_another_organization_is_refused_without_a_rule(): void
    {
        DidNumber::factory()->create(['organization_id' => Organization::factory()->create()->id, 'phone_number' => self::NUMBER, 'status' => 'active']);
        $call = $this->connectedToExternal(['destination_type' => CallOriginationPartyType::OWN_DID]);

        $this->assertConnectRefused($call, 'destination_not_allowed', 'Outbound calls to this destination are not allowed');
    }

    public function test_a_fault_in_the_recheck_refuses_the_connect_and_logs_only_the_class_and_id(): void
    {
        $this->partialMock(OutsideLegPolicy::class)->shouldReceive('recheck')->andThrow(new RuntimeException('lookup failed for '.self::NUMBER));
        Log::spy();
        $call = $this->connectedToExternal();

        $this->assertConnectRefused($call, 'internal_error', 'Outbound calls to this destination are not allowed');

        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $context === ['call_origination_id' => $call->id, 'exception' => RuntimeException::class])->once();
    }

    public function test_a_failed_refusal_write_is_logged_with_class_and_id_and_still_answers_without_a_dial(): void
    {
        $call = $this->connectedToExternal();
        // The transitions class is final, so fail the refusal's own UPDATE (connected to ended with an outcome) at the connection.
        DB::beforeExecuting(function (string $query): void {
            if (str_starts_with($query, 'update `call_originations` set `status`') && str_contains($query, '`outcome`')) {
                throw new RuntimeException('database gone away for '.self::NUMBER);
            }
        });
        Log::spy();

        $response = $this->postConnect($call);

        $response->assertOk();
        $this->assertStringNotContainsString('<Dial', $response->getContent());
        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context) => $context === ['call_origination_id' => $call->id, 'exception' => RuntimeException::class])->once();
    }

    public function test_a_failed_refusal_write_logs_one_error_answers_the_refusal_prompt_and_claims_no_refusal(): void
    {
        $call = $this->connectedToExternal();
        DB::beforeExecuting(function (string $query): void {
            if (str_starts_with($query, 'update `call_originations` set `status`') && str_contains($query, '`outcome`')) {
                throw new RuntimeException('database gone away');
            }
        });
        Log::spy();

        $response = $this->postConnect($call);

        $response->assertOk();
        $this->assertStringContainsString('Outbound calls to this destination are not allowed', $response->getContent());
        $this->assertStringNotContainsString('<Dial', $response->getContent());
        Log::shouldHaveReceived('error')->once();
        // A refusal that was not recorded must not be logged as recorded.
        Log::shouldNotHaveReceived('info', fn ($message) => str_starts_with($message, 'Call origination connect refused'));
        $this->assertSame(CallOriginationStatus::CONNECTED, $call->fresh()->status);
    }

    public function test_a_log_channel_that_throws_after_the_refusal_write_leaves_the_row_ended(): void
    {
        $call = $this->connectedToExternal();
        Log::listen(function (MessageLogged $event): void {
            if (str_starts_with($event->message, 'Call origination connect refused')) {
                throw new RuntimeException('log channel down');
            }
        });

        $response = $this->postConnect($call);

        $this->assertStringNotContainsString('<Dial', $response->getContent());
        $this->assertSame(CallOriginationStatus::ENDED, $call->fresh()->status);
    }

    public function test_an_inactive_organization_at_the_connect_is_refused(): void
    {
        $call = $this->placingCall();
        $this->org->forceFill(['status' => 'suspended'])->save();

        $this->assertConnectRefused($call, 'cancelled', 'Goodbye');
    }

    private function createOtherOrganizationWithExtension105(): Organization
    {
        $other = Organization::factory()->create();
        Extension::factory()->withUser()->create(['organization_id' => $other->id, 'extension_number' => '105']);

        return $other;
    }

    private function tamper(string $url): string
    {
        // Flip the first signature character, so the result always differs from the real signature.
        return preg_replace_callback('/sig=([0-9a-f])/', fn (array $m) => 'sig='.($m[1] === '0' ? '1' : '0'), $url);
    }

    private function assertConnectRefusedStatusUntouched(CallOrigination $call): void
    {
        $this->assertSame(CallOriginationStatus::PLACING, $call->fresh()->status);
        $this->assertNull($call->fresh()->answered_at);
    }
}
