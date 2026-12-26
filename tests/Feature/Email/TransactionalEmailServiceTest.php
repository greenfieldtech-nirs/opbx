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
use App\Services\Email\Exceptions\EmailRateLimitException;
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

class TransactionalEmailServiceTest extends TestCase
{
    use RefreshDatabase;

    private const NUMBER = '15550100123';

    private const AUDIO = "RIFF\x00\x01fake-audio";

    private string $log = '';

    protected function setUp(): void
    {
        parent::setUp();

        RateLimiter::clear('email:mailgun');
        Event::listen(function (MessageLogged $event): void {
            $this->log .= $event->message.json_encode($event->context)."\n";
        });
    }

    public function test_mailgun_sends_the_attachment_as_an_attachment_part(): void
    {
        Http::fake(['*' => Http::response(['id' => 'id-1'])]);

        $this->service()->send($this->message(withAudio: true));

        Http::assertSent(fn (Request $request): bool => $request->hasFile('attachment', self::AUDIO, 'message.wav'));
    }

    public function test_mailjet_sends_the_attachment_bytes_and_file_name(): void
    {
        Http::fake(['*' => Http::response(['Messages' => []])]);

        (new MailjetDriver(['key' => 'k', 'secret' => 's']))->send($this->message(withAudio: true));

        Http::assertSent(fn (Request $request): bool => $request['Messages'][0]['Attachments'][0]['Filename'] === 'message.wav'
            && base64_decode($request['Messages'][0]['Attachments'][0]['Base64Content']) === self::AUDIO);
    }

    public function test_brevo_sends_the_attachment_bytes_and_file_name(): void
    {
        Http::fake(['*' => Http::response(['messageId' => 'id-1'])]);

        (new SendInBlueDriver(['api_key' => 'k']))->send($this->message(withAudio: true));

        Http::assertSent(fn (Request $request): bool => $request['attachment'][0]['name'] === 'message.wav'
            && base64_decode($request['attachment'][0]['content']) === self::AUDIO);
    }

    public function test_rate_limit_throws_before_the_provider_is_called(): void
    {
        Http::fake(['*' => Http::response(['id' => 'id-1'])]);
        $service = $this->service(rateLimit: 1);
        $service->send($this->message());

        try {
            $service->send($this->message());
            $this->fail('No rate limit exception');
        } catch (EmailRateLimitException) {
            Http::assertSentCount(1);
        }
    }

    public function test_failed_email_log_write_after_acceptance_still_returns_success(): void
    {
        Http::fake(['*' => Http::response(['id' => 'id-1'])]);
        EmailLog::creating(fn () => throw new \RuntimeException('insert failed for '.self::NUMBER));

        $result = $this->service()->send($this->message());

        $this->assertTrue($result->success);
        Http::assertSentCount(1);
        $this->assertStringContainsString('RuntimeException', $this->log);
        $this->assertStringNotContainsString(self::NUMBER, $this->log);
    }

    public static function drivers(): array
    {
        return [
            'mailgun' => ['mailgun'],
            'mailjet' => ['mailjet'],
            'brevo' => ['sendinblue'],
            'mailerlite' => ['mailerlite'],
        ];
    }

    public static function failingReplies(): array
    {
        $reply = ['message' => 'refused '.self::NUMBER, 'ErrorMessage' => 'refused '.self::NUMBER];
        $replies = [
            '4xx' => [fn () => Http::response($reply, 400), 400],
            '5xx' => [fn () => Http::response($reply, 503), 503],
            'connection error' => [fn () => Http::failedConnection('reset '.self::NUMBER), 0],
        ];
        $cases = [];

        foreach (self::drivers() as $label => [$driver]) {
            foreach ($replies as $kind => $case) {
                $cases["{$label} {$kind}"] = [$driver, ...$case];
            }
        }

        return $cases;
    }

    #[DataProvider('failingReplies')]
    public function test_confidential_failure_keeps_only_driver_and_status(string $driver, Closure $reply, int $status): void
    {
        Http::fake(['*' => $reply()]);

        try {
            $this->service(driver: $driver)->send($this->message(confidential: true));
            $this->fail('No exception');
        } catch (DriverException $e) {
            $this->assertSame($status, $e->getCode());
            $this->assertSame($driver, $e->getDriver());
            $this->assertNull($e->getPrevious());
            $this->assertStringNotContainsString(self::NUMBER, (string) $e);
        }

        $this->assertStringNotContainsString(self::NUMBER, $this->log);
        $this->assertStringNotContainsString('user@example.com', $this->log);
        $this->assertStringNotContainsString(self::NUMBER, EmailLog::sole()->toJson());
    }

    #[DataProvider('drivers')]
    public function test_confidential_success_keeps_nothing_from_the_reply(string $driver): void
    {
        // One body holding every driver's ID and status fields.
        Http::fake(['*' => Http::response([
            'id' => self::NUMBER,
            'message' => 'queued '.self::NUMBER,
            'messageId' => self::NUMBER,
            'data' => ['id' => self::NUMBER],
            'Messages' => [['Status' => self::NUMBER, 'To' => [['MessageID' => self::NUMBER, 'MessageUUID' => self::NUMBER]]]],
        ])]);

        $result = $this->service(driver: $driver)->send($this->message(confidential: true));

        $this->assertNull($result->messageId);
        $this->assertStringNotContainsString('user@example.com', $this->log);
        $this->assertStringNotContainsString(self::NUMBER, $this->log);
        $this->assertStringNotContainsString(self::NUMBER, EmailLog::sole()->toJson());
    }

    #[DataProvider('drivers')]
    public function test_ordinary_failure_still_reports_the_provider_reply(string $driver): void
    {
        Http::fake(['*' => Http::response(['message' => 'domain not verified', 'ErrorMessage' => 'domain not verified'], 401)]);

        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('domain not verified');

        $this->service(driver: $driver)->send($this->message());
    }

    public function test_confidential_message_is_never_queued(): void
    {
        Queue::fake();

        try {
            $this->service()->sendAsync($this->message(confidential: true));
            $this->fail('No exception');
        } catch (EmailException) {
            Queue::assertNothingPushed();
            $this->assertSame(0, EmailLog::count());
        }
    }

    public function test_ordinary_message_is_still_queued(): void
    {
        Queue::fake();

        $this->service()->sendAsync($this->message());

        Queue::assertPushed(SendTransactionalEmailJob::class, 1);
        $this->assertSame(EmailLog::STATUS_QUEUED, EmailLog::sole()->status);
    }

    private function service(int $rateLimit = 100, string $driver = 'mailgun'): TransactionalEmailService
    {
        return new TransactionalEmailService(
            match ($driver) {
                'mailgun' => new MailgunDriver(['domain' => 'mg.example.com', 'secret' => 'test-secret']),
                'mailjet' => new MailjetDriver(['key' => 'test-key', 'secret' => 'test-secret']),
                'sendinblue' => new SendInBlueDriver(['api_key' => 'test-key']),
                'mailerlite' => new MailerLiteDriver(['api_key' => 'test-key']),
            },
            ['providers' => [$driver => ['rate_limit' => $rateLimit]]]
        );
    }

    private function message(bool $withAudio = false, bool $confidential = false): EmailMessage
    {
        $message = new EmailMessage(
            from: new EmailRecipient('noreply@example.com'),
            to: [new EmailRecipient('user@example.com')],
            subject: 'New message',
            textContent: 'Hello',
            attachments: $withAudio ? [new EmailAttachment('message.wav', self::AUDIO, 'audio/wav')] : [],
        );
        $message->confidential = $confidential;

        return $message;
    }
}
