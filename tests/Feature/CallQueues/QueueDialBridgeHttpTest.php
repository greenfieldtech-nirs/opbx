<?php

declare(strict_types=1);

namespace Tests\Feature\CallQueues;

use App\Enums\QueueCallDisposition;
use App\Jobs\ReconcileQueueCallDispositionJob;
use App\Models\CallQueue;
use App\Models\CallQueueAgent;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\QueueCall;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * T-084: the queue dial bridge rules, driven only through the webhook endpoints
 * (queue-poll, session-update, queue-dial-callback, cdr) with a faked acd-worker.
 */
final class QueueDialBridgeHttpTest extends TestCase
{
    use RefreshDatabase;

    private const CALL_ID = 'call-queue-http-001';

    private const DOMAIN = 'queue.example.com';

    private const KEY = 'test-domain-key';

    private Organization $organization;

    private CallQueue $queue;

    private QueueCall $queueCall;

    /** @var array<int, User> */
    private array $agents = [];

    /** @var array<int, array{0: string, 1: string|null}> events the worker received */
    private array $events = [];

    /** @var array<int, array<string, mixed>> scripted poll answers, consumed in order */
    private array $polls = [];

    private int $sessionEvents = 0;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (Redis::keys('acd:*') as $key) {
            Redis::del(str_replace(config('database.redis.options.prefix', ''), '', $key));
        }

        $this->organization = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->organization->id,
            'domain_name' => self::DOMAIN,
            'domain_requests_api_key' => self::KEY,
            'webhook_base_url' => 'https://test.example.com',
        ]);
        $this->queue = CallQueue::factory()->create([
            'organization_id' => $this->organization->id,
            'strategy' => 'round_robin',
            'moh_recording_id' => null,
            'max_wait_seconds' => 600,
        ]);
        foreach (['1001', '1002'] as $number) {
            $user = User::factory()->create(['organization_id' => $this->organization->id]);
            Extension::factory()->create([
                'organization_id' => $this->organization->id,
                'user_id' => $user->id,
                'extension_number' => $number,
                'type' => 'user',
            ]);
            CallQueueAgent::factory()->create([
                'organization_id' => $this->organization->id,
                'call_queue_id' => $this->queue->id,
                'user_id' => $user->id,
            ]);
            $this->agents[] = $user;
        }
        $this->queueCall = QueueCall::factory()->create([
            'organization_id' => $this->organization->id,
            'call_queue_id' => $this->queue->id,
            'call_id' => self::CALL_ID,
            'entered_at' => now(),
        ]);

        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/events')) {
                $this->events[] = [$request['type'], $request['agentUserId'] ?? null];

                return Http::response(null, 204);
            }
            if (str_ends_with($request->url(), '/queue/poll')) {
                return Http::response(array_shift($this->polls) ?? ['action' => 'wait', 'position' => 1]);
            }

            return Http::response([]);
        });
    }

    public static function unbridgedStatuses(): array
    {
        return [['unknown'], ['canceled'], ['completed']];
    }

    #[DataProvider('unbridgedStatuses')]
    public function test_unbridged_dial_after_caller_only_update_keeps_the_caller(string $status): void
    {
        $this->offer(0);
        $this->sessionUpdate('CONNECTED', ['caller-leg']);
        $this->assertNull($this->queueCall->refresh()->answered_at, 'a caller-only update is not a bridge');
        $this->assertSame([], $this->events);

        $content = $this->dialCallback($status, 0);

        $this->assertStringContainsString('queue-poll', $content);
        $this->assertStringNotContainsString('<Hangup', $content);
        $this->assertNull($this->queueCall->refresh()->answered_at);
        $this->assertNull($this->queueCall->disposition);
        $this->assertSame([['dial_failed', (string) $this->agents[0]->id]], $this->events);
    }

    public function test_unbridged_dial_after_an_early_claim_clears_it_and_requeues(): void
    {
        $this->offer(0);
        $this->sessionUpdate('connected', ['caller-leg', 'agent-leg-1']);
        $this->assertNotNull($this->queueCall->refresh()->answered_at);

        $content = $this->dialCallback('unknown', 0);

        $this->assertStringNotContainsString('<Hangup', $content);
        $this->queueCall->refresh();
        $this->assertNull($this->queueCall->answered_at);
        $this->assertNull($this->queueCall->agent_user_id);
        $this->assertNull(Redis::get('acd:bridge:'.self::CALL_ID));
        $agent = (string) $this->agents[0]->id;
        $this->assertSame([['answered', $agent], ['requeue', $agent]], $this->events);
    }

    public function test_failed_dial_is_reoffered_and_answered_by_the_second_agent(): void
    {
        [$first, $second] = [(string) $this->agents[0]->id, (string) $this->agents[1]->id];
        $this->offer(0);
        $this->polls = [$this->dialAction(1)];

        $reoffer = $this->dialCallback('unknown', 0);

        $this->assertStringContainsString('<Dial', $reoffer);
        $this->assertStringContainsString('1002', $reoffer);

        $this->sessionUpdate('connected', ['caller-leg', 'agent-leg-2']);
        $this->assertSame($this->agents[1]->id, $this->queueCall->refresh()->agent_user_id);

        $done = $this->dialCallback('completed', 12);

        $this->assertStringContainsString('<Hangup/>', $done);
        $this->assertNotNull($this->queueCall->refresh()->answered_at);
        $this->assertSame($this->agents[1]->id, $this->queueCall->agent_user_id);

        $this->postCdr();

        $this->queueCall->refresh();
        $this->assertSame(QueueCallDisposition::ANSWERED, $this->queueCall->disposition);
        $this->assertSame($this->agents[1]->id, $this->queueCall->agent_user_id);
        $this->assertSame(
            [['dial_failed', $first], ['answered', $second], ['ended', $second]],
            $this->events
        );
    }

    public function test_cdr_before_the_second_dial_callback_does_not_abandon_the_answered_call(): void
    {
        Queue::fake([ReconcileQueueCallDispositionJob::class]);
        $this->offer(0);
        $this->polls = [$this->dialAction(1)];
        $this->dialCallback('unknown', 0);
        $this->sessionUpdate('connected', ['caller-leg', 'agent-leg-2']);

        $this->postCdr();

        $this->assertNull($this->queueCall->refresh()->disposition, 'parked until the dial result arrives');
        Queue::assertPushed(ReconcileQueueCallDispositionJob::class);

        $this->dialCallback('completed', 12);
        app()->call([new ReconcileQueueCallDispositionJob($this->queueCall->id), 'handle']);

        $this->assertSame(QueueCallDisposition::ANSWERED, $this->queueCall->refresh()->disposition);
        $this->assertSame($this->agents[1]->id, $this->queueCall->agent_user_id);
    }

    public function test_poll_while_the_reoffer_rings_keeps_the_dial(): void
    {
        $this->offer(0);
        $this->polls = [$this->dialAction(1)];
        $this->dialCallback('unknown', 0);
        $this->polls = [['action' => 'wait', 'position' => 1]];

        $content = $this->voiceCallback('queue-poll', ['CallStatus' => 'in-progress']);

        $this->assertStringContainsString('<Dial', $content);
        $this->assertStringContainsString('1002', $content);
        $this->assertCount(1, $this->polls, 'the worker is not asked for another offer');
    }

    private function postCdr(): void
    {
        $this->postJson('/api/webhooks/cloudonix/cdr', [
            'timestamp' => time(), 'domain' => self::DOMAIN, 'from' => '+15550001111', 'to' => '+15550002222',
            'disposition' => 'ANSWER', 'duration' => 30, 'billsec' => 25, 'call_id' => 'sip-cdr-1',
            'session' => ['token' => self::CALL_ID, 'id' => 777001],
        ], $this->auth())->assertOk();
    }

    private function dialAction(int $agent): array
    {
        return ['action' => 'dial', 'agents' => [[
            'userId' => (string) $this->agents[$agent]->id,
            'extensionNumber' => ['1001', '1002'][$agent],
        ]]];
    }

    /** The hold-loop poll that offers the call to one agent. */
    private function offer(int $agent): void
    {
        $this->polls = [$this->dialAction($agent)];
        $this->assertStringContainsString('<Dial', $this->voiceCallback('queue-poll', ['CallStatus' => 'in-progress']));
    }

    private function dialCallback(string $status, int $media): string
    {
        return $this->voiceCallback('queue-dial-callback', ['CallStatus' => $status, 'DialMediaDuration' => (string) $media]);
    }

    private function voiceCallback(string $route, array $payload): string
    {
        $sessionData = urlencode((string) json_encode([
            'call_queue_id' => $this->queue->id,
            'call_id' => self::CALL_ID,
        ]));

        return (string) $this->postJson(
            "/api/callbacks/voice/{$route}?session_data={$sessionData}",
            $payload + ['CallSid' => self::CALL_ID, 'Domain' => self::DOMAIN, 'To' => '20001'],
            $this->auth()
        )->assertOk()->getContent();
    }

    private function sessionUpdate(string $status, array $callIds): void
    {
        $this->sessionEvents++;

        $this->postJson('/api/webhooks/cloudonix/session-update', [
            'id' => 987654321,
            'token' => self::CALL_ID,
            'eventId' => 'evt-'.Str::random(16),
            'domainId' => 1764,
            'domain' => self::DOMAIN,
            'subscriberId' => 248967,
            'callerId' => '9099',
            'destination' => '20001',
            'direction' => 'incoming',
            'status' => $status,
            'createdAt' => now()->subMinute()->toIso8601String(),
            'modifiedAt' => now()->addSeconds($this->sessionEvents)->toIso8601String(),
            'action' => 'none',
            'reason' => 'normal',
            'callIds' => $callIds,
        ], $this->auth())->assertOk();
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.self::KEY];
    }
}
