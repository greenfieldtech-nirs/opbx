<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use App\Models\AutoDialerCallSession;
use App\Models\AutoDialerCampaign;
use App\Models\AutoDialerDestination;
use App\Models\CallDetailRecord;
use App\Models\CallLog;
use App\Models\CallNotificationsSettings;
use App\Models\CallTrackingCampaign;
use App\Models\CallTrackingNumber;
use App\Models\CallTrackingSession;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
use App\Models\Organization;
use App\Models\SessionUpdate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Throwable;

/** T-114b: error paths, other body encodings, stored copies and odd payload shapes. */
class CallDataRedactionPathsTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'call-data-paths-requests-api-key-1234567890';

    private const DOMAIN = 'call-data-paths.example.com';

    private const TOKEN = 'paths-session-token';

    private const CALLER = '+12025550143';

    private const CALLED = '+12025550102';

    private const DROPPED = [
        'raw-recordings' => ['2026/12/26/dropped-recording-id-0001'],
        'recordings' => ['dropped-recording-id-0001'],
        'app-call-data' => ['cxml' => 'dropped-cxml', 'recordingStatusCallback' => 'https://example.com/dropped-callback'],
    ];

    private Organization $organization;

    private string $log = '';

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        $this->organization = Organization::factory()->create();

        CloudonixSettings::factory()->create([
            'organization_id' => $this->organization->id,
            'domain_name' => self::DOMAIN,
            'domain_requests_api_key' => self::API_KEY,
        ]);

        Event::listen(MessageLogged::class, function (MessageLogged $entry): void {
            $exception = $entry->context['exception'] ?? null;
            $this->log .= $entry->message.' '.json_encode($entry->context, JSON_UNESCAPED_SLASHES)
                .($exception instanceof Throwable ? ' '.$exception : '')."\n";
        });
    }

    private function cdrPayload(array $extra = []): array
    {
        return $extra + [
            'domain' => self::DOMAIN,
            'timestamp' => time(),
            'from' => self::CALLER,
            'to' => self::CALLED,
            'disposition' => 'ANSWER',
            'duration' => 30,
            'billsec' => 25,
            'call_id' => 'paths-call',
            'session' => ['id' => 5151, 'token' => self::TOKEN, 'domainId' => 7, 'profile' => self::DROPPED + ['custom' => 'kept']],
        ];
    }

    private function sessionPayload(array $extra = []): array
    {
        return $extra + [
            'domain' => self::DOMAIN,
            'id' => 5151,
            'token' => self::TOKEN,
            'eventId' => 'paths-event',
            'domainId' => 7,
            'subscriberId' => 8,
            'callerId' => self::CALLER,
            'destination' => self::CALLED,
            'direction' => 'incoming',
            'status' => 'ringing',
            'action' => 'updated',
            'reason' => 'progress',
            'createdAt' => '2026-12-26T10:00:00Z',
            'modifiedAt' => '2026-12-26T10:00:01Z',
            'profile' => self::DROPPED + ['custom' => 'kept'],
        ];
    }

    private function send(string $route, array $payload, string $key = self::API_KEY, string $query = ''): TestResponse
    {
        return $this->postJson("/api/webhooks/cloudonix/{$route}{$query}", $payload, ['Authorization' => 'Bearer '.$key]);
    }

    private function cdr(): CallDetailRecord
    {
        return CallDetailRecord::withoutGlobalScopes()->sole();
    }

    private function assertClean(string $text): void
    {
        foreach (['raw-recordings', 'app-call-data', 'dropped-'] as $needle) {
            $this->assertStringNotContainsString($needle, $text);
        }
    }

    private function assertNoCallerInLog(): void
    {
        $lines = array_filter(explode("\n", $this->log), fn (string $line): bool => str_contains($line, ltrim(self::CALLER, '+')));
        $this->assertSame([], array_values($lines));
    }

    public function test_every_stored_copy_of_a_tracked_dialer_call_is_without_recording_details(): void
    {
        $organizationId = $this->organization->id;
        $did = DidNumber::factory()->create(['organization_id' => $organizationId, 'phone_number' => self::CALLED]);
        $trackingCampaign = CallTrackingCampaign::factory()->create(['organization_id' => $organizationId, 'status' => 'active']);
        CallTrackingNumber::factory()->create([
            'organization_id' => $organizationId,
            'call_tracking_campaign_id' => $trackingCampaign->id,
            'did_number_id' => $did->id,
            'status' => 'active',
        ]);
        $campaign = AutoDialerCampaign::factory()->create(['organization_id' => $organizationId]);
        AutoDialerCallSession::factory()->create([
            'organization_id' => $organizationId,
            'campaign_id' => $campaign->id,
            'destination_id' => AutoDialerDestination::factory()->create(['organization_id' => $organizationId])->id,
            'session_token' => self::TOKEN,
            'amd_result' => 'human',
        ]);
        CallNotificationsSettings::factory()->create(['organization_id' => $organizationId]);
        $callLog = CallLog::factory()->create(['organization_id' => $organizationId, 'call_id' => 'paths-call']);

        $this->send('cdr', $this->cdrPayload())->assertOk();

        $cdr = $this->cdr();
        $tracked = CallTrackingSession::withoutGlobalScopes()->sole();
        $this->assertSame('human', $cdr->raw_cdr['session']['profile']['amd']['result']);
        $this->assertSame('kept', $cdr->raw_cdr['session']['profile']['custom']);
        $this->assertClean(json_encode([
            $cdr->raw_cdr,
            $tracked->raw_cdr,
            $callLog->refresh()->cloudonix_cdr,
            SessionUpdate::withoutGlobalScopes()->sole()->profile,
        ]));
        $this->assertClean($this->log);
        $this->assertNoCallerInLog();
    }

    public static function routes(): array
    {
        return ['call record' => ['cdr'], 'session update' => ['session-update']];
    }

    #[DataProvider('routes')]
    public function test_rejected_payload_leaves_no_recording_details(string $route): void
    {
        $payload = $route === 'cdr'
            ? $this->cdrPayload(['duration' => 'not-a-number'])
            : $this->sessionPayload(['id' => 'not-a-number']);

        $response = $this->send($route, $payload)->assertStatus(422);

        $this->assertClean($response->getContent().$this->log);
        $this->assertDatabaseCount('call_detail_records', 0);
        $this->assertDatabaseCount('session_updates', 0);
    }

    #[DataProvider('routes')]
    public function test_unauthenticated_payload_leaves_no_recording_details(string $route): void
    {
        $payload = $route === 'cdr' ? $this->cdrPayload() : $this->sessionPayload();

        $response = $this->send($route, $payload, 'wrong-key')->assertStatus(401);

        $this->assertClean($response->getContent().$this->log);
    }

    #[DataProvider('routes')]
    public function test_database_error_leaves_no_recording_details_or_caller_in_the_log(string $route): void
    {
        // Too large for the column, so the real insert fails.
        $payload = $route === 'cdr'
            ? $this->cdrPayload(['duration' => 99999999999])
            : $this->sessionPayload(['timeLimit' => 99999999999]);

        $response = $this->send($route, $payload)->assertStatus(500);

        $this->assertStringContainsString('processing failed', $this->log);
        $this->assertClean($response->getContent().$this->log);
        $this->assertNoCallerInLog();
    }

    public function test_failed_status_update_after_a_stored_call_record_keeps_the_log_clean(): void
    {
        // The call record insert succeeds; only the session update made from it fails.
        $payload = $this->cdrPayload();
        $payload['session']['timeLimit'] = 99999999999;

        $this->send('cdr', $payload)->assertOk();

        $this->assertStringContainsString('Failed to create session update from CDR', $this->log);
        $this->assertClean($this->log);
        $this->assertNoCallerInLog();
    }

    #[DataProvider('routes')]
    public function test_form_encoded_payload_is_stored_without_recording_details(string $route): void
    {
        $payload = $route === 'cdr' ? $this->cdrPayload() : $this->sessionPayload();

        $this->post("/api/webhooks/cloudonix/{$route}", $payload, [
            'Authorization' => 'Bearer '.self::API_KEY,
            'Accept' => 'application/json',
        ])->assertOk();

        $stored = json_encode([
            CallDetailRecord::withoutGlobalScopes()->get()->pluck('raw_cdr'),
            SessionUpdate::withoutGlobalScopes()->get()->pluck('profile'),
        ]);
        $this->assertStringContainsString('kept', $stored);
        $this->assertClean($stored.$this->log);
    }

    #[DataProvider('routes')]
    public function test_profile_sent_in_the_query_string_is_stored_without_recording_details(string $route): void
    {
        $payload = $route === 'cdr' ? $this->cdrPayload() : $this->sessionPayload();
        $key = $route === 'cdr' ? 'session' : 'profile';
        $query = '?'.http_build_query([$key => $payload[$key]]);
        unset($payload[$key]);

        $this->send($route, $payload, self::API_KEY, $query)->assertOk();

        $stored = json_encode([
            CallDetailRecord::withoutGlobalScopes()->get()->pluck('raw_cdr'),
            SessionUpdate::withoutGlobalScopes()->get()->pluck('profile'),
        ]);
        $this->assertStringContainsString('kept', $stored);
        $this->assertClean($stored.$this->log);
    }

    public function test_other_profile_fields_keep_their_values_and_types(): void
    {
        $kept = [
            'amd' => ['result' => 'voicemail', 'confidence' => 0.25, 'timestamp' => null],
            'count' => 0,
            'digits-as-text' => '007',
            'empty' => [],
            'flag' => false,
            'list' => [3, '3', null],
            'nested' => ['raw-recordings' => 'same name one level down is another field'],
        ];
        $session = ['id' => 5151, 'token' => self::TOKEN, 'domainId' => 7, 'profile' => self::DROPPED + $kept];

        $this->send('cdr', $this->cdrPayload(['session' => $session]))->assertOk();

        $stored = $this->cdr()->raw_cdr['session'];
        // MySQL reorders object keys, so compare after sorting.
        $expected = ['profile' => $kept] + $session;
        $this->sortKeys($expected);
        $this->sortKeys($stored);
        $this->assertSame($expected, $stored);
    }

    private function sortKeys(array &$value): void
    {
        ksort($value);
        foreach ($value as &$item) {
            if (is_array($item)) {
                $this->sortKeys($item);
            }
        }
    }

    public static function oddProfiles(): array
    {
        return [
            'null' => [null],
            'text' => ['plain text'],
            'number' => [7],
            'list' => [['first', 'second']],
            'empty' => [[]],
        ];
    }

    #[DataProvider('oddProfiles')]
    public function test_call_record_with_an_odd_profile_is_stored_as_sent(mixed $profile): void
    {
        $this->send('cdr', $this->cdrPayload(['session' => ['token' => self::TOKEN, 'profile' => $profile]]))->assertOk();

        $this->assertSame($profile, $this->cdr()->raw_cdr['session']['profile']);
    }

    public function test_call_record_session_shapes_are_accepted_or_rejected_as_before(): void
    {
        $this->send('cdr', $this->cdrPayload(['call_id' => 'paths-text', 'session' => 'text']))->assertStatus(422);
        $this->send('cdr', $this->cdrPayload(['call_id' => 'paths-null', 'session' => null]))->assertOk();
        $this->assertNull($this->cdr()->raw_cdr['session']);
        $this->send('cdr', $this->cdrPayload(['call_id' => 'paths-list', 'session' => ['a', 'b']]))->assertOk();
        $this->assertSame(['a', 'b'], CallDetailRecord::withoutGlobalScopes()->where('call_id', 'paths-list')->sole()->raw_cdr['session']);
    }

    public function test_session_update_profile_shapes_are_accepted_or_rejected_as_before(): void
    {
        $this->send('session-update', $this->sessionPayload(['eventId' => 'paths-text', 'profile' => 'text']))->assertStatus(422);

        foreach (['paths-null' => null, 'paths-only-dropped' => self::DROPPED, 'paths-list' => ['a', 'b']] as $event => $profile) {
            $this->send('session-update', $this->sessionPayload(['eventId' => $event, 'profile' => $profile]))->assertOk();
            $stored = SessionUpdate::withoutGlobalScopes()->where('event_id', $event)->sole();
            $this->assertSame($event === 'paths-list' ? ['a', 'b'] : [], $stored->profile);
        }
    }
}
