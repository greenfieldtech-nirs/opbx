<?php

declare(strict_types=1);

namespace Tests\Feature\Voicemail;

use App\Enums\ExtensionType;
use App\Enums\UserStatus;
use App\Jobs\SendVoicemailEmailJob;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\User;
use App\Models\VoicemailMessage;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * The voicemail email, through the job, a real queue worker and the real email service; only the
 * provider's HTTP API is faked.
 */
final class VoicemailEmailTest extends TestCase
{
    use RefreshDatabase;

    private const CALLER = '+12025550100';

    private const AUDIO = 'private-audio-bytes';

    private const RECIPIENT = 'recipient@example.com';

    private Organization $org;

    private User $user;

    private Extension $extension;

    /** @var list<array<string, string>> the fields of each request to the provider */
    private array $sent = [];

    /** @var list<int> the statuses the provider answers with, then 200 */
    private array $answers = [];

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'queue.default' => 'database',
            'app.url' => 'https://opbx.example.com',
            'services.invitation.frontend_url' => 'https://opbx.example.com/',
            'services.transactional_email.provider' => 'mailgun',
            'services.transactional_email.providers.mailgun.enabled' => true,
            'services.transactional_email.providers.mailgun.domain' => 'mail.example.com',
            'services.transactional_email.providers.mailgun.secret' => 'test-secret',
        ]);
        Storage::fake('recordings');
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = $event->message.json_encode($event->context).($event->context['exception'] ?? '');
        });
        Http::fake(['api.mailgun.net/*' => function (Request $request) {
            $this->sent[] = $this->fields($request);
            $status = array_shift($this->answers) ?? 200;

            return Http::response(['message' => 'reply about '.self::CALLER], $status);
        }]);

        $this->org = Organization::factory()->create(['status' => 'active', 'timezone' => 'Asia/Tokyo']);
        $this->user = User::factory()->create(['organization_id' => $this->org->id, 'email' => self::RECIPIENT, 'name' => 'A "quoted", name']);
        $this->extension = Extension::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
            'type' => ExtensionType::USER,
            'extension_number' => '1005',
        ]);
    }

    /** @return array<string, string> */
    private function fields(Request $request): array
    {
        $fields = [];
        foreach ($request->data() as $part) {
            $fields[$part['name']] = (string) $part['contents'];
            if (isset($part['filename'])) {
                $fields['filename'] = $part['filename'];
            }
        }

        return $fields;
    }

    private function message(array $attributes = [], ?string $state = null): VoicemailMessage
    {
        $factory = VoicemailMessage::factory();
        $message = ($state === null ? $factory : $factory->{$state}())->create($attributes + [
            'organization_id' => $this->org->id,
            'extension_id' => $this->extension->id,
            'left_for_user_id' => $this->user->id,
            'duration_seconds' => 75,
            'created_at' => '2026-01-01 20:30:00',
        ]);
        if ($message->storage_path !== null) {
            Storage::disk('recordings')->put($message->storage_path, self::AUDIO);
        }
        SendVoicemailEmailJob::dispatch($message->id);

        return $message;
    }

    private function work(): void
    {
        $this->artisan('queue:work', ['--once' => true, '--sleep' => 0])->run();
    }

    private function fresh(VoicemailMessage $message): VoicemailMessage
    {
        return VoicemailMessage::withoutGlobalScopes()->withTrashed()->findOrFail($message->id);
    }

    /** Seconds until the queued job runs again; null when none is left. */
    private function delay(): ?int
    {
        $job = DB::table('jobs')->first();

        return $job === null ? null : $job->available_at - now()->getTimestamp();
    }

    private function logCount(string $needle): int
    {
        return count(array_filter($this->logged, fn (string $line): bool => str_contains($line, $needle)));
    }

    public function test_a_stored_message_is_emailed_to_its_user_with_the_audio(): void
    {
        $this->freezeSecond();
        $message = $this->message();

        $this->work();

        $this->assertCount(1, $this->sent);
        $mail = $this->sent[0];
        $this->assertSame(self::RECIPIENT, $mail['to']);
        $this->assertSame('New voicemail for extension 1005', $mail['subject']);
        foreach (['html', 'text'] as $part) {
            foreach ([
                'New voicemail for extension 1005',
                self::CALLER,
                'Received: 2026-01-02 05:30 Asia/Tokyo',
                'Length: 1m 15s',
                'The recording is attached.',
                'https://opbx.example.com/ui/voicemail?message='.$message->id,
                'You need to sign in to OPBX to use this link.',
                'The attached copy stays in your mailbox even after you delete the message in OPBX.',
            ] as $line) {
                $this->assertStringContainsString($line, $mail[$part]);
            }
        }
        $this->assertSame(self::AUDIO, $mail['attachment']);
        $this->assertSame('voicemail-1005-2026-01-02-0530.mp3', $mail['filename']);
        $this->assertSame(['no', 'no'], [$mail['o:tracking-opens'], $mail['o:tracking-clicks']]);
        $this->assertEquals(now(), $this->fresh($message)->email_settled_at);
        $this->assertSame(1, $this->fresh($message)->email_attempts);
        $log = implode("\n", $this->logged).DB::table('email_logs')->get()->toJson();
        foreach ([self::CALLER, self::AUDIO] as $secret) {
            $this->assertStringNotContainsString($secret, $log);
        }
    }

    public function test_a_job_run_twice_sends_one_email(): void
    {
        $message = $this->message();
        SendVoicemailEmailJob::dispatch($message->id);

        $this->work();
        $this->work();

        $this->assertCount(1, $this->sent);
    }

    public function test_an_unavailable_message_is_emailed_without_audio(): void
    {
        $this->message(['caller_number' => null], 'unavailable');

        $this->work();

        $this->assertArrayNotHasKey('attachment', $this->sent[0]);
        $this->assertStringContainsString('From: Unknown number', $this->sent[0]['text']);
        $this->assertStringContainsString('The recording is not available.', $this->sent[0]['html']);
        $this->assertStringNotContainsString('attached copy', $this->sent[0]['html']);
    }

    public function test_the_html_view_escapes_its_values(): void
    {
        $this->message(['caller_number' => '<b>x</b>']);

        $this->work();

        $this->assertStringNotContainsString('<b>x</b>', $this->sent[0]['html']);
    }

    public function test_a_refused_message_is_sent_once_more_without_audio(): void
    {
        $this->answers = [413];
        $message = $this->message();

        $this->work();

        $this->assertCount(2, $this->sent);
        $this->assertArrayNotHasKey('attachment', $this->sent[1]);
        $this->assertStringContainsString('The recording is not attached. Listen in OPBX.', $this->sent[1]['text']);
        $this->assertNotNull($this->fresh($message)->email_settled_at);
        $this->assertSame(1, $this->fresh($message)->email_attempts);
        $this->assertNull($this->delay());
    }

    public function test_a_server_error_is_retried_with_the_audio(): void
    {
        $this->freezeSecond();
        $this->answers = [500];
        $message = $this->message();

        $this->work();
        $this->assertNull($this->fresh($message)->email_settled_at);
        $this->travel(301)->seconds();
        $this->work();

        $this->assertCount(2, $this->sent);
        $this->assertSame(self::AUDIO, $this->sent[1]['attachment']);
        $this->assertNotNull($this->fresh($message)->email_settled_at);
    }

    /** @return array<string, array{int}> */
    public static function refusalsAboutUs(): array
    {
        return ['bad key' => [401], 'forbidden' => [403], 'provider rate limit' => [429]];
    }

    #[DataProvider('refusalsAboutUs')]
    public function test_a_refusal_about_the_sender_does_not_drop_the_audio(int $status): void
    {
        $this->answers = [$status];
        $this->message();

        $this->work();
        $this->assertCount(1, $this->sent);
        $this->travel(301)->seconds();
        $this->work();

        $this->assertSame(self::AUDIO, $this->sent[1]['attachment']);
    }

    public function test_three_server_errors_wait_five_minutes_and_an_hour_then_give_up(): void
    {
        $this->freezeSecond();
        $this->answers = [500, 500, 500];
        $message = $this->message();

        $this->work();
        $this->assertSame(300, $this->delay());
        $this->travel(301)->seconds();
        $this->work();
        $this->assertSame(3600, $this->delay());
        $this->travel(3601)->seconds();
        $this->work();

        $this->assertCount(3, $this->sent);
        $this->assertNull($this->delay());
        $this->assertNotNull($this->fresh($message)->email_settled_at);
        $this->assertSame(1, $this->logCount('email given up'));
        $this->assertStringNotContainsString(self::CALLER, implode("\n", $this->logged));
    }

    public function test_waiting_for_the_rate_limit_uses_up_no_attempt(): void
    {
        config(['services.transactional_email.providers.mailgun.rate_limit' => 1]);
        RateLimiter::hit('email:mailgun', 7200);
        $message = $this->message();

        for ($i = 0; $i < 5; $i++) {
            $this->work();
            $this->travel(61)->seconds();
        }
        $this->assertSame([0, null], [$this->fresh($message)->email_attempts, $this->fresh($message)->email_settled_at]);
        RateLimiter::clear('email:mailgun');
        $this->work();

        $this->assertCount(1, $this->sent);
        $this->assertNotNull($this->fresh($message)->email_settled_at);
    }

    public function test_a_job_that_dies_after_every_send_stops_after_three_requests(): void
    {
        $requests = 0;
        Http::swap(new Factory);
        Http::fake(['*' => function () use (&$requests): never {
            $requests++;
            throw new \Error('the worker died');
        }]);
        $message = $this->message();

        for ($i = 0; $i < 5; $i++) {
            $this->work();
            $this->travel(2)->hours();
        }

        $this->assertSame(3, $requests);
        $this->assertNull($this->delay());
        $this->assertNotNull($this->fresh($message)->email_settled_at);
    }

    public function test_a_job_that_finds_the_lock_taken_tries_again_later(): void
    {
        $this->freezeSecond();
        $message = $this->message();
        $lock = Cache::lock("voicemail:email:{$message->id}", 60);
        $lock->get();

        $this->work();
        $this->assertSame([30, []], [$this->delay(), $this->sent]);
        $lock->release();
        $this->travel(31)->seconds();
        $this->work();

        $this->assertCount(1, $this->sent);
    }

    /** @return array<string, array{callable(self): void}> */
    public static function changesBeforeSending(): array
    {
        return [
            'message deleted' => [fn (self $t) => VoicemailMessage::withoutGlobalScopes()->sole()->delete()],
            'extension gone' => [fn (self $t) => $t->extension->delete()],
            'no user' => [fn (self $t) => $t->extension->update(['user_id' => null])],
            'another user' => [fn (self $t) => $t->extension->update([
                'user_id' => User::factory()->create(['organization_id' => $t->org->id])->id,
            ])],
            'not a user extension' => [fn (self $t) => $t->extension->update(['type' => ExtensionType::RING_GROUP])],
            'no mailbox user on either side' => [function (self $t): void {
                $t->extension->update(['user_id' => null]);
                VoicemailMessage::withoutGlobalScopes()->sole()->update(['left_for_user_id' => null]);
            }],
            'user disabled' => [fn (self $t) => $t->user->update(['status' => UserStatus::INACTIVE])],
            'user of another organization' => [fn (self $t) => $t->user->forceFill(['organization_id' => Organization::factory()->create()->id])->save()],
        ];
    }

    #[DataProvider('changesBeforeSending')]
    public function test_no_email_when_it_may_no_longer_be_received(callable $change): void
    {
        $message = $this->message();
        $change($this);

        $this->work();

        $this->assertSame([], $this->sent);
        $this->assertNotNull($this->fresh($message)->email_settled_at);
        $this->assertSame(1, $this->logCount('no email'));
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_a_pending_user_gets_no_email(): void
    {
        $this->user->forceFill(['status' => 'pending'])->save();
        $this->message();

        $this->work();

        $this->assertSame([], $this->sent);
    }

    public function test_a_recording_that_cannot_be_read_is_tried_again(): void
    {
        $this->freezeSecond();
        $message = $this->message();
        $readable = Storage::disk('recordings');
        $unreadable = $this->createStub(FilesystemAdapter::class);
        $unreadable->method('exists')->willReturn(true);
        $unreadable->method('size')->willReturn(strlen(self::AUDIO));
        $unreadable->method('get')->willReturn(null);
        Storage::set('recordings', $unreadable);

        $this->work();

        $this->assertSame([], $this->sent);
        $this->assertSame([0, null], [$this->fresh($message)->email_attempts, $this->fresh($message)->email_settled_at]);
        $this->assertSame(300, $this->delay());
        Storage::set('recordings', $readable);
        $this->travel(301)->seconds();
        $this->work();

        $this->assertCount(1, $this->sent);
        $this->assertSame(self::AUDIO, $this->sent[0]['attachment']);
        $this->assertNotNull($this->fresh($message)->email_settled_at);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function providersThatSendNothing(): array
    {
        return [
            'MailerLite' => [[
                'services.transactional_email.provider' => 'mailerlite',
                'services.transactional_email.providers.mailgun.enabled' => false,
                'services.transactional_email.providers.mailerlite.enabled' => true,
                'services.transactional_email.providers.mailerlite.api_key' => 'test-key',
            ]],
            'none' => [['services.transactional_email.providers.mailgun.enabled' => false]],
        ];
    }

    #[DataProvider('providersThatSendNothing')]
    public function test_no_email_and_one_log_line_without_a_usable_provider(array $config): void
    {
        config($config);
        Http::fake();
        $message = $this->message();

        $this->work();

        Http::assertNothingSent();
        $this->assertNotNull($this->fresh($message)->email_settled_at);
        $this->assertSame(1, $this->logCount('SendVoicemailEmailJob'));
    }

    public function test_a_file_above_the_limit_is_not_read(): void
    {
        $disk = $this->createMock(FilesystemAdapter::class);
        $disk->method('exists')->willReturn(true);
        $disk->method('size')->willReturn(20 * 1024 * 1024);
        $disk->expects($this->never())->method('get');
        $message = $this->message();
        Storage::set('recordings', $disk);

        $this->work();

        $this->assertArrayNotHasKey('attachment', $this->sent[0]);
        $this->assertStringContainsString('The recording is not attached.', $this->sent[0]['text']);
        $this->assertNotNull($this->fresh($message)->email_settled_at);
    }

    public function test_the_queued_job_holds_only_the_message_id(): void
    {
        $message = $this->message();
        $payload = DB::table('jobs')->value('payload');

        foreach ([self::CALLER, self::AUDIO, self::RECIPIENT, $message->storage_path] as $secret) {
            $this->assertStringNotContainsString($secret, $payload);
        }
        $this->assertCount(1, (new \ReflectionMethod(SendVoicemailEmailJob::class, '__construct'))->getParameters());
    }

    public function test_a_job_that_fails_for_good_keeps_nothing_secret_and_is_settled(): void
    {
        $disk = $this->createStub(FilesystemAdapter::class);
        $disk->method('exists')->willThrowException(new RuntimeException(self::CALLER.' '.self::AUDIO.' '.self::RECIPIENT));
        $message = $this->message();
        Storage::set('recordings', $disk);

        $this->work();
        $this->assertNull($this->fresh($message)->email_settled_at);
        $this->travel(25)->hours();
        $this->work();

        $this->assertNotNull($this->fresh($message)->email_settled_at);
        $kept = DB::table('failed_jobs')->sole()->payload.DB::table('failed_jobs')->sole()->exception.implode("\n", $this->logged);
        foreach ([self::CALLER, self::AUDIO, self::RECIPIENT] as $secret) {
            $this->assertStringNotContainsString($secret, $kept);
        }
    }
}
