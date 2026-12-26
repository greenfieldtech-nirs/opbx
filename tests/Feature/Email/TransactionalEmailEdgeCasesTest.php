<?php

declare(strict_types=1);

namespace Tests\Feature\Email;

use App\Models\EmailLog;
use App\Services\Email\Drivers\MailerLiteDriver;
use App\Services\Email\Drivers\MailgunDriver;
use App\Services\Email\Drivers\MailjetDriver;
use App\Services\Email\Drivers\SendInBlueDriver;
use App\Services\Email\DTOs\EmailAttachment;
use App\Services\Email\DTOs\EmailMessage;
use App\Services\Email\DTOs\EmailRecipient;
use App\Services\Email\Exceptions\DriverException;
use App\Services\Email\Exceptions\EmailException;
use App\Services\Email\Jobs\SendTransactionalEmailJob;
use App\Services\Email\TransactionalEmailService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TransactionalEmailEdgeCasesTest extends TestCase
{
    use RefreshDatabase;

    private const NUMBER = '15550100123';

    private string $log = '';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        foreach (['mailgun', 'mailjet', 'sendinblue', 'mailerlite'] as $driver) {
            RateLimiter::clear('email:'.$driver);
        }
        Event::listen(function (MessageLogged $event): void {
            $this->log .= $event->message.json_encode($event->context)."\n";
        });
    }

    public static function secondStepReplies(): array
    {
        $reply = ['message' => 'refused '.self::NUMBER];

        return [
            '4xx' => [fn () => Http::response($reply, 422), 422],
            '5xx' => [fn () => Http::response($reply, 502), 502],
            'connection error' => [fn () => Http::failedConnection('reset '.self::NUMBER), 0],
        ];
    }

    #[DataProvider('secondStepReplies')]
    public function test_confidential_mailerlite_failure_on_the_send_request_leaks_nothing(Closure $reply, int $status): void
    {
        // The campaign ID is the number, so an unredacted send URL would show in the log.
        Http::fake([
            '*/send' => $reply(),
            '*/cancel' => Http::failedConnection('reset '.self::NUMBER),
            '*' => Http::response(['data' => ['id' => self::NUMBER]]),
        ]);

        try {
            $this->service('mailerlite')->send($this->message(confidential: true));
            $this->fail('No exception');
        } catch (DriverException $e) {
            $this->assertSame($status, $e->getCode());
            $this->assertSame("mailerlite send failed (HTTP {$status})", $e->getMessage());
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString(self::NUMBER, (string) $e);
        }

        // A faked connection failure is not recorded, so the send URL is checked in the log.
        $this->assertStringContainsString('{campaign}', str_replace('\/', '/', $this->log));
        $this->assertStringNotContainsString(self::NUMBER, $this->log);
        $this->assertStringNotContainsString('user@example.com', $this->log);
        $row = EmailLog::sole();
        $this->assertSame(EmailLog::STATUS_FAILED, $row->status);
        $this->assertStringNotContainsString(self::NUMBER, $row->toJson());
    }

    public static function repliesWithoutAnId(): array
    {
        $cases = [];
        foreach (['mailgun' => 1, 'mailjet' => 1, 'sendinblue' => 1, 'mailerlite' => 2] as $driver => $requests) {
            foreach (['empty object' => '{}', 'not json' => 'OK', 'empty body' => ''] as $label => $body) {
                foreach (['ordinary' => false, 'confidential' => true] as $kind => $confidential) {
                    $cases["{$driver} {$label} {$kind}"] = [$driver, $body, $confidential, $requests];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('repliesWithoutAnId')]
    public function test_accepted_reply_without_an_id_is_a_success_sent_once(string $driver, string $body, bool $confidential, int $requests): void
    {
        // MailerLite needs a campaign ID from step one; only its send reply can come without one.
        Http::fake($driver === 'mailerlite'
            ? ['*/send' => Http::response($body), '*' => Http::response(['data' => ['id' => 'c-1']])]
            : ['*' => Http::response($body)]);

        $result = $this->service($driver)->send($this->message(confidential: $confidential));

        $this->assertTrue($result->success);
        Http::assertSentCount($requests);
        $this->assertSame(EmailLog::STATUS_SENT, EmailLog::sole()->status);
    }

    public static function ordinaryReplies(): array
    {
        return [
            'mailgun' => ['mailgun', ['id' => 'id-1'], 'id-1'],
            'mailjet' => ['mailjet', ['Messages' => [['To' => [['MessageID' => 'id-1']]]]], 'id-1'],
            'brevo' => ['sendinblue', ['messageId' => 'id-1'], 'id-1'],
            'mailerlite' => ['mailerlite', ['data' => ['id' => 'id-1']], 'id-1'],
        ];
    }

    #[DataProvider('ordinaryReplies')]
    public function test_ordinary_success_keeps_id_recipient_and_reply(string $driver, array $reply, string $id): void
    {
        Http::fake(['*' => Http::response($reply)]);

        $result = $this->service($driver)->send($this->message());

        $this->assertSame($id, $result->messageId);
        $this->assertNotEmpty($result->metadata);
        $this->assertSame($id, EmailLog::sole()->provider_message_id);
        $this->assertSame('user@example.com', EmailLog::sole()->to_email);
        $this->assertStringContainsString('"to":["user@example.com"]', $this->log);
        $this->assertStringContainsString('"body":', $this->log);
    }

    public function test_ordinary_failure_keeps_the_original_error_chained(): void
    {
        Http::fake(['*' => Http::response(['message' => 'domain not verified'], 401)]);

        try {
            $this->service('mailgun')->send($this->message());
            $this->fail('No exception');
        } catch (DriverException $e) {
            $this->assertSame('domain not verified', $e->getPrevious()?->getMessage());
        }
    }

    public function test_mailgun_sends_every_attachment_with_its_decoded_bytes(): void
    {
        Http::fake(['*' => Http::response(['id' => 'id-1'])]);
        $message = $this->message();
        $message->attachments = [
            new EmailAttachment('a.wav', "RIFF\x00one", 'audio/wav'),
            EmailAttachment::fromBase64('b.mp3', base64_encode("ID3\x00two"), 'audio/mpeg'),
        ];

        $this->service('mailgun')->send($message);

        Http::assertSent(fn (Request $request): bool => $request->hasFile('attachment', "RIFF\x00one", 'a.wav')
            && $request->hasFile('attachment', "ID3\x00two", 'b.mp3')
            && $request->hasFile('subject', 'New message'));
    }

    public function test_confidential_survives_the_array_round_trip(): void
    {
        $this->assertTrue(EmailMessage::fromArray($this->message(confidential: true)->toArray())->confidential);
        $this->assertFalse(EmailMessage::fromArray($this->message()->toArray())->confidential);
    }

    public function test_real_email_log_query_error_after_acceptance_still_returns_success(): void
    {
        Http::fake(['*' => Http::response(['id' => 'id-1'])]);
        $message = $this->message(confidential: true);
        $message->subject = str_repeat('s', 300); // longer than email_logs.subject

        $result = $this->service('mailgun')->send($message);

        $this->assertTrue($result->success);
        Http::assertSentCount(1);
        $this->assertStringContainsString('QueryException', str_replace('\\\\', '\\', $this->log));
        $this->assertStringNotContainsString('user@example.com', $this->log);
    }

    public function test_failed_email_log_write_after_a_failed_confidential_send_keeps_the_driver_exception(): void
    {
        Http::fake(['*' => Http::response(['message' => 'refused '.self::NUMBER], 500)]);
        $message = $this->message(confidential: true);
        $message->subject = str_repeat('s', 300);

        try {
            $this->service('mailgun')->send($message);
            $this->fail('No exception');
        } catch (DriverException $e) {
            $this->assertSame(500, $e->getCode());
            $this->assertSame('mailgun send failed (HTTP 500)', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }

        $this->assertStringContainsString('QueryException', str_replace('\\\\', '\\', $this->log));
        $this->assertStringNotContainsString(self::NUMBER, $this->log);
        $this->assertStringNotContainsString('user@example.com', $this->log);
    }

    public static function unexpectedErrorTypes(): array
    {
        $cases = [];
        foreach (['mailgun', 'mailjet', 'sendinblue', 'mailerlite'] as $driver) {
            foreach (['list' => ['a', 'b'], 'number' => 7, 'null' => null] as $label => $error) {
                foreach (['ordinary' => false, 'confidential' => true] as $kind => $confidential) {
                    $cases["{$driver} {$label} {$kind}"] = [$driver, $error, $confidential];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('unexpectedErrorTypes')]
    public function test_refusal_with_a_non_text_error_is_a_driver_exception(string $driver, mixed $error, bool $confidential): void
    {
        Http::fake(['*' => Http::response(['message' => $error, 'ErrorMessage' => $error], 400)]);

        try {
            $this->service($driver)->send($this->message(confidential: $confidential));
            $this->fail('No exception');
        } catch (DriverException $e) {
            $this->assertSame(400, $e->getCode());
        }

        $this->assertSame(EmailLog::STATUS_FAILED, EmailLog::sole()->status);
    }

    public static function unexpectedAcceptedReplies(): array
    {
        $idBodies = fn (mixed $id): array => [
            'mailgun' => ['id' => $id],
            'mailjet' => ['Messages' => [['To' => [['MessageID' => $id]]]]],
            'sendinblue' => ['messageId' => $id],
            'mailerlite' => ['data' => ['id' => $id]],
        ];
        $cases = [];
        foreach ($idBodies(42) as $driver => $body) {
            $cases["{$driver} integer id"] = [$driver, $body, '42'];
        }
        // MailerLite cannot send without a campaign ID, so a list there is rightly a failure.
        foreach (array_slice($idBodies(['x']), 0, 3) as $driver => $body) {
            $cases["{$driver} list id"] = [$driver, $body, null];
        }
        foreach (['mailgun', 'mailjet', 'sendinblue'] as $driver) {
            $cases["{$driver} scalar body"] = [$driver, 7, $driver === 'mailjet' ? '' : null];
        }

        return $cases;
    }

    #[DataProvider('unexpectedAcceptedReplies')]
    public function test_accepted_reply_with_an_unexpected_type_stays_accepted(string $driver, mixed $body, ?string $id): void
    {
        Http::fake(['*' => Http::response(json_encode($body))]);

        $result = $this->service($driver)->send($this->message());

        $this->assertSame($id, $result->messageId);
        $this->assertSame(EmailLog::STATUS_SENT, EmailLog::sole()->status);
    }

    public function test_refused_mailerlite_send_with_an_integer_campaign_id_is_a_driver_exception(): void
    {
        Http::fake([
            '*/send' => Http::response(['message' => 'refused'], 422),
            '*' => Http::response(['data' => ['id' => 42]]),
        ]);

        try {
            $this->service('mailerlite')->send($this->message());
            $this->fail('No exception');
        } catch (DriverException $e) {
            $this->assertSame(422, $e->getCode());
        }

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/campaigns/42/cancel'));
    }

    public static function trackingFields(): array
    {
        return [
            'mailgun' => ['mailgun', ['o:tracking-opens', 'o:tracking-clicks'], 'no'],
            'mailjet' => ['mailjet', ['Messages.0.TrackOpens', 'Messages.0.TrackClicks'], 'disabled'],
            'brevo' => ['sendinblue', ['trackOpens', 'trackClicks'], false],
        ];
    }

    #[DataProvider('trackingFields')]
    public function test_tracking_is_off_for_a_confidential_message_only(string $driver, array $fields, string|bool $off): void
    {
        Http::fake(['*' => Http::response(['id' => 'id-1'])]);

        $this->service($driver)->send($this->message(confidential: true));
        $this->service($driver)->send($this->message());

        [$confidential, $ordinary] = Http::recorded()->map(function (array $pair): array {
            $data = $pair[0]->data();

            // A multipart request lists its parts; a JSON one is the body itself.
            return $pair[0]->isMultipart() ? array_column($data, 'contents', 'name') : $data;
        })->all();

        foreach ($fields as $field) {
            $this->assertSame($off, data_get($confidential, $field));
            // The configured value, which defaults to on.
            $this->assertTrue(data_get($ordinary, $field));
        }
    }

    public static function configuredTracking(): array
    {
        $cases = [];
        foreach ([true, false] as $setting) {
            $label = $setting ? 'on' : 'off';
            // Mailgun is multipart, so these are the bytes on the wire (report, finding 5).
            $cases["mailgun {$label}"] = ['mailgun', $setting, ['o:tracking-opens', 'o:tracking-clicks'], $setting ? '1' : '', 'no'];
            $cases["mailjet {$label}"] = ['mailjet', $setting, ['Messages.0.TrackOpens', 'Messages.0.TrackClicks'], $setting, 'disabled'];
            $cases["brevo {$label}"] = ['sendinblue', $setting, ['trackOpens', 'trackClicks'], $setting, false];
        }

        return $cases;
    }

    #[DataProvider('configuredTracking')]
    public function test_configured_tracking_applies_to_ordinary_messages_only(string $driver, bool $setting, array $fields, mixed $sent, string|bool $off): void
    {
        Http::fake(['*' => Http::response(['id' => 'id-1'])]);
        $config = ['track_opens' => $setting, 'track_clicks' => $setting];
        $instance = match ($driver) {
            'mailgun' => new MailgunDriver(['domain' => 'mg.example.com', 'secret' => 's', ...$config]),
            'mailjet' => new MailjetDriver(['key' => 'k', 'secret' => 's', ...$config]),
            'sendinblue' => new SendInBlueDriver(['api_key' => 'k', ...$config]),
        };

        $instance->send($this->message());
        $instance->send($this->message(confidential: true));

        [$ordinary, $confidential] = Http::recorded()->map(function (array $pair): array {
            if (! $pair[0]->isMultipart()) {
                return $pair[0]->data();
            }

            // The part's body as sent: Guzzle turns true into '1' and false into ''.
            preg_match_all('/name="([^"]+)".*?\r\n\r\n(.*?)\r\n--/s', $pair[0]->body(), $parts);

            return array_combine($parts[1], $parts[2]);
        })->all();

        foreach ($fields as $field) {
            $this->assertSame($sent, data_get($ordinary, $field));
            $this->assertSame($off, data_get($confidential, $field));
        }
    }

    public function test_confidential_message_cannot_be_put_in_the_job_by_any_route(): void
    {
        Queue::fake();

        try {
            SendTransactionalEmailJob::dispatch($this->message(confidential: true), []);
            $this->fail('No exception');
        } catch (EmailException) {
        }

        try {
            (new MailgunDriver([]))->sendAsync($this->message(confidential: true));
            $this->fail('No exception');
        } catch (\Throwable) {
            // Today the driver route fails on its argument type, before the job's own refusal.
        }

        Queue::assertNothingPushed();
    }

    private function service(string $driver): TransactionalEmailService
    {
        return new TransactionalEmailService(
            match ($driver) {
                'mailgun' => new MailgunDriver(['domain' => 'mg.example.com', 'secret' => 'test-secret']),
                'mailjet' => new MailjetDriver(['key' => 'test-key', 'secret' => 'test-secret']),
                'sendinblue' => new SendInBlueDriver(['api_key' => 'test-key']),
                'mailerlite' => new MailerLiteDriver(['api_key' => 'test-key']),
            },
            []
        );
    }

    private function message(bool $confidential = false): EmailMessage
    {
        $message = new EmailMessage(
            from: new EmailRecipient('noreply@example.com'),
            to: [new EmailRecipient('user@example.com')],
            subject: 'New message',
            textContent: 'Hello',
        );
        $message->confidential = $confidential;

        return $message;
    }
}
