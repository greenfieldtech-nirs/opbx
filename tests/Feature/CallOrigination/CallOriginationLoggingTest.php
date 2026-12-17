<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\CallOriginationPartyType;
use App\Enums\CallOriginationStatus;
use App\Jobs\PlaceCallOrigination;
use App\Logging\OpbxJsonFormatter;
use App\Models\CallDetailRecord;
use App\Models\CallOrigination;
use App\Models\OutboundWhitelist;
use App\Services\VoiceRouting\OutboundRoutingService;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Monolog\Level;
use Monolog\LogRecord;
use RuntimeException;
use Tests\Feature\CallOrigination\Support\FakesCloudonixOrigination;
use Tests\TestCase;

/** T-031: one request line per originate() call, one placement line per job run, and no full number, sd or sig in any log line (SR-12, SR-20). */
final class CallOriginationLoggingTest extends TestCase
{
    use FakesCloudonixOrigination;
    use RefreshDatabase;

    private const US_NUMBER = '+12025550123';

    private const GB_NUMBER = '+442071234567';

    /** Every full-number form and signed-URL parameter that must never appear in a captured line. */
    private const FORBIDDEN = ['2025550123', '442071234567', 'sd=', 'sig='];

    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrigination();
        Log::listen(function (MessageLogged $event): void {
            $this->logged[] = $event;
        });
    }

    /** @return list<MessageLogged> */
    private function lines(string $message): array
    {
        return array_values(array_filter($this->logged, fn (MessageLogged $e) => $e->message === $message));
    }

    private function onlyLine(string $message): MessageLogged
    {
        $lines = $this->lines($message);
        $this->assertCount(1, $lines, $message);

        return $lines[0];
    }

    private function rule(string $country = 'US', string $trunk = 'carrier-a'): OutboundWhitelist
    {
        return OutboundWhitelist::factory()->create([
            'organization_id' => $this->org->id,
            'destination_country' => $country,
            'destination_prefix' => null,
            'outbound_trunk_name' => $trunk,
            'status' => 'active',
        ]);
    }

    private function assertRequestLine(string $outcome, string $level, ?string $matrixRow): MessageLogged
    {
        $line = $this->onlyLine('call_origination.request');
        $this->assertSame($outcome, $line->context['outcome']);
        $this->assertSame($level, $line->level);
        $this->assertSame($matrixRow, $line->context['matrix_row']);
        $this->assertSame($this->org->id, $line->context['organization_id']);
        $this->assertIsInt($line->context['api_key_id']);
        $this->assertIsInt($line->context['duration_ms']);
        foreach (['call_origination_id', 'origin', 'destination'] as $key) {
            $this->assertArrayHasKey($key, $line->context);
        }

        return $line;
    }

    private function assertPlacementLine(string $outcome, string $level): MessageLogged
    {
        $line = $this->onlyLine('call_origination.placement');
        $this->assertSame($outcome, $line->context['outcome']);
        $this->assertSame($level, $line->level);
        $this->assertIsInt($line->context['queue_wait_ms']);
        $this->assertIsInt($line->context['duration_ms']);
        $this->assertSame($this->org->id, $line->context['organization_id']);

        return $line;
    }

    private function runJob(CallOrigination $call): void
    {
        app()->call([new PlaceCallOrigination($call->id), 'handle']);
    }

    private function queuedRow(array $attributes = []): CallOrigination
    {
        return CallOrigination::factory()->create($attributes + [
            'organization_id' => $this->org->id,
            'api_key_id' => $this->keyWith([['resource' => 'call-originations', 'level' => 'write']])[0]->id,
            'status' => CallOriginationStatus::QUEUED,
        ]);
    }

    private function assertNoFullNumberLogged(): void
    {
        $this->assertNotEmpty($this->logged);
        foreach ($this->logged as $event) {
            $text = $event->message.json_encode($event->context);
            foreach (self::FORBIDDEN as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $text, $event->message);
            }
        }
    }

    // The request line

    public function test_a_queued_call_logs_one_masked_request_line(): void
    {
        $this->fakeProviderAccepts();
        $this->rule();

        $this->originate($this->grantedToken(), ['origin' => '101', 'destination' => self::US_NUMBER])->assertStatus(202);

        $line = $this->assertRequestLine('queued', 'info', 'M2');
        $this->assertSame(CallOrigination::firstOrFail()->id, $line->context['call_origination_id']);
        $this->assertSame('101', $line->context['origin']);
        $this->assertSame('***0123', $line->context['destination']);
    }

    public function test_a_replay_logs_replayed_not_queued(): void
    {
        $this->fakeProviderAccepts();
        $token = $this->grantedToken();
        $request = fn () => $this->withToken($token)->withHeader('Idempotency-Key', 'k-1')
            ->postJson('/api/v1/call-originations', ['origin' => '101', 'destination' => '102'])->assertStatus(202);
        $request();
        $request();

        $outcomes = array_map(fn (MessageLogged $e) => $e->context['outcome'], $this->lines('call_origination.request'));
        $this->assertSame(['queued', 'replayed'], $outcomes);
        $this->assertSame('M1', $this->lines('call_origination.request')[1]->context['matrix_row']);
    }

    public function test_a_403_refusal_logs_one_request_line_with_no_row(): void
    {
        $this->originate($this->grantedToken(), ['origin' => self::US_NUMBER, 'destination' => '102'])->assertStatus(403);

        $line = $this->assertRequestLine('external_origin_not_permitted', 'info', 'M3');
        $this->assertNull($line->context['call_origination_id']);
        $this->assertSame('***0123', $line->context['origin']);
        $this->assertSame(0, CallOrigination::count());
    }

    public function test_a_409_refusal_logs_one_request_line(): void
    {
        $this->fakeProviderAccepts();
        $token = $this->grantedToken();
        $post = fn (string $destination) => $this->withToken($token)->withHeader('Idempotency-Key', 'k-2')
            ->postJson('/api/v1/call-originations', ['origin' => '101', 'destination' => $destination]);
        $post('102')->assertStatus(202);
        $this->logged = [];

        $post('103')->assertStatus(409);

        $this->assertRequestLine('idempotency_key_reused', 'info', 'M1');
    }

    public function test_a_422_refusal_logs_one_request_line_and_writes_no_cdr(): void
    {
        $this->originate($this->grantedToken(), ['origin' => '101', 'destination' => '999'])->assertStatus(422);

        $this->assertRequestLine('unknown_extension', 'info', 'M1');
        $this->assertSame(0, CallDetailRecord::count());
        $this->assertSame(0, CallOrigination::count());
    }

    public function test_a_429_refusal_logs_one_request_line(): void
    {
        config(['call_origination.max_concurrent' => 1]);
        $this->queuedRow(['status' => CallOriginationStatus::CONNECTED]);

        $this->originate($this->grantedToken())->assertStatus(429);

        $this->assertRequestLine('concurrent_call_limit', 'info', 'M1');
    }

    public function test_a_503_refusal_logs_one_request_line_at_warning(): void
    {
        config(['call_origination.lock_wait_seconds' => 0]);
        $token = $this->grantedToken();
        $lock = Cache::lock("call-origination:limits:{$this->org->id}", 10);
        $this->assertTrue($lock->get());

        $this->originate($token)->assertStatus(503);

        $this->assertRequestLine('service_busy', 'warning', 'M1');
        $lock->release();
    }

    public function test_an_invalid_number_logs_a_null_matrix_row_and_masks_the_value(): void
    {
        $this->originate($this->grantedToken(), ['origin' => '101', 'destination' => '+1 202 555 0123 x'])->assertStatus(422);

        $line = $this->assertRequestLine('invalid_number', 'info', null);
        $this->assertSame('***0123', $line->context['destination']);
    }

    // The placement line

    public function test_an_accepted_placement_logs_origin_ringing_at_info(): void
    {
        $this->fakeProviderAccepts();

        $this->originate($this->grantedToken())->assertStatus(202);

        $this->assertPlacementLine('origin_ringing', 'info');
    }

    public function test_a_refusal_at_placement_logs_its_outcome_at_info(): void
    {
        $this->originate($this->grantedToken(), ['origin' => '101', 'destination' => self::US_NUMBER])->assertStatus(202);

        $line = $this->assertPlacementLine('destination_not_allowed', 'info');
        $this->assertSame('M2', $line->context['matrix_row']);
        $this->assertSame('***0123', $line->context['destination']);
    }

    public function test_a_provider_refusal_logs_provider_error_at_warning(): void
    {
        Http::fake(['*/calls/*/application' => Http::response([], 500)]);

        $this->originate($this->grantedToken())->assertStatus(202);

        $this->assertPlacementLine('provider_error', 'warning');
    }

    public function test_an_unknown_provider_outcome_logs_unknown_at_warning(): void
    {
        Http::fake(['*/calls/*/application' => fn () => throw new ConnectionException('timed out')]);

        $this->originate($this->grantedToken())->assertStatus(202);

        $this->assertPlacementLine('unknown', 'warning');
    }

    public function test_a_row_that_waited_too_long_logs_expired_with_its_queue_wait(): void
    {
        $call = $this->queuedRow(['created_at' => now()->subMinutes(10)]);

        $this->runJob($call);

        $line = $this->assertPlacementLine('expired', 'info');
        $this->assertGreaterThanOrEqual(600_000, $line->context['queue_wait_ms']);
    }

    public function test_a_row_another_worker_already_claimed_logs_already_claimed(): void
    {
        $call = $this->queuedRow(['status' => CallOriginationStatus::CONNECTED]);

        $this->runJob($call);

        $this->assertPlacementLine('already_claimed', 'info');
    }

    public function test_the_json_formatter_keeps_the_alert_keys_at_the_top_level(): void
    {
        $this->fakeProviderAccepts();
        $this->originate($this->grantedToken())->assertStatus(202);

        foreach (['call_origination.request', 'call_origination.placement'] as $message) {
            $event = $this->onlyLine($message);
            $json = (new OpbxJsonFormatter)->format(new LogRecord(new DateTimeImmutable, 'stack', Level::fromName(ucfirst($event->level)), $event->message, $event->context));
            $line = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

            foreach ($event->context as $key => $value) {
                $this->assertSame($value, $line[$key], $message.' '.$key);
            }
            $this->assertStringContainsString($message, $line['msg']);
        }
    }

    // No full number, sd or sig in any line

    private function assertCallEndsThroughCallbacks(): void
    {
        $call = CallOrigination::firstOrFail();
        $connect = collect($this->providerRequests())->first(fn (Request $r) => str_contains($r->url(), '/application'))->data()['url'];
        $this->postJson($connect, ['Session' => self::PROVIDER_TOKEN])->assertOk();
        $this->postStatus($call, ['token' => self::PROVIDER_TOKEN, 'status' => 'completed'])->assertNoContent();
        $this->assertSame(CallOriginationStatus::ENDED, $call->fresh()->status);
    }

    public function test_an_m2_call_from_request_to_ended_logs_no_full_number(): void
    {
        $this->fakeProviderAccepts();
        $this->rule();

        $this->originate($this->grantedToken(), ['origin' => '101', 'destination' => self::US_NUMBER])->assertStatus(202);
        $this->assertCallEndsThroughCallbacks();

        $this->assertNoFullNumberLogged();
    }

    public function test_an_m4_call_from_request_to_ended_logs_no_full_number(): void
    {
        $this->fakeProviderAccepts();
        $this->rule('US', 'carrier-us');
        $this->rule('GB', 'carrier-gb');
        $token = $this->keyWith([
            ['resource' => 'call-originations', 'level' => 'write'],
            ['resource' => 'call-originations-external', 'level' => 'write'],
        ])[1];

        $this->originate($token, ['origin' => self::US_NUMBER, 'destination' => self::GB_NUMBER])->assertStatus(202);
        $this->assertCallEndsThroughCallbacks();

        $this->assertNoFullNumberLogged();
        $this->assertSame('M4', $this->onlyLine('call_origination.request')->context['matrix_row']);
    }

    public function test_an_m2_call_refused_at_the_connect_logs_the_connect_line_without_a_number(): void
    {
        $this->fakeProviderAccepts();
        $rule = $this->rule();
        $this->originate($this->grantedToken(), ['origin' => '101', 'destination' => self::US_NUMBER])->assertStatus(202);
        $rule->update(['status' => 'inactive']);
        $connect = $this->providerRequests()[0]->data()['url'];

        $this->postJson($connect, ['Session' => self::PROVIDER_TOKEN])->assertOk();

        $line = $this->onlyLine('call_origination.connect');
        $this->assertSame('destination_not_allowed', $line->context['outcome']);
        $this->assertSame('M2', $line->context['matrix_row']);
        $this->assertSame($this->org->id, $line->context['organization_id']);
        $this->assertNoFullNumberLogged();
    }

    public function test_the_queued_job_payload_holds_no_phone_number(): void
    {
        Queue::fake();

        $this->originate($this->grantedToken(), ['origin' => '101', 'destination' => self::US_NUMBER])->assertStatus(202);

        $job = Queue::pushed(PlaceCallOrigination::class)->first();
        $this->assertNotNull($job);
        $this->assertStringNotContainsString('2025550123', serialize($job));
    }

    public function test_a_lookup_failure_holding_the_number_in_its_bindings_logs_no_number(): void
    {
        Http::fake();
        $this->mock(OutboundRoutingService::class)->shouldReceive('findOutboundWhitelistEntry')
            ->andThrow(new QueryException('mysql', 'select * from t where n = ?', [self::US_NUMBER], new RuntimeException('x')));
        $call = $this->queuedRow(['destination_type' => CallOriginationPartyType::EXTERNAL, 'destination' => self::US_NUMBER]);

        $this->runJob($call);

        $this->assertPlacementLine('internal_error', 'warning');
        $this->assertNoFullNumberLogged();
    }
}
