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
use App\Services\Email\TransactionalEmailService;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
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

    /**
     * T-109 report, finding 1. Pins today's behaviour, which SR-39 does not want: when the failed
     * row cannot be written either, the query error replaces the driver exception. Once fixed this
     * fails: expect the DriverException ("mailgun send failed (HTTP 500)") here instead.
     */
    public function test_failed_email_log_write_after_a_failed_confidential_send_throws_the_query_error(): void
    {
        Http::fake(['*' => Http::response(['message' => 'refused '.self::NUMBER], 500)]);
        $message = $this->message(confidential: true);
        $message->subject = str_repeat('s', 300);

        try {
            $this->service('mailgun')->send($message);
            $this->fail('No exception');
        } catch (QueryException $e) {
            $this->assertStringContainsString('user@example.com', $e->getMessage());
            $this->assertStringContainsString($message->subject, $e->getMessage());
            $this->assertStringContainsString('mailgun send failed (HTTP 500)', $e->getMessage());
            $this->assertStringNotContainsString(self::NUMBER, (string) $e);
        }

        $this->assertStringNotContainsString(self::NUMBER, $this->log);
        $this->assertStringNotContainsString('user@example.com', $this->log);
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
