<?php

declare(strict_types=1);

namespace Tests\Feature\Logging;

use App\Models\CallQueue;
use App\Models\CloudonixSettings;
use App\Models\Organization;
use App\Models\QueueCall;
use App\Services\CloudonixClient\CloudonixCallsClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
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

    protected function setUp(): void
    {
        parent::setUp();
        config(['cloudonix.api.base_url' => 'https://cx.test']);
        Cache::flush();
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->captured[] = $event->message.' '.json_encode($event->context);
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
        $this->assertStringContainsString('"session_token":"tok-1234567890"', $log);
        $this->assertStringContainsString('"CallSid":"sid-98765432100"', $log);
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
