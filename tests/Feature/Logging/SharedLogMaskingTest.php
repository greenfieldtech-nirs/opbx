<?php

declare(strict_types=1);

namespace Tests\Feature\Logging;

use App\Models\CallQueue;
use App\Models\CloudonixSettings;
use App\Models\Organization;
use App\Models\QueueCall;
use App\Services\CloudonixClient\CloudonixCallsClient;
use App\Services\PhoneNumberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * SR-12: no full phone number in any log message or context written by the
 * shared request path (Cloudonix client, voice request middleware, callbacks).
 */
class SharedLogMaskingTest extends TestCase
{
    use RefreshDatabase;

    private const NUMBER = '+15550100123';

    private const DIGITS = '15550100123';

    /** @var array<int, string> */
    private array $captured = [];

    /** @var array<string, array<string, mixed>> last context per message */
    private array $contexts = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloudonix.api.base_url' => 'https://cx.test']);
        Cache::flush();
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->captured[] = $event->message.' '.json_encode($event->context);
            $this->contexts[$event->message] = $event->context;
        });
    }

    private function assertNoFullNumberLogged(): void
    {
        $this->assertNotEmpty($this->captured, 'expected the path to log something');
        foreach ($this->captured as $line) {
            $this->assertStringNotContainsString(self::DIGITS, preg_replace('/\D/', '', $line));
        }
    }

    private function callsClient(): CloudonixCallsClient
    {
        return new CloudonixCallsClient(new CloudonixSettings(['domain_uuid' => 'dom-1', 'domain_api_key' => 'XI-test-key']));
    }

    public function test_single_origination_failure_logs_no_number(): void
    {
        Http::fake(['cx.test/*' => Http::response('bad '.self::NUMBER, 500)]);

        $this->callsClient()->originateApplicationCall(['destination' => self::NUMBER]);

        $this->assertNoFullNumberLogged();
    }

    public function test_initiate_call_sends_the_raw_numbers_to_the_provider(): void
    {
        Http::fake(['cx.test/*' => Http::response(['callId' => 'c1'], 200)]);

        $this->callsClient()->initiateCall('+15550100456', self::NUMBER, 'trunk-1');

        Http::assertSent(fn ($request) => $request['from'] === '+15550100456'
            && $request['to'] === self::NUMBER
            && $request['trunk'] === 'trunk-1');
    }

    public function test_initiate_call_failure_logs_no_number(): void
    {
        Http::fake(['cx.test/*' => Http::response('rejected '.self::NUMBER.' / +1 555 010 0123', 500)]);

        $this->callsClient()->initiateCall('+15550100456', self::NUMBER, 'trunk-1');

        $this->assertNoFullNumberLogged();
    }

    public function test_initiate_call_exception_logs_no_number(): void
    {
        Http::fake(['cx.test/*' => fn () => throw new \RuntimeException('cannot reach '.self::NUMBER)]);

        try {
            $this->callsClient()->initiateCall('+15550100456', self::NUMBER, 'trunk-1');
        } catch (\Throwable) {
            // the error log is what is under test
        }

        $this->assertNoFullNumberLogged();
    }

    public function test_voice_request_masks_phone_keys_and_formatted_numbers_but_keeps_correlation_keys(): void
    {
        $this->postJson('/api/voice/route', [
            'From' => 15550100123,
            'To' => '(555) 010-0123',
            'Caller' => 'anonymous',
            'Note' => 'call +1 555 010 0123 back',
            'Ext' => '8000',
            'session_token' => 'tok-1234567890',
            'CallSid' => 'sid-98765432100',
        ]);

        $this->assertNoFullNumberLogged();
        $log = implode("\n", $this->captured);
        $this->assertStringContainsString('"From":"***0123"', $log);
        $this->assertStringContainsString('"Caller":"***"', $log);
        $this->assertStringContainsString('"Ext":"8000"', $log);
        $payload = $this->requestEntryPayload();
        $this->assertSame('tok-1234567890', $payload['session_token']);
        $this->assertSame('sid-98765432100', $payload['CallSid']);
    }

    public function test_numeric_scalar_under_an_unknown_key_is_masked(): void
    {
        $this->postJson('/api/voice/route', ['Reference' => 15550100123, 'Count' => 42]);

        $this->assertNoFullNumberLogged();
        $payload = $this->requestEntryPayload();
        $this->assertSame('***0123', $payload['Reference']);
        $this->assertSame(42, $payload['Count']);
    }

    /** @return array<string, array{string}> */
    public static function phoneKeys(): array
    {
        $keys = ['From', 'To', 'Caller', 'Called', 'ForwardedFrom', 'Destination', 'CallerId', 'caller_number', 'called-number', 'from_number', 'to_number', 'dialed_number', 'Origin'];

        return array_combine($keys, array_map(fn (string $key) => [$key], $keys));
    }

    #[DataProvider('phoneKeys')]
    public function test_every_phone_key_is_masked_whole(string $key): void
    {
        $this->postJson('/api/voice/route', [$key => 'anonymous']);

        $this->assertSame('***', $this->requestEntryPayload()[$key]);
    }

    public function test_voice_auth_failure_logs_no_number(): void
    {
        $org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $org->id,
            'domain_name' => 'a.example.com',
            'domain_requests_api_key' => 'tokenA',
        ]);

        $this->postJson('/api/voice/route', ['Domain' => 'a.example.com', 'To' => self::NUMBER], ['Authorization' => 'Bearer wrong'])
            ->assertStatus(401);

        $this->assertLogged('Voice webhook authentication failed');
        $this->assertNoFullNumberLogged();
    }

    public function test_voice_auth_unknown_domain_logs_no_number(): void
    {
        $this->postJson('/api/voice/route', ['Domain' => 'nope.example.com', 'To' => self::NUMBER], ['Authorization' => 'Bearer x'])
            ->assertStatus(401);

        $this->assertLogged('Voice webhook: Organization not found for domain');
        $this->assertNoFullNumberLogged();
    }

    public function test_unparseable_number_in_phone_service_logs_no_number(): void
    {
        $tooLong = self::NUMBER.'4567890123';
        $service = app(PhoneNumberService::class);

        $this->assertNull($service->extractCallingCode($tooLong));
        $this->assertNull($service->validateAndFormatPhoneNumber($tooLong));

        $this->assertLogged('Failed to parse phone number for calling code extraction');
        $this->assertLogged('Failed to validate phone number');
        $this->assertNoFullNumberLogged();
    }

    private function assertLogged(string $message): void
    {
        $this->assertArrayHasKey($message, $this->contexts, "expected a '{$message}' log entry");
    }

    /** @return array<string, mixed> */
    private function requestEntryPayload(): array
    {
        $this->assertLogged('Voice app request received');

        return $this->contexts['Voice app request received']['payload'];
    }

    public function test_batch_origination_failure_logs_no_number(): void
    {
        Http::fake(['cx.test/*' => Http::response('bad '.self::NUMBER, 500)]);

        $this->callsClient()->originateApplicationCalls([['destination' => self::NUMBER]]);

        $this->assertNoFullNumberLogged();
    }

    public function test_voice_route_request_logs_no_number(): void
    {
        $this->postJson('/api/voice/route', [
            'Session' => 'sess-1',
            'From' => self::NUMBER,
            'To' => self::NUMBER,
            'Caller' => 'sip:'.self::NUMBER.'@x.io',
            'Called' => self::NUMBER,
            'Extra' => ['nested' => self::NUMBER],
        ]);

        $this->assertNoFullNumberLogged();
        $this->assertStringContainsString('***0123', implode("\n", $this->captured));
    }

    public function test_signed_queue_callback_logs_no_number(): void
    {
        $org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $org->id,
            'domain_name' => 'a.example.com',
            'domain_requests_api_key' => 'tokenA',
        ]);
        $queue = CallQueue::factory()->create(['organization_id' => $org->id]);
        QueueCall::factory()->create([
            'organization_id' => $org->id,
            'call_queue_id' => $queue->id,
            'call_id' => 'call-1',
        ]);

        $this->postJson('/api/callbacks/voice/queue-dial-callback', [
            'CallSid' => 'call-1',
            'CallStatus' => 'failed',
            'Domain' => 'a.example.com',
            'From' => self::NUMBER,
            'To' => self::NUMBER,
            'session_data' => json_encode([
                'call_queue_id' => $queue->id,
                'call_id' => 'call-1',
                'organization_id' => $org->id,
            ]),
        ], ['Authorization' => 'Bearer tokenA']);

        $this->assertNoFullNumberLogged();
    }
}
