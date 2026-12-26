<?php

declare(strict_types=1);

namespace Tests\Feature\Voicemail;

use App\Enums\ExtensionType;
use App\Enums\UserStatus;
use App\Enums\VoicemailStatus;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\User;
use App\Models\VoicemailMessage;
use App\Services\Voicemail\VoicemailCallbackUrl;
use App\Services\VoiceRouting\CallTransferService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use SimpleXMLElement;
use Tests\TestCase;

/**
 * A missed call to an extension with voicemail on gets the greeting and the beep.
 */
final class MissedCallTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URL = 'https://opbx.example.com';

    private const CALLER = '+12025550100';

    private const SESSION = 'session-voicemail-1';

    private Organization $org;

    private CloudonixSettings $settings;

    private Extension $extension;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create(['status' => 'active']);
        $this->settings = CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id,
            'domain_name' => 'voicemail.example.com',
            'webhook_base_url' => self::BASE_URL,
        ]);
        $this->userExtension('1001');
        $this->extension = $this->userExtension('1005', ['voicemail_enabled' => true]);
    }

    private function userExtension(string $number, array $attributes = []): Extension
    {
        return Extension::factory()->create($attributes + [
            'organization_id' => $this->org->id,
            'user_id' => User::factory()->create(['organization_id' => $this->org->id])->id,
            'type' => ExtensionType::USER,
            'status' => 'active',
            'extension_number' => $number,
            'configuration' => [],
        ]);
    }

    private function routeCall(string $to = '1005', array $body = []): string
    {
        return (string) $this->postJson('/api/voice/route', $body + [
            'Domain' => 'voicemail.example.com',
            'From' => '1001',
            'To' => $to,
            'Direction' => 'subscriber',
            'Session' => self::SESSION,
            'CallSid' => 'CA-voicemail',
        ], ['Authorization' => 'Bearer '.$this->settings->domain_requests_api_key])->assertOk()->getContent();
    }

    private function actionUrl(): string
    {
        return (string) (new SimpleXMLElement($this->routeCall()))->Dial['action'];
    }

    private function dialResult(string $url, array $body = []): SimpleXMLElement
    {
        $response = $this->postJson(substr($url, strlen(self::BASE_URL)), $body + [
            'Session' => self::SESSION,
            'CallSid' => 'CA-voicemail',
            'From' => self::CALLER,
            'DialCallStatus' => 'no-answer',
            'DialMediaDuration' => 0,
        ])->assertOk();

        return new SimpleXMLElement($response->getContent());
    }

    /** @return array<int, string> */
    private function verbs(SimpleXMLElement $cxml): array
    {
        $verbs = [];
        foreach ($cxml->children() as $verb) {
            $verbs[] = $verb->getName();
        }

        return $verbs;
    }

    private function messages(): array
    {
        return VoicemailMessage::withoutGlobalScopes()->get()->all();
    }

    private function assertGreeted(SimpleXMLElement $cxml): void
    {
        $this->assertSame(['Say', 'Record', 'Hangup'], $this->verbs($cxml));
    }

    private function assertOnlyHangup(SimpleXMLElement $cxml): void
    {
        $this->assertSame(['Hangup'], $this->verbs($cxml));
        $this->assertSame([], $this->messages());
    }

    public function test_the_dial_of_a_voicemail_extension_reports_to_a_signed_action(): void
    {
        $cxml = new SimpleXMLElement($this->routeCall());

        $this->assertSame(['Dial', 'Pause', 'Hangup'], $this->verbs($cxml));
        $this->assertStringStartsWith(self::BASE_URL.'/api/callbacks/voice/voicemail-dial-result?', (string) $cxml->Dial['action']);
    }

    public function test_with_voicemail_off_the_cxml_is_exactly_as_before(): void
    {
        $this->userExtension('1006');

        $this->assertSame(
            "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<Response>\n  <Dial timeout=\"30\">\n    <Number>1006</Number>\n  </Dial>\n  <Hangup/>\n</Response>\n",
            $this->routeCall('1006'),
        );
    }

    public function test_a_missed_call_is_greeted_recorded_and_stored_once(): void
    {
        $cxml = $this->dialResult($this->actionUrl());

        $this->assertGreeted($cxml);
        $this->assertSame('The person you called is not available. Please leave a message after the beep.', (string) $cxml->Say);
        $this->assertSame('10', (string) $cxml->Record['timeout']);
        $this->assertSame('true', (string) $cxml->Record['playBeep']);
        $this->assertNull($cxml->Record['maxLength']);
        $this->assertStringStartsWith(self::BASE_URL.'/api/callbacks/voice/voicemail-recorded?', (string) $cxml->Record['action']);
        $this->assertSame((string) $cxml->Record['action'], (string) $cxml->Record['recordingStatusCallback']);

        [$message] = $this->messages();
        $this->assertCount(1, $this->messages());
        $this->assertSame(
            [$this->org->id, $this->extension->id, $this->extension->user_id, self::CALLER, self::SESSION, VoicemailStatus::RECORDING],
            [$message->organization_id, $message->extension_id, $message->left_for_user_id, $message->caller_number, $message->session_token, $message->status],
        );
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function missedResults(): array
    {
        return [
            'canceled' => [['DialCallStatus' => 'canceled']],
            'unregistered phone' => [['DialCallStatus' => 'failed']],
            'busy' => [['DialCallStatus' => 'busy']],
            'no answer' => [['DialCallStatus' => 'no-answer']],
            'unknown status' => [['DialCallStatus' => 'something-new']],
            'completed without media' => [['DialCallStatus' => 'completed']],
        ];
    }

    #[DataProvider('missedResults')]
    public function test_every_unanswered_result_goes_to_voicemail(array $result): void
    {
        $this->assertGreeted($this->dialResult($this->actionUrl(), $result));
        $this->assertCount(1, $this->messages());
    }

    public function test_an_answered_call_is_hung_up(): void
    {
        $this->assertOnlyHangup($this->dialResult($this->actionUrl(), ['DialCallStatus' => 'completed', 'DialMediaDuration' => 12]));
    }

    public function test_an_answered_status_without_media_duration_is_hung_up(): void
    {
        $this->assertOnlyHangup($this->dialResult($this->actionUrl(), ['DialCallStatus' => 'answered', 'DialMediaDuration' => null]));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function changesWhileRinging(): array
    {
        return [
            'voicemail switched off' => [['voicemail_enabled' => false]],
            'extension inactive' => [['status' => UserStatus::INACTIVE->value]],
            'no longer a user extension' => [['type' => ExtensionType::FORWARD->value]],
        ];
    }

    #[DataProvider('changesWhileRinging')]
    public function test_a_change_while_ringing_counts(array $change): void
    {
        $url = $this->actionUrl();
        // A query builder update fires no observer, so any cached copy stays stale.
        Extension::withoutGlobalScopes()->whereKey($this->extension->id)->toBase()->update($change);

        $this->assertOnlyHangup($this->dialResult($url));
    }

    public function test_an_extension_deleted_while_ringing_gets_no_message(): void
    {
        $url = $this->actionUrl();
        Extension::withoutGlobalScopes()->whereKey($this->extension->id)->toBase()->delete();

        $this->assertOnlyHangup($this->dialResult($url));
    }

    public function test_a_repeated_report_gets_the_same_answer_and_one_row(): void
    {
        $url = $this->actionUrl();
        // The signed expiry is part of the answer.
        $this->freezeTime();

        $first = $this->dialResult($url);
        $second = $this->dialResult($url);

        $this->assertGreeted($second);
        $this->assertCount(1, $this->messages());
        $this->assertSame((string) $first->Record['action'], (string) $second->Record['action']);
    }

    public function test_a_recording_row_without_a_user_is_claimed_when_a_user_is_assigned(): void
    {
        $this->extension->update(['user_id' => null]);
        $this->dialResult($this->actionUrl());
        $this->assertNull($this->messages()[0]->left_for_user_id);
        $next = User::factory()->create(['organization_id' => $this->org->id]);

        $this->extension->update(['user_id' => $next->id]);

        [$message] = $this->messages();
        $this->assertSame(VoicemailStatus::RECORDING, $message->status);
        $this->assertSame($next->id, $message->left_for_user_id);
    }

    public function test_the_user_at_the_time_of_the_report_gets_the_message(): void
    {
        $url = $this->actionUrl();
        $next = User::factory()->create(['organization_id' => $this->org->id]);
        Extension::withoutGlobalScopes()->whereKey($this->extension->id)->toBase()->update(['user_id' => $next->id]);

        $this->dialResult($url);

        $this->assertSame($next->id, $this->messages()[0]->left_for_user_id);
    }

    public function test_the_recorded_notice_logs_no_recording_fields(): void
    {
        $record = (string) $this->dialResult($this->actionUrl())->Record['action'];
        $payloads = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$payloads): void {
            if ($event->message === 'Voice app request received') {
                $payloads[] = $event->context['payload'];
            }
        });
        $log = $this->captureLog();
        $address = 'https://recordings.example.com/RE-private/message.mp3';
        $notice = ['RecordingUrl' => $address, 'RecordingSid' => 'RE-private'];

        $this->postJson(substr($record, strlen(self::BASE_URL)).'&'.http_build_query($notice), $notice + [
            'CallSid' => 'CA-voicemail',
            'SessionData' => [
                'raw-recordings' => [$address],
                'app-call-data' => ['callSid' => 'CA-nested', 'from' => self::CALLER, 'list' => [['token' => 'RE-private']]],
            ],
        ])->assertOk();

        $this->assertCount(1, $payloads);
        $this->assertSame('CA-voicemail', $payloads[0]['CallSid']);
        $this->assertSame(['***'], $payloads[0]['SessionData']['raw-recordings']);
        $this->assertSame(
            ['callSid' => '***', 'from' => '***', 'list' => [['token' => '***']]],
            $payloads[0]['SessionData']['app-call-data'],
        );
        $this->assertStringNotContainsString('recordings.example.com', str_replace('\/', '/', $log()));
        $this->assertStringNotContainsString('RE-private', $log());
    }

    public function test_the_signed_token_wins_over_the_body_token(): void
    {
        $url = $this->actionUrl();

        foreach (['other-1', 'other-2', 'other-3'] as $token) {
            $this->assertGreeted($this->dialResult($url, ['Session' => $token]));
        }

        $this->assertSame([self::SESSION], array_column($this->messages(), 'session_token'));
    }

    public function test_the_body_token_is_used_when_the_voice_request_had_none(): void
    {
        // /voice/route refuses a request without CallSid, so only a transferred leg can arrive with no token.
        $transfer = app(CallTransferService::class)->transferUrl($this->org->id, '1001', '1005');
        $url = (string) (new SimpleXMLElement((string) $this->post(substr($transfer, strlen(self::BASE_URL)))->getContent()))->Dial['action'];

        $this->assertGreeted($this->dialResult($url, ['Session' => 'from-body']));
        $this->assertSame('from-body', $this->messages()[0]->session_token);
    }

    public function test_a_token_of_another_extension_is_refused(): void
    {
        $this->assertGreeted($this->dialResult($this->actionUrl()));

        $other = $this->userExtension('1007', ['voicemail_enabled' => true]);
        $url = app(VoicemailCallbackUrl::class)->dialResult($other, self::SESSION);

        $this->assertSame(['Hangup'], $this->verbs($this->dialResult($url)));
        $this->assertCount(1, $this->messages());
    }

    public function test_a_deleted_message_is_not_recorded_again(): void
    {
        $url = $this->actionUrl();
        $this->dialResult($url);
        VoicemailMessage::withoutGlobalScopes()->firstOrFail()->delete();

        $this->assertSame(['Hangup'], $this->verbs($this->dialResult($url)));
        $this->assertSame(1, VoicemailMessage::withoutGlobalScopes()->withTrashed()->count());
    }

    public function test_an_overlong_token_is_hung_up_without_a_database_error(): void
    {
        $url = app(VoicemailCallbackUrl::class)->dialResult($this->extension, str_repeat('a', 192));

        $this->assertOnlyHangup($this->dialResult($url));
    }

    public function test_a_request_without_any_token_is_hung_up(): void
    {
        $url = app(VoicemailCallbackUrl::class)->dialResult($this->extension, null);

        $this->assertOnlyHangup($this->dialResult($url, ['Session' => null, 'CallSid' => null]));
    }

    /** @return array<string, array{mixed}> */
    public static function unstorableCallers(): array
    {
        return [
            'hidden' => ['anonymous'],
            'missing' => [null],
            'markup' => ['<b>+12025550100</b>'],
            'web address' => ['https://example.com'],
            'longer than the column' => ['+'.str_repeat('1', 40)],
            'array' => [['+12025550100']],
        ];
    }

    #[DataProvider('unstorableCallers')]
    public function test_a_caller_that_is_not_a_number_is_stored_as_null(mixed $from): void
    {
        $this->assertGreeted($this->dialResult($this->actionUrl(), ['From' => $from]));
        $this->assertNull($this->messages()[0]->caller_number);
    }

    public function test_no_line_break_reaches_the_row(): void
    {
        $this->dialResult($this->actionUrl(), ['From' => self::CALLER."\n"]);

        $this->assertSame(self::CALLER, $this->messages()[0]->caller_number);
    }

    public function test_call_recording_settings_do_not_change_voicemail(): void
    {
        $this->settings->update(['call_recording_mode' => 'disabled']);

        $this->assertGreeted($this->dialResult($this->actionUrl()));
    }

    public function test_a_forwarded_extension_gets_no_voicemail(): void
    {
        $this->extension->update(['configuration' => ['forward_to' => '1001']]);

        $this->assertStringNotContainsString('voicemail-', $this->routeCall());
    }

    public function test_a_forward_the_rules_refuse_keeps_voicemail(): void
    {
        $this->extension->update(['configuration' => ['forward_to' => '+12025550199']]);

        $this->assertStringContainsString('voicemail-dial-result', $this->routeCall());
    }

    public function test_a_transferred_call_nobody_answers_goes_to_voicemail(): void
    {
        $transfer = app(CallTransferService::class)->transferUrl($this->org->id, '1001', '1005');

        $cxml = new SimpleXMLElement((string) $this->post(substr($transfer, strlen(self::BASE_URL)), ['Session' => self::SESSION])->getContent());

        $this->assertSame(['Dial', 'Pause', 'Hangup'], $this->verbs($cxml));
        $this->assertGreeted($this->dialResult((string) $cxml->Dial['action']));
    }

    /** @return array<string, array{callable(string): string}> */
    public static function tamperedUrls(): array
    {
        return [
            'bad signature' => [fn (string $url) => preg_replace('/sig=[^&]+/', 'sig=deadbeef', $url)],
            'altered payload' => [fn (string $url) => str_replace('sd=', 'sd=e30', $url)],
            'missing signature' => [fn (string $url) => preg_replace('/&sig=[^&]+/', '', $url)],
            'missing payload' => [fn (string $url) => preg_replace('/sd=[^&]+&/', '', $url)],
            'array payload' => [fn (string $url) => str_replace('sd=', 'sd[]=', $url)],
            'array signature' => [fn (string $url) => str_replace('sig=', 'sig[]=', $url)],
        ];
    }

    #[DataProvider('tamperedUrls')]
    public function test_a_tampered_url_stores_nothing(callable $tamper): void
    {
        $this->assertOnlyHangup($this->dialResult($tamper($this->actionUrl())));
    }

    public function test_an_expired_url_stores_nothing(): void
    {
        $url = $this->actionUrl();
        $this->travel(25)->hours();

        $this->assertOnlyHangup($this->dialResult($url));
    }

    public function test_the_recorded_url_is_not_accepted_as_a_dial_result(): void
    {
        $message = VoicemailMessage::factory()->recording()->make(['organization_id' => $this->org->id]);
        $message->id = $this->extension->id;
        $url = str_replace('voicemail-recorded', 'voicemail-dial-result', app(VoicemailCallbackUrl::class)->recorded($message));

        $this->assertOnlyHangup($this->dialResult($url));
    }

    public function test_a_transfer_url_is_not_accepted(): void
    {
        $url = app(CallTransferService::class)->transferUrl($this->org->id, '1001', '1005');

        $this->assertOnlyHangup($this->dialResult(str_replace('/voice/transfer?', '/voice/voicemail-dial-result?', $url)));
    }

    public function test_an_extension_of_another_organization_is_not_reached(): void
    {
        $foreign = clone $this->extension;
        $foreign->organization_id = Organization::factory()->create(['status' => 'active'])->id;
        CloudonixSettings::factory()->create(['organization_id' => $foreign->organization_id, 'webhook_base_url' => self::BASE_URL]);

        $this->assertOnlyHangup($this->dialResult(app(VoicemailCallbackUrl::class)->dialResult($foreign, self::SESSION)));
    }

    public function test_ids_in_the_body_are_ignored(): void
    {
        $other = $this->userExtension('1007', ['voicemail_enabled' => true]);

        $this->dialResult($this->actionUrl(), ['_organization_id' => 999999, 'organization_id' => 999999, 'extension_id' => $other->id]);

        $this->assertSame($this->extension->id, $this->messages()[0]->extension_id);
    }

    public function test_body_fields_repeated_in_the_query_still_verify(): void
    {
        $this->assertGreeted($this->dialResult($this->actionUrl().'&DialCallStatus=busy&From=x&Session=y'));
    }

    public function test_the_signature_is_read_from_the_query_only(): void
    {
        $url = $this->actionUrl();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $signed);

        $this->assertOnlyHangup($this->dialResult(strtok($url, '?'), $signed));
        $this->assertGreeted($this->dialResult($url, ['sd' => 'x', 'sig' => 'y']));
    }

    public function test_the_routes_accept_post_only(): void
    {
        $this->get('/api/callbacks/voice/voicemail-dial-result')->assertStatus(405);
        $this->get('/api/callbacks/voice/voicemail-recorded')->assertStatus(405);
    }

    public function test_the_recorded_route_only_hangs_up_for_now(): void
    {
        $record = (string) $this->dialResult($this->actionUrl())->Record['action'];

        $cxml = new SimpleXMLElement((string) $this->postJson(substr($record, strlen(self::BASE_URL)))->assertOk()->getContent());

        $this->assertSame(['Hangup'], $this->verbs($cxml));
        $this->assertSame(VoicemailStatus::RECORDING, $this->messages()[0]->status);
    }

    public function test_neither_the_number_nor_the_signature_is_logged(): void
    {
        $log = $this->captureLog();
        $url = $this->actionUrl();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $signed);

        $this->dialResult($url);

        $this->assertStringContainsString('voicemail-dial-result', $log());
        $this->assertStringNotContainsString(self::CALLER, $log());
        $this->assertStringNotContainsString($signed['sig'], $log());
        $this->assertStringNotContainsString($signed['sd'], $log());
    }

    public function test_a_database_error_leaves_no_number_in_the_log(): void
    {
        $url = $this->actionUrl();
        $log = $this->captureLog();
        VoicemailMessage::creating(fn () => throw new QueryException('mysql', 'insert ?', [self::CALLER], new PDOException('gone', 23000)));

        $cxml = $this->dialResult($url);

        $this->assertSame(['Say', 'Hangup'], $this->verbs($cxml));
        $this->assertSame([], $this->messages());
        $this->assertStringContainsString(QueryException::class.' (SQLSTATE 23000)', $log());
        $this->assertStringNotContainsString(self::CALLER, $log());
    }

    /** @return callable(): string everything logged so far, exception messages and traces included */
    private function captureLog(): callable
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.json_encode($event->context).($event->context['exception'] ?? '');
        });

        return function () use (&$logged): string {
            return implode("\n", $logged);
        };
    }
}
