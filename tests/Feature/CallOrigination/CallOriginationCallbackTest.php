<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\CallOriginationStatus;
use App\Models\CallOrigination;
use App\Models\CallQueue;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\QueueCall;
use App\Services\CallQueue\ConferenceOfferService;
use App\Services\VoiceRouting\VoiceRoutingManager;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Mockery;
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
        $this->mock(VoiceRoutingManager::class, fn ($mock) => $mock->shouldReceive('handleInbound')->andThrow(new \RuntimeException('routing exploded')));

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
