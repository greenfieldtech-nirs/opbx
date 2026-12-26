<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use App\Enums\UserRole;
use App\Jobs\ProcessInboundCallJob;
use App\Models\CallDetailRecord;
use App\Models\CallLog;
use App\Models\CloudonixSettings;
use App\Models\Organization;
use App\Models\SessionUpdate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** T-114b: recording details are not kept from call data, and whole payloads are not logged (SR-31). */
class CallDataRedactionTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'call-data-redaction-requests-api-key-123456';

    private const DOMAIN = 'call-data.example.com';

    private const TOKEN = 'redaction-session-token';

    private const CALLER = '+12025550142';

    private const KEPT_PROFILE = [
        'amd' => ['result' => 'human', 'confidence' => 0.9],
        'custom' => 'kept-value',
    ];

    private const DROPPED_PROFILE = [
        'raw-recordings' => ['2026/12/26/dropped-recording-id-0000'],
        'recordings' => ['dropped-recording-id-0000'],
        'app-call-data' => ['cxml' => 'dropped-cxml', 'recordingStatusCallback' => 'https://example.com/dropped-callback'],
    ];

    private Organization $organization;

    private string $log = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();

        CloudonixSettings::factory()->create([
            'organization_id' => $this->organization->id,
            'domain_name' => self::DOMAIN,
            'domain_requests_api_key' => self::API_KEY,
        ]);

        Event::listen(MessageLogged::class, function (MessageLogged $entry): void {
            $this->log .= $entry->message.' '.json_encode($entry->context, JSON_UNESCAPED_SLASHES)."\n";
        });
    }

    private function postWebhook(string $route, array $payload): TestResponse
    {
        return $this->postJson(
            "/api/webhooks/cloudonix/{$route}",
            $payload + ['domain' => self::DOMAIN],
            ['Authorization' => 'Bearer '.self::API_KEY],
        )->assertOk();
    }

    private function postCdr(string $callId, array $extra): CallDetailRecord
    {
        $this->postWebhook('cdr', $extra + [
            'timestamp' => time(),
            'from' => self::CALLER,
            'to' => '+12025550101',
            'disposition' => 'ANSWER',
            'duration' => 30,
            'billsec' => 25,
            'call_id' => $callId,
        ]);

        return CallDetailRecord::withoutGlobalScopes()->where('call_id', $callId)->sole();
    }

    private function postSessionUpdate(array $extra): SessionUpdate
    {
        $this->postWebhook('session-update', $extra + [
            'id' => 4242,
            'token' => self::TOKEN,
            'eventId' => 'redaction-event',
            'domainId' => 7,
            'subscriberId' => 8,
            'callerId' => self::CALLER,
            'destination' => '+12025550101',
            'direction' => 'incoming',
            'status' => 'ringing',
            'action' => 'updated',
            'reason' => 'progress',
            'createdAt' => '2026-12-26T10:00:00Z',
            'modifiedAt' => '2026-12-26T10:00:01Z',
        ]);

        return SessionUpdate::withoutGlobalScopes()->where('event_id', 'redaction-event')->sole();
    }

    private function assertNothingDropped(string $stored): void
    {
        $this->assertStringNotContainsString('raw-recordings', $stored);
        $this->assertStringNotContainsString('app-call-data', $stored);
        $this->assertStringNotContainsString('dropped-', $stored);
    }

    public function test_call_record_is_stored_and_logged_without_recording_details(): void
    {
        $callLog = CallLog::factory()->create([
            'organization_id' => $this->organization->id,
            'call_id' => 'redaction-cdr',
        ]);

        $cdr = $this->postCdr('redaction-cdr', [
            'session' => ['id' => 4242, 'token' => self::TOKEN, 'domainId' => 7, 'profile' => self::KEPT_PROFILE + self::DROPPED_PROFILE],
        ]);
        $sessionUpdate = SessionUpdate::withoutGlobalScopes()->where('action', 'cdr_final_status')->sole();

        $this->assertSame(self::KEPT_PROFILE, $cdr->raw_cdr['session']['profile']);
        $this->assertSame(self::KEPT_PROFILE, $callLog->refresh()->cloudonix_cdr['session']['profile']);
        $this->assertSame(self::KEPT_PROFILE, $sessionUpdate->profile['cdr_data']['session']['profile']);
        $this->assertNothingDropped(json_encode([$cdr->raw_cdr, $callLog->cloudonix_cdr, $sessionUpdate->profile]));
        // Both lines that carry profile data must have been captured, or the check below proves nothing.
        $this->assertStringContainsString('Received CDR webhook', $this->log);
        $this->assertStringContainsString('processAutoDialerCDR: ENTRY', $this->log);
        $this->assertNothingDropped($this->log);
        // The profile is not logged, not even the fields that are kept.
        $this->assertStringNotContainsString('session_profile', $this->log);
        $this->assertStringNotContainsString('kept-value', $this->log);

        $answer = $this->actingAs(User::factory()->for($this->organization)->create(['role' => UserRole::OWNER->value]), 'sanctum')
            ->getJson("/api/v1/call-detail-records/{$cdr->id}?include=raw_cdr")
            ->assertOk()
            ->assertJsonPath('data.raw_cdr.session.profile', self::KEPT_PROFILE);
        $this->assertNothingDropped($answer->getContent());
    }

    public function test_session_update_is_stored_and_logged_without_recording_details(): void
    {
        $sessionUpdate = $this->postSessionUpdate(['profile' => self::KEPT_PROFILE + self::DROPPED_PROFILE]);

        $this->assertEquals(self::KEPT_PROFILE, $sessionUpdate->profile);
        $this->assertNothingDropped($this->log);
    }

    public function test_call_record_log_holds_ids_but_no_payload_or_caller_number(): void
    {
        $this->postCdr('redaction-cdr-log', ['session' => ['id' => 4242, 'token' => self::TOKEN, 'domainId' => 7]]);

        $this->assertStringContainsString('redaction-cdr-log', $this->log);
        $this->assertStringContainsString(self::TOKEN, $this->log);
        $this->assertStringNotContainsString('"payload"', $this->log);
        $this->assertStringNotContainsString(ltrim(self::CALLER, '+'), $this->log);
    }

    public function test_call_status_log_holds_ids_but_no_payload_or_caller_number(): void
    {
        $this->postWebhook('call-status', [
            'CallSid' => 'redaction-status-call',
            'CallStatus' => 'ringing',
            'From' => self::CALLER,
            'token' => self::TOKEN,
        ]);

        $this->assertStringContainsString('redaction-status-call', $this->log);
        $this->assertStringContainsString(self::TOKEN, $this->log);
        $this->assertStringNotContainsString('"payload"', $this->log);
        $this->assertStringNotContainsString(ltrim(self::CALLER, '+'), $this->log);
    }

    public function test_call_initiated_job_is_queued_without_recording_details(): void
    {
        Queue::fake();

        $this->postWebhook('call-initiated', [
            'call_id' => 'redaction-initiated-call',
            'from' => self::CALLER,
            'to' => '+12025550101',
            'did' => '+12025550101',
            'SessionData' => ['profile' => self::DROPPED_PROFILE],
        ] + self::DROPPED_PROFILE);

        $job = Queue::pushed(ProcessInboundCallJob::class)->sole();
        $this->assertSame(['call_id', 'from_number', 'to_number'], array_keys($job->webhookData));
        $this->assertNothingDropped(serialize($job));
    }

    public function test_call_initiated_job_error_line_holds_only_the_call_id(): void
    {
        (new ProcessInboundCallJob([
            'call_id' => 'redaction-invalid-call',
            'from_number' => self::CALLER,
            'webhook_data' => self::DROPPED_PROFILE,
        ]))->handle();

        $this->assertStringContainsString("Invalid inbound call webhook data {\"call_id\":\"redaction-invalid-call\"}\n", $this->log);
        $this->assertNothingDropped($this->log);
    }

    public function test_call_record_without_a_session_or_profile_is_accepted(): void
    {
        $this->assertArrayNotHasKey('session', $this->postCdr('redaction-no-session', [])->raw_cdr);
        $this->assertSame(
            ['token' => self::TOKEN],
            $this->postCdr('redaction-no-profile', ['session' => ['token' => self::TOKEN]])->raw_cdr['session'],
        );
    }

    public function test_session_update_without_a_profile_is_accepted(): void
    {
        $this->assertSame([], $this->postSessionUpdate([])->profile);
    }
}
