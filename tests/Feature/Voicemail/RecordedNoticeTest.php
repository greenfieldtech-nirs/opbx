<?php

declare(strict_types=1);

namespace Tests\Feature\Voicemail;

use App\Enums\ExtensionType;
use App\Enums\VoicemailStatus;
use App\Jobs\DownloadVoicemailJob;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\User;
use App\Models\VoicemailMessage;
use App\Services\Voicemail\VoicemailCallbackUrl;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use SimpleXMLElement;
use Tests\TestCase;

/**
 * The recorded notice and the download it starts, through the webhook and a real queue worker.
 */
final class RecordedNoticeTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URL = 'https://opbx.example.com';

    private const CALLER = '+12025550100';

    private const ADDRESS = 'https://api.cloudonix.io/recordings/RE-private-marker';

    private const SID = 'RE-private-marker';

    private Organization $org;

    private CloudonixSettings $settings;

    private Extension $extension;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database']);
        Storage::fake('recordings');
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = $event->message.json_encode($event->context).($event->context['exception'] ?? '');
        });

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

    /** A missed call up to the beep; returns the Record URL. */
    private function missedCall(string $session = 'session-1', string $from = self::CALLER, array $voiceBody = []): string
    {
        $route = $this->postJson('/api/voice/route', $voiceBody + [
            'Domain' => 'voicemail.example.com',
            'From' => '1001',
            'To' => '1005',
            'Direction' => 'subscriber',
            'Session' => $session,
            'CallSid' => 'CA-'.$session,
        ], ['Authorization' => 'Bearer '.$this->settings->domain_requests_api_key])->assertOk();

        $action = (string) (new SimpleXMLElement($route->getContent()))->Dial['action'];

        $result = $this->postJson($this->path($action), [
            'Session' => $session,
            'CallSid' => 'CA-'.$session,
            'From' => $from,
            'DialCallStatus' => 'no-answer',
        ])->assertOk();

        return (string) (new SimpleXMLElement($result->getContent()))->Record['action'];
    }

    private function path(string $url): string
    {
        return substr($url, strlen(self::BASE_URL));
    }

    /** The notice as Cloudonix sends it: a JSON body, every field repeated in the query. */
    private function notice(string $url, array $changes = [], array $headers = []): TestResponse
    {
        $body = $this->noticeBody($changes);

        return $this->postJson($this->path($url).'&'.http_build_query($body), $body, $headers);
    }

    /** @return array<string, mixed> */
    private function noticeBody(array $changes = []): array
    {
        return array_filter($changes + [
            'AccountSid' => 'AC-1',
            'CallSid' => 'CA-session-1',
            'RecordingChannels' => '1',
            'RecordingDuration' => '10',
            'RecordingSid' => self::SID,
            'RecordingSource' => 'RecordVerb',
            'RecordingStartTime' => '2026-01-01T10:00:00Z',
            'RecordingStatus' => 'completed',
            'RecordingUrl' => self::ADDRESS,
            'Session' => 'session-1',
        ], fn (mixed $value): bool => $value !== null);
    }

    private function downloadJobs(): int
    {
        return DB::table('jobs')->where('payload', 'like', '%DownloadVoicemailJob%')->count();
    }

    /** Fakes the recording and the email provider; counts the emails in $emails. */
    private function fakeRecordingAndEmail(int &$emails, int $recordingStatus = 200): void
    {
        config([
            'services.transactional_email.provider' => 'mailgun',
            'services.transactional_email.providers.mailgun.enabled' => true,
            'services.transactional_email.providers.mailgun.domain' => 'mail.example.com',
            'services.transactional_email.providers.mailgun.secret' => 'test-secret',
        ]);
        Http::fake([
            'api.mailgun.net/*' => function () use (&$emails) {
                $emails++;

                return Http::response([]);
            },
            '*' => fn () => Http::response('audio', $recordingStatus),
        ]);
    }

    private function work(int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->artisan('queue:work', ['--once' => true, '--sleep' => 0])->run();
            $this->travel(11)->minutes();
        }
    }

    private function message(): VoicemailMessage
    {
        return VoicemailMessage::withoutGlobalScopes()->sole();
    }

    /** @return list<array<string, mixed>> what the extension's user sees */
    private function listed(): array
    {
        return $this->actingAs(User::withoutGlobalScopes()->findOrFail($this->extension->user_id), 'sanctum')
            ->getJson('/api/v1/voicemail-messages')->assertOk()->json('data');
    }

    private function files(): array
    {
        return Storage::disk('recordings')->allFiles();
    }

    private function path_(VoicemailMessage $message, string $extension = 'mp3'): string
    {
        return "{$this->org->id}/voicemail/{$message->id}.{$extension}";
    }

    private function assertNoSecretIn(string $text): void
    {
        $this->assertStringNotContainsString('RE-private-marker', $text);
        $this->assertStringNotContainsString(self::CALLER, $text);
    }

    private function queueRows(): string
    {
        return json_encode([DB::table('jobs')->get(), DB::table('failed_jobs')->get()]);
    }

    private function failStatements(string $startsWith): void
    {
        DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($startsWith): void {
            if (str_starts_with($query, $startsWith)) {
                throw new QueryException('mysql', $query, [self::ADDRESS, self::CALLER], new PDOException('gone'));
            }
        });
    }

    public function test_a_notice_stores_one_message_with_its_audio(): void
    {
        Http::fake(['*' => Http::response('silence', 200, ['Content-Type' => 'audio/mpeg'])]);
        $this->freezeSecond();
        $now = now();

        $this->notice($this->missedCall())->assertOk();
        $this->work();

        $message = $this->message();
        $this->assertSame(
            [$this->org->id, $this->extension->id, $this->extension->user_id, self::CALLER, 10, VoicemailStatus::AVAILABLE],
            [$message->organization_id, $message->extension_id, $message->left_for_user_id, $message->caller_number, $message->duration_seconds, $message->status],
        );
        $this->assertEquals($now, $message->created_at);
        $this->assertNull($message->source_url);
        $this->assertNull($message->heard_at);
        $this->assertSame([$this->path_($message), 'audio/mpeg'], [$message->storage_path, $message->mime_type]);
        $this->assertSame('silence', Storage::disk('recordings')->get($message->storage_path));
        $this->assertCount(1, $this->listed());
    }

    /** @return array<string, array{string, string, string}> */
    public static function contents(): array
    {
        return [
            'riff' => ['RIFF-audio', 'wav', 'audio/wav'],
            'anything else' => ['ID3-audio', 'mp3', 'audio/mpeg'],
        ];
    }

    #[DataProvider('contents')]
    public function test_the_type_comes_from_the_file_not_from_the_remote_header(string $body, string $extension, string $type): void
    {
        Http::fake(['*' => Http::response($body, 200, ['Content-Type' => 'text/html'])]);

        $this->notice($this->missedCall());
        $this->work();

        $message = $this->message();
        $this->assertSame([$this->path_($message, $extension), $type], [$message->storage_path, $message->mime_type]);
    }

    public function test_only_the_first_notice_counts(): void
    {
        Http::fake(['*' => Http::response('audio')]);
        $url = $this->missedCall();

        $this->notice($url);
        $this->notice($url, ['RecordingUrl' => 'https://api.cloudonix.io/recordings/other', 'RecordingDuration' => '99']);

        $this->assertSame([self::ADDRESS, 10], [$this->message()->source_url, $this->message()->duration_seconds]);
        $this->assertSame(1, DB::table('jobs')->count());
        $this->work();
        $this->notice($url);

        $this->assertSame(0, $this->downloadJobs());
        $this->assertSame(VoicemailStatus::AVAILABLE, $this->message()->status);
        Http::assertSentCount(1);
    }

    public function test_the_recording_of_a_notice_reaches_the_email_provider_as_an_attachment(): void
    {
        $emails = 0;
        $this->fakeRecordingAndEmail($emails);

        $this->notice($this->missedCall());
        $this->work(2);

        $user = User::withoutGlobalScopes()->findOrFail($this->extension->user_id);
        Http::assertSent(function ($request) use ($user): bool {
            if (! str_contains($request->url(), 'api.mailgun.net')) {
                return false;
            }
            $parts = array_column($request->data(), 'contents', 'name');

            return $parts['to'] === $user->email && (string) $parts['attachment'] === 'audio';
        });
        $this->assertSame(1, $emails);
    }

    public function test_a_repeated_notice_gives_one_email(): void
    {
        $emails = 0;
        $this->fakeRecordingAndEmail($emails);
        $url = $this->missedCall();

        $this->notice($url);
        $this->notice($url);
        $this->work();
        $this->notice($url);
        $this->work(3);

        $this->assertSame(1, $emails);
    }

    public function test_every_download_attempt_failed_gives_one_email(): void
    {
        $emails = 0;
        $this->fakeRecordingAndEmail($emails, 500);

        $this->notice($this->missedCall());
        $this->work(2);
        $this->assertSame(0, $emails);
        $this->work(3);

        $this->assertSame(VoicemailStatus::UNAVAILABLE, $this->message()->status);
        $this->assertSame(1, $emails);
    }

    public function test_a_run_again_on_a_settled_message_only_repeats_the_email(): void
    {
        $emails = 0;
        $this->fakeRecordingAndEmail($emails);
        $this->notice($this->missedCall());
        $this->work();
        DB::table('jobs')->delete();

        DownloadVoicemailJob::dispatch($this->message()->id);
        $this->work(2);

        $this->assertSame(1, $emails);
        Http::assertSentCount(2);
    }

    public function test_a_retry_that_works_logs_no_error(): void
    {
        $attempts = 0;
        Http::fake(['*' => function () use (&$attempts) {
            return ++$attempts === 1 ? Http::response('', 500) : Http::response('audio');
        }]);
        $errors = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$errors): void {
            if ($event->level === 'error') {
                $errors[] = $event->message;
            }
        });

        $this->notice($this->missedCall());
        $this->work(2);

        $this->assertSame(VoicemailStatus::AVAILABLE, $this->message()->status);
        $this->assertSame([], $errors);
    }

    public function test_an_extension_deleted_before_a_retry_takes_the_stored_file_with_it(): void
    {
        Http::fake(['*' => fn () => Http::response('audio')]);
        $this->notice($this->missedCall());
        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_contains($query, '`mime_type` = ?')) {
                throw new QueryException('mysql', $query, [], new PDOException('gone'));
            }
        });
        $this->work();
        $this->assertCount(1, $this->files());
        $this->extension->delete();

        $this->work();

        $this->assertSame([], $this->files());
        $this->assertNull($this->message()->storage_path);
    }

    public function test_an_empty_answer_leaves_a_message_another_run_stored(): void
    {
        Http::fake(['*' => function () {
            $message = $this->message();
            Storage::disk('recordings')->put($this->path_($message), 'audio');
            $message->update(['status' => VoicemailStatus::AVAILABLE, 'storage_path' => $this->path_($message)]);

            return Http::response('');
        }]);

        $this->notice($this->missedCall());
        $this->work();

        $this->assertSame([$this->path_($this->message())], $this->files());
    }

    public function test_a_form_body_is_accepted_too(): void
    {
        $url = $this->missedCall();

        $this->post($this->path($url), $this->noticeBody())->assertOk();

        $this->assertSame(VoicemailStatus::PENDING, $this->message()->status);
    }

    public function test_a_record_action_changes_nothing_before_or_after_the_notice(): void
    {
        Http::fake(['*' => Http::response('audio')]);
        $url = $this->missedCall();
        $action = ['RecordingStatus' => null];

        $this->assertStringContainsString('<Hangup', $this->notice($url, $action)->assertOk()->getContent());
        $this->assertSame([VoicemailStatus::RECORDING, null], [$this->message()->status, $this->message()->source_url]);
        $this->assertSame([], $this->listed());

        $this->notice($url);
        $this->work();
        $stored = $this->message()->getRawOriginal();
        $this->notice($url, $action + ['RecordingUrl' => 'https://api.cloudonix.io/recordings/other']);

        $this->assertSame($stored, $this->message()->getRawOriginal());
        $this->assertSame(0, $this->downloadJobs());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function noticesWithoutARecording(): array
    {
        return [
            'empty address' => [['RecordingUrl' => '']],
            'no address' => [['RecordingUrl' => null]],
            'array address' => [['RecordingUrl' => [self::ADDRESS]]],
            'longer than the column' => [['RecordingUrl' => 'https://api.cloudonix.io/'.str_repeat('a', 65535)]],
            'absent' => [['RecordingStatus' => 'absent']],
            'failed' => [['RecordingStatus' => 'failed']],
            'length 0' => [['RecordingDuration' => '0']],
            'no length' => [['RecordingDuration' => null]],
        ];
    }

    #[DataProvider('noticesWithoutARecording')]
    public function test_a_notice_without_a_recording_lists_nothing(array $changes): void
    {
        $url = $this->missedCall();
        $body = array_filter($changes + [
            'RecordingStatus' => 'completed',
            'RecordingUrl' => self::ADDRESS,
            'RecordingDuration' => '10',
        ], fn (mixed $value): bool => $value !== null);

        // Without the query copies: the long address would not fit in a request line.
        $this->postJson($this->path($url), $body)->assertOk();

        $this->assertSame(VoicemailStatus::RECORDING, $this->message()->status);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame([], $this->listed());
    }

    public function test_fields_in_the_query_only_are_not_a_notice(): void
    {
        $url = $this->missedCall();

        $this->post($this->path($url).'&'.http_build_query([
            'RecordingStatus' => 'completed', 'RecordingUrl' => self::ADDRESS, 'RecordingDuration' => '10',
        ]))->assertOk();

        $this->assertSame(VoicemailStatus::RECORDING, $this->message()->status);
    }

    /** @return array<string, array{callable(string): string}> */
    public static function badSignatures(): array
    {
        return [
            'altered' => [fn (string $url) => preg_replace('/sig=[^&]+/', 'sig=deadbeef', $url)],
            'missing' => [fn (string $url) => preg_replace('/\?.*/', '?x=1', $url)],
            'array' => [fn (string $url) => str_replace('sd=', 'sd[]=', $url)],
        ];
    }

    #[DataProvider('badSignatures')]
    public function test_a_bad_signature_stores_nothing(callable $tamper): void
    {
        $this->notice($tamper($this->missedCall()))->assertOk();

        $this->assertSame(VoicemailStatus::RECORDING, $this->message()->status);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_an_expired_or_wrong_purpose_signature_stores_nothing(): void
    {
        $url = $this->missedCall();
        $dialResult = app(VoicemailCallbackUrl::class)->dialResult($this->extension, 'session-1');

        $this->notice(str_replace('voicemail-dial-result', 'voicemail-recorded', $dialResult))->assertOk();
        $this->travel(25)->hours();
        $this->notice($url)->assertOk();

        $this->assertSame(VoicemailStatus::RECORDING, $this->message()->status);
    }

    public function test_a_wrong_key_is_refused(): void
    {
        $this->notice($this->missedCall(), [], ['Authorization' => 'Bearer wrong'])->assertStatus(401);

        $this->assertSame(VoicemailStatus::RECORDING, $this->message()->status);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_the_right_key_is_accepted(): void
    {
        $url = $this->missedCall();

        $this->notice($url, [], ['Authorization' => 'Bearer '.$this->settings->domain_requests_api_key])->assertOk();

        $this->assertSame(VoicemailStatus::PENDING, $this->message()->status);
    }

    /** @return array<string, array{bool}> */
    public static function requireAuth(): array
    {
        return ['off' => [false], 'on' => [true]];
    }

    #[DataProvider('requireAuth')]
    public function test_a_notice_without_a_key_is_accepted(bool $required): void
    {
        config(['cloudonix.webhooks.require_auth' => $required]);

        $this->notice($this->missedCall())->assertOk();

        $this->assertSame(VoicemailStatus::PENDING, $this->message()->status);
    }

    public function test_no_notice_leaves_nothing_in_the_list(): void
    {
        $this->missedCall();

        $this->assertSame([], $this->listed());
    }

    public function test_two_callers_get_two_messages(): void
    {
        // A closure: one faked response cannot be read twice.
        Http::fake(['*' => fn () => Http::response('audio')]);
        $first = $this->missedCall('session-1');
        $second = $this->missedCall('session-2', '+12025550101');

        $this->notice($second);
        $this->notice($first);
        $this->work(2);

        $this->assertCount(2, $this->listed());
        $this->assertCount(2, $this->files());
    }

    public function test_a_failed_first_download_is_tried_again(): void
    {
        $attempts = 0;
        Http::fake(['*' => function () use (&$attempts) {
            return ++$attempts === 1 ? Http::response('', 500) : Http::response('audio');
        }]);

        $this->notice($this->missedCall());
        $this->work();
        $this->assertSame([VoicemailStatus::PENDING, self::ADDRESS], [$this->message()->status, $this->message()->source_url]);
        $this->work();

        $this->assertSame(VoicemailStatus::AVAILABLE, $this->message()->status);
        $this->assertNull($this->message()->source_url);
    }

    public function test_after_the_last_attempt_the_message_is_unavailable_and_nothing_secret_is_kept(): void
    {
        Http::fake(['*' => Http::failedConnection('could not connect to '.self::ADDRESS)]);

        $this->notice($this->missedCall());
        $this->assertNoSecretIn($this->queueRows());
        $this->work(3);

        $this->assertSame([VoicemailStatus::UNAVAILABLE, null], [$this->message()->status, $this->message()->source_url]);
        $this->assertCount(1, $this->listed());
        $this->assertSame([], $this->files());
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertNoSecretIn($this->queueRows());
        $this->assertNoSecretIn(implode("\n", $this->logged));
        $this->assertStringContainsString('recording unavailable', implode("\n", $this->logged));
    }

    public function test_a_refused_address_is_unavailable_at_once(): void
    {
        Http::fake();

        $this->notice($this->missedCall(), ['RecordingUrl' => 'https://example.com/r/1']);
        $this->work();

        $this->assertSame([VoicemailStatus::UNAVAILABLE, null], [$this->message()->status, $this->message()->source_url]);
        $this->assertSame(0, $this->downloadJobs() + DB::table('failed_jobs')->count());
        Http::assertNothingSent();
    }

    public function test_an_empty_recording_leaves_no_message(): void
    {
        Http::fake(['*' => Http::response('')]);

        $this->notice($this->missedCall());
        $this->work();

        $this->assertSame(0, VoicemailMessage::withoutGlobalScopes()->withTrashed()->count());
        $this->assertSame([], $this->files());
    }

    public function test_an_empty_answer_after_a_failed_save_removes_the_file_first_stored(): void
    {
        $attempts = 0;
        Http::fake(['*' => function () use (&$attempts) {
            return Http::response(++$attempts === 1 ? 'audio' : '');
        }]);
        $this->notice($this->missedCall());
        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_contains($query, '`mime_type` = ?')) {
                throw new QueryException('mysql', $query, [], new PDOException('failed'));
            }
        });

        $this->work(2);

        $this->assertSame([], $this->files());
        $this->assertSame(0, VoicemailMessage::withoutGlobalScopes()->withTrashed()->count());
    }

    public function test_a_write_the_disk_refuses_never_makes_the_message_available(): void
    {
        Http::fake(['*' => fn () => Http::response('audio')]);
        $disk = $this->createStub(FilesystemAdapter::class);
        $disk->method('put')->willReturn(false);
        $disk->method('delete')->willReturn(true);
        Storage::set('recordings', $disk);

        $this->notice($this->missedCall());
        $this->work(3);

        $this->assertSame([VoicemailStatus::UNAVAILABLE, null], [$this->message()->status, $this->message()->storage_path]);
    }

    public function test_an_extension_deleted_during_the_recording_leaves_nothing(): void
    {
        Http::fake();
        $url = $this->missedCall();
        $this->extension->delete();

        $this->notice($url)->assertOk();

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertNull($this->message()->source_url);
        Http::assertNothingSent();
        $lines = array_values(array_filter($this->logged, fn (string $line): bool => str_contains($line, 'recording notice ignored')));
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('"voicemail_message_id":'.$this->message()->id, $lines[0]);
        $this->assertNoSecretIn($lines[0]);
    }

    public function test_an_extension_deleted_before_the_download_starts_downloads_nothing(): void
    {
        Http::fake();
        $this->notice($this->missedCall());
        $this->extension->delete();

        $this->work();

        $this->assertNull($this->message()->source_url);
        Http::assertNothingSent();
    }

    public function test_an_extension_deleted_during_the_download_leaves_nothing_in_storage(): void
    {
        Http::fake(['*' => function () {
            $this->extension->delete();

            return Http::response('audio');
        }]);

        $this->notice($this->missedCall());
        $this->work();

        $this->assertSame([], $this->files());
        $this->assertSame([null, null], [$this->message()->source_url, $this->message()->storage_path]);
    }

    public function test_a_file_that_cannot_be_removed_stays_named_on_the_deleted_message(): void
    {
        Http::fake(['*' => function () {
            VoicemailMessage::withoutGlobalScopes()->sole()->delete();

            return Http::response('audio');
        }]);
        $disk = $this->createStub(FilesystemAdapter::class);
        $disk->method('put')->willReturn(true);
        $disk->method('delete')->willReturn(false);
        Storage::set('recordings', $disk);

        $this->notice($this->missedCall());
        $this->work();

        $message = VoicemailMessage::withoutGlobalScopes()->withTrashed()->sole();
        $this->assertSame([$this->path_($message), null], [$message->storage_path, $message->source_url]);
    }

    public function test_a_message_row_removed_during_the_download_takes_its_file_with_it(): void
    {
        Http::fake(['*' => function () {
            VoicemailMessage::withoutGlobalScopes()->sole()->forceDelete();

            return Http::response('audio');
        }]);

        $this->notice($this->missedCall());
        $this->work();

        $this->assertSame([], $this->files());
    }

    public function test_a_file_stored_before_a_save_that_keeps_failing_is_removed(): void
    {
        Http::fake(['*' => fn () => Http::response('audio')]);
        $this->notice($this->missedCall());
        // Every save that names the file fails; the last resort save of failed() does not.
        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_contains($query, '`mime_type` = ?')) {
                throw new QueryException('mysql', $query, [self::ADDRESS], new PDOException('gone'));
            }
        });

        $this->work(3);

        $this->assertSame([], $this->files());
        $this->assertSame([VoicemailStatus::UNAVAILABLE, null], [$this->message()->status, $this->message()->storage_path]);
        $this->assertNoSecretIn($this->queueRows());
        $this->assertNoSecretIn(implode("\n", $this->logged));
        $this->assertStringContainsString('not saved: '.QueryException::class, implode("\n", $this->logged));
    }

    public function test_audio_that_cannot_be_removed_stays_named_on_the_unavailable_message(): void
    {
        Http::fake(['*' => fn () => Http::response('audio')]);
        $disk = $this->createStub(FilesystemAdapter::class);
        $disk->method('put')->willReturn(true);
        $disk->method('delete')->willReturn(false);
        Storage::set('recordings', $disk);
        $this->notice($this->missedCall());
        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_contains($query, '`mime_type` = ?')) {
                throw new QueryException('mysql', $query, [], new PDOException('gone'));
            }
        });

        $this->work(3);

        $message = $this->message();
        $this->assertSame([VoicemailStatus::UNAVAILABLE, $this->path_($message)], [$message->status, $message->storage_path]);
    }

    public function test_an_empty_recording_whose_audio_cannot_be_removed_is_hidden_and_kept_for_the_cleanup(): void
    {
        Http::fake(['*' => Http::response('')]);
        $disk = $this->createStub(FilesystemAdapter::class);
        $disk->method('delete')->willReturn(false);
        Storage::set('recordings', $disk);

        $this->notice($this->missedCall());
        $this->work();

        $message = VoicemailMessage::withoutGlobalScopes()->withTrashed()->sole();
        $this->assertTrue($message->trashed());
        $this->assertSame([$this->path_($message), null], [$message->storage_path, $message->source_url]);
        $this->assertSame([], $this->listed());
    }

    public function test_a_database_error_on_the_notice_keeps_the_address_out_of_the_log(): void
    {
        $url = $this->missedCall();
        $this->failStatements('update `voicemail_messages`');

        // Voice routes answer an error with a document Cloudonix can play.
        $this->notice($url)->assertOk();

        $this->assertNoSecretIn(implode("\n", $this->logged));
        $this->assertStringContainsString('not saved: '.QueryException::class, implode("\n", $this->logged));
    }

    public function test_over_one_call_no_log_line_or_queue_row_holds_a_secret(): void
    {
        Http::fake(['*' => Http::response('audio')]);
        $url = $this->missedCall(voiceBody: ['SessionData' => [
            'raw-recordings' => [self::ADDRESS],
            'app-call-data' => ['from' => self::CALLER, 'list' => [['token' => self::SID]]],
        ]]);
        $this->missedCall('session-2', voiceBody: ['SessionData' => ['raw-recordings' => self::ADDRESS, 'app-call-data' => self::SID]]);
        $this->missedCall('session-3', voiceBody: ['SessionData' => json_encode(['raw-recordings' => [self::ADDRESS]])]);

        $this->notice($url, ['SessionData' => json_encode(['id' => self::SID])]);
        $queued = $this->queueRows();
        $this->work();

        $this->assertNoSecretIn($queued.$this->queueRows());
        $this->assertStringContainsString('Voice app request received', implode("\n", $this->logged));
        $this->assertNoSecretIn(implode("\n", $this->logged));
    }
}
