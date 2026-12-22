<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use App\Http\Middleware\VerifyCloudonixSignature;
use App\Models\CallDetailRecord;
use App\Models\CloudonixSettings;
use App\Models\Organization;
use App\Models\SessionUpdate;
use App\Services\CallQueue\ExtensionPresenceTracker;
use App\Services\PhoneNumberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Characterisation of CloudonixWebhookController per event type.
 */
class CloudonixWebhookControllerTest extends TestCase
{
    use RefreshDatabase;

    private const DOMAIN = 'characterise.cloudonix.net';

    private const KEY = 'characterise-requests-api-key-1234567890';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->org = Organization::factory()->create();
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id,
            'domain_name' => self::DOMAIN,
            'domain_requests_api_key' => self::KEY,
        ]);
    }

    /** @return array<string, string> */
    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.self::KEY];
    }

    /** @return array<string, mixed> */
    private function cdrPayload(string $callId = 'cdr-call-1'): array
    {
        return [
            'timestamp' => time(),
            'domain' => self::DOMAIN,
            'from' => '+15550001111',
            'to' => '+15550002222',
            'disposition' => 'ANSWER',
            'duration' => 30,
            'billsec' => 25,
            'call_id' => $callId,
            'session' => ['token' => 'tok-'.$callId, 'id' => 4242],
        ];
    }

    /** @return array<string, mixed> */
    private function sessionPayload(string $eventId = 'evt-1'): array
    {
        return [
            'id' => 777001,
            'token' => 'session-tok',
            'eventId' => $eventId,
            'domainId' => 1,
            'domain' => self::DOMAIN,
            'subscriberId' => 1,
            'callerId' => '+15550001111',
            'destination' => '+15550002222',
            'direction' => 'incoming',
            'status' => 'ringing',
            'createdAt' => '2026-10-11T10:00:00Z',
            'modifiedAt' => '2026-10-11T10:00:01Z',
            'action' => 'dial',
            'reason' => 'ok',
        ];
    }

    public function test_cdr_happy_path_creates_one_record(): void
    {
        $this->postJson('/api/webhooks/cloudonix/cdr', $this->cdrPayload(), $this->auth())
            ->assertOk()
            ->assertJson(['message' => 'CDR Inserted successfully']);

        $this->assertSame(1, CallDetailRecord::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('call_id', 'cdr-call-1')->count());
    }

    public function test_cdr_with_bad_signature_is_rejected_and_stores_nothing(): void
    {
        $this->postJson('/api/webhooks/cloudonix/cdr', $this->cdrPayload(), ['Authorization' => 'Bearer nope'])
            ->assertUnauthorized();

        $this->assertSame(0, CallDetailRecord::withoutGlobalScopes()->count());
    }

    public function test_cdr_duplicate_delivery_leaves_one_record(): void
    {
        $this->postJson('/api/webhooks/cloudonix/cdr', $this->cdrPayload(), $this->auth())->assertOk();
        $this->postJson('/api/webhooks/cloudonix/cdr', $this->cdrPayload(), $this->auth())->assertOk();

        $this->assertSame(1, CallDetailRecord::withoutGlobalScopes()->where('call_id', 'cdr-call-1')->count());
    }

    public function test_session_update_happy_path_stores_one_row(): void
    {
        $this->postJson('/api/webhooks/cloudonix/session-update', $this->sessionPayload(), $this->auth())
            ->assertOk()
            ->assertJson(['message' => 'Session record updated successfully']);

        $this->assertSame(1, SessionUpdate::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('event_id', 'evt-1')->count());
    }

    public function test_session_update_bad_signature_is_rejected(): void
    {
        $this->postJson('/api/webhooks/cloudonix/session-update', $this->sessionPayload(), ['Authorization' => 'Bearer nope'])
            ->assertUnauthorized();

        $this->assertSame(0, SessionUpdate::withoutGlobalScopes()->count());
    }

    public function test_session_update_duplicate_event_is_acknowledged_once(): void
    {
        $this->postJson('/api/webhooks/cloudonix/session-update', $this->sessionPayload(), $this->auth())->assertOk();
        $this->postJson('/api/webhooks/cloudonix/session-update', $this->sessionPayload(), $this->auth())->assertOk();

        $this->assertSame(1, SessionUpdate::withoutGlobalScopes()->where('event_id', 'evt-1')->count());
    }

    public function test_session_update_failure_returns_json_error_with_logged_context(): void
    {
        Log::spy();
        $this->mock(PhoneNumberService::class, function ($mock): void {
            $mock->shouldReceive('normalizeToE164')->andThrow(new \RuntimeException('boom'));
        });

        $this->postJson('/api/webhooks/cloudonix/session-update', $this->sessionPayload('evt-fail'), $this->auth())
            ->assertStatus(500)
            ->assertJson(['error' => 'Session update processing failed']);

        Log::shouldHaveReceived('error')
            ->withArgs(fn ($m, $ctx = []) => $m === 'Session update processing failed' && ($ctx['event_id'] ?? null) === 'evt-fail' && ($ctx['session_id'] ?? null) === 777001)
            ->once();
    }

    public function test_session_update_ignores_statuses_outside_the_allow_list(): void
    {
        $payload = ['status' => 'completed'] + $this->sessionPayload();

        $this->postJson('/api/webhooks/cloudonix/session-update', $payload, $this->auth())
            ->assertOk()
            ->assertJson(['message' => 'Status not processed']);

        $this->assertSame(0, SessionUpdate::withoutGlobalScopes()->count());
    }

    public function test_completed_session_update_clears_extension_presence_even_though_it_is_not_stored(): void
    {
        // The webhook E.164-normalises the destination, so the presence key is '+1001'.
        $presence = app(ExtensionPresenceTracker::class);
        $connected = ['status' => 'connected', 'destination' => '1001', 'modifiedAt' => '2026-10-11T10:00:05Z'] + $this->sessionPayload('evt-c');
        $completed = ['status' => 'completed', 'destination' => '1001', 'modifiedAt' => '2026-10-11T10:01:00Z'] + $this->sessionPayload('evt-d');

        $this->postJson('/api/webhooks/cloudonix/session-update', $connected, $this->auth())->assertOk();
        $this->assertTrue($presence->isBusy($this->org->id, '+1001'));

        $this->postJson('/api/webhooks/cloudonix/session-update', $completed, $this->auth())->assertOk();

        $this->assertFalse($presence->isBusy($this->org->id, '+1001'));
        $this->assertSame(1, SessionUpdate::withoutGlobalScopes()->count(), 'the terminal update itself is still not stored');
    }

    /** @return array<string, mixed> */
    private function extensionPayload(string $eventId, string $status, string $modifiedAt, string $token = 'session-tok', string $action = 'dial'): array
    {
        return ['status' => $status, 'destination' => '1001', 'modifiedAt' => $modifiedAt, 'token' => $token, 'action' => $action]
            + $this->sessionPayload($eventId);
    }

    public function test_session_update_after_deleted_is_dropped_even_with_same_modified_at(): void
    {
        $presence = app(ExtensionPresenceTracker::class);
        $at = '2026-10-11T10:01:00Z';

        $this->postJson('/api/webhooks/cloudonix/session-update', $this->extensionPayload('evt-del', 'connected', $at, action: 'deleted'), $this->auth())->assertOk();
        $this->assertFalse($presence->isBusy($this->org->id, '+1001'));

        $this->postJson('/api/webhooks/cloudonix/session-update', $this->extensionPayload('evt-late', 'connected', $at), $this->auth())->assertOk();

        $this->assertFalse($presence->isBusy($this->org->id, '+1001'));
        $this->assertSame(0, SessionUpdate::withoutGlobalScopes()->where('event_id', 'evt-late')->count());
    }

    public function test_session_update_after_deleted_with_non_allowed_status_is_dropped_even_when_newer(): void
    {
        $presence = app(ExtensionPresenceTracker::class);

        $this->postJson('/api/webhooks/cloudonix/session-update', $this->extensionPayload('evt-del', 'completed', '2026-10-11T10:01:00Z', action: 'deleted'), $this->auth())->assertOk();
        $this->postJson('/api/webhooks/cloudonix/session-update', $this->extensionPayload('evt-late', 'ringing', '2026-10-11T10:02:00Z'), $this->auth())->assertOk();

        $this->assertFalse($presence->isBusy($this->org->id, '+1001'));
        $this->assertSame(0, SessionUpdate::withoutGlobalScopes()->where('event_id', 'evt-late')->count());
    }

    public function test_new_session_token_is_processed_after_another_session_was_deleted(): void
    {
        $presence = app(ExtensionPresenceTracker::class);

        $this->postJson('/api/webhooks/cloudonix/session-update', $this->extensionPayload('evt-del', 'completed', '2026-10-11T10:01:00Z', 'old-tok', 'deleted'), $this->auth())->assertOk();
        $this->postJson('/api/webhooks/cloudonix/session-update', $this->extensionPayload('evt-new', 'connected', '2026-10-11T10:02:00Z', 'new-tok'), $this->auth())->assertOk();

        $this->assertTrue($presence->isBusy($this->org->id, '+1001'));
        $this->assertSame(1, SessionUpdate::withoutGlobalScopes()->where('event_id', 'evt-new')->count());
    }

    private function createOtherOrganization(): Organization
    {
        $other = Organization::factory()->create();
        CloudonixSettings::factory()->create([
            'organization_id' => $other->id,
            'domain_name' => 'other.cloudonix.net',
            'domain_requests_api_key' => 'other-requests-api-key-1234567890',
        ]);

        return $other;
    }

    public function test_deleted_session_update_itself_is_stored(): void
    {
        $this->postJson('/api/webhooks/cloudonix/session-update', $this->extensionPayload('evt-del', 'connected', '2026-10-11T10:01:00Z', action: 'deleted'), $this->auth())->assertOk();

        $this->assertSame(1, SessionUpdate::withoutGlobalScopes()->where('event_id', 'evt-del')->where('organization_id', $this->org->id)->count());
    }

    public function test_resent_deleted_session_update_still_sets_the_marker(): void
    {
        $deleted = $this->extensionPayload('evt-del', 'connected', '2026-10-11T10:01:00Z', action: 'deleted');
        $this->postJson('/api/webhooks/cloudonix/session-update', $deleted, $this->auth())->assertOk();
        Cache::flush();

        $this->postJson('/api/webhooks/cloudonix/session-update', $deleted, $this->auth())->assertOk();
        $this->postJson('/api/webhooks/cloudonix/session-update', $this->extensionPayload('evt-late', 'ringing', '2026-10-11T10:02:00Z'), $this->auth())->assertOk();

        $this->assertSame(0, SessionUpdate::withoutGlobalScopes()->where('event_id', 'evt-late')->count());
    }

    public function test_same_token_in_another_organization_is_processed_after_a_deleted(): void
    {
        $other = $this->createOtherOrganization();

        $this->postJson('/api/webhooks/cloudonix/session-update', $this->extensionPayload('evt-del', 'completed', '2026-10-11T10:01:00Z', action: 'deleted'), $this->auth())->assertOk();
        $this->postJson('/api/webhooks/cloudonix/session-update', ['domain' => 'other.cloudonix.net'] + $this->extensionPayload('evt-other', 'connected', '2026-10-11T10:02:00Z'), ['Authorization' => 'Bearer other-requests-api-key-1234567890'])->assertOk();

        $this->assertSame(1, SessionUpdate::withoutGlobalScopes()->where('event_id', 'evt-other')->where('organization_id', $other->id)->count());
    }

    public function test_session_update_without_token_is_processed_as_before(): void
    {
        $payload = $this->extensionPayload('evt-notok', 'connected', '2026-10-11T10:01:00Z', action: 'deleted');
        unset($payload['token']);
        $this->postJson('/api/webhooks/cloudonix/session-update', $payload, $this->auth())->assertOk();
        $this->postJson('/api/webhooks/cloudonix/session-update', ['eventId' => 'evt-notok-2', 'action' => 'dial'] + $payload, $this->auth())->assertOk();

        $this->assertSame(2, SessionUpdate::withoutGlobalScopes()->whereIn('event_id', ['evt-notok', 'evt-notok-2'])->count());
    }

    public function test_request_authenticated_for_one_organization_changes_nothing_in_another_with_json_content_type(): void
    {
        $other = $this->createOtherOrganization();
        $payload = $this->crossOrgPayload();

        // The body names the first org under owner.domain only, so the query `domain` is the one
        // handlers would read: it is authenticated too, and the first org's key does not match it.
        $this->postJson('/api/webhooks/cloudonix/session-update?domain=other.cloudonix.net', $payload, $this->auth())->assertUnauthorized();

        $this->assertNothingStored($other);
    }

    /** @return array<string, mixed> deleted-session payload with no top-level domain */
    private function crossOrgPayload(): array
    {
        $payload = $this->extensionPayload('evt-x', 'connected', '2026-10-11T10:01:00Z', action: 'deleted');
        unset($payload['domain']);

        return $payload + ['owner' => ['domain' => ['name' => self::DOMAIN]]];
    }

    public function test_request_authenticated_for_one_organization_changes_nothing_in_another_with_non_json_content_type(): void
    {
        $other = $this->createOtherOrganization();
        $payload = $this->crossOrgPayload();
        $fields = array_diff_key($payload, ['owner' => 1]) + ['domain' => 'other.cloudonix.net'];

        // text/plain: the raw body is not part of the request's input, so only the query string
        // (session fields and the other domain) is authenticated and the first org's key fails.
        $this->call('POST', '/api/webhooks/cloudonix/session-update?'.http_build_query($fields), [], [], [], [
            'CONTENT_TYPE' => 'text/plain',
            'HTTP_AUTHORIZATION' => 'Bearer '.self::KEY,
        ], json_encode($payload))->assertUnauthorized();

        $this->assertNothingStored($other);
    }

    public function test_session_update_takes_the_tenant_from_the_authenticated_organization_not_the_payload_domain(): void
    {
        $other = $this->createOtherOrganization();
        $payload = ['domain' => 'other.cloudonix.net', '_organization_id' => $this->org->id]
            + $this->extensionPayload('evt-tenant', 'connected', '2026-10-11T10:01:00Z');

        // The middleware always makes these two agree, so it is skipped to tell the two sources apart.
        $this->withoutMiddleware(VerifyCloudonixSignature::class)
            ->postJson('/api/webhooks/cloudonix/session-update', $payload)
            ->assertOk();

        $this->assertSame(1, SessionUpdate::withoutGlobalScopes()->where('event_id', 'evt-tenant')->where('organization_id', $this->org->id)->count());
        $this->assertSame(0, SessionUpdate::withoutGlobalScopes()->where('organization_id', $other->id)->count());
    }

    private function assertNothingStored(Organization $other): void
    {
        $this->assertSame(0, SessionUpdate::withoutGlobalScopes()->count());
        $this->assertFalse(Cache::has("session:deleted:{$this->org->id}:session-tok"));
        $this->assertFalse(Cache::has("session:deleted:{$other->id}:session-tok"));
        $this->assertFalse(app(ExtensionPresenceTracker::class)->isBusy($other->id, '+1001'));
    }

    public function test_session_updates_before_any_deleted_are_processed(): void
    {
        $this->postJson('/api/webhooks/cloudonix/session-update', $this->extensionPayload('evt-a', 'ringing', '2026-10-11T10:00:01Z'), $this->auth())->assertOk();
        $this->postJson('/api/webhooks/cloudonix/session-update', $this->extensionPayload('evt-b', 'connected', '2026-10-11T10:00:05Z'), $this->auth())->assertOk();

        $this->assertSame(2, SessionUpdate::withoutGlobalScopes()->where('session_token', 'session-tok')->count());
    }

    public function test_call_status_happy_path_is_accepted(): void
    {
        $this->postJson('/api/webhooks/cloudonix/call-status', [
            'domain' => self::DOMAIN,
            'call_id' => 'cs-1',
            'status' => 'completed',
        ], $this->auth())
            ->assertOk()
            ->assertJson(['status' => 'accepted']);
    }

    public function test_call_status_bad_signature_is_rejected(): void
    {
        $this->postJson('/api/webhooks/cloudonix/call-status', [
            'domain' => self::DOMAIN,
            'call_id' => 'cs-1',
            'status' => 'completed',
        ], ['Authorization' => 'Bearer nope'])->assertUnauthorized();
    }

    public function test_call_status_duplicate_delivery_replays_the_first_response(): void
    {
        $payload = ['domain' => self::DOMAIN, 'call_id' => 'cs-2', 'status' => 'completed'];

        $first = $this->postJson('/api/webhooks/cloudonix/call-status', $payload, $this->auth());
        $second = $this->postJson('/api/webhooks/cloudonix/call-status', $payload, $this->auth());

        $this->assertSame($first->getContent(), $second->getContent());
    }

    public function test_recording_status_unknown_call_is_acknowledged(): void
    {
        $this->postJson('/api/webhooks/cloudonix/recording-status', [
            'CallSid' => 'no-such-call',
            'RecordingStatus' => 'completed',
            'RecordingUrl' => 'https://api.cloudonix.io/recordings/x.mp3',
        ])->assertOk();
    }

    public function test_recording_status_duplicate_delivery_is_replayed(): void
    {
        $payload = ['CallSid' => 'no-such-call-2', 'RecordingStatus' => 'completed', 'RecordingUrl' => 'https://api.cloudonix.io/recordings/y.mp3'];

        $first = $this->postJson('/api/webhooks/cloudonix/recording-status', $payload);
        $second = $this->postJson('/api/webhooks/cloudonix/recording-status', $payload);

        $this->assertSame($first->getContent(), $second->getContent());
    }
}
