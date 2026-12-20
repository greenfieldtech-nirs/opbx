<?php

declare(strict_types=1);

namespace Tests\Feature\Logging;

use App\Enums\ExtensionType;
use App\Enums\UserRole;
use App\Http\Controllers\Voice\QueueAgentDialController;
use App\Models\CallQueue;
use App\Models\CallQueueAgent;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\QueueCall;
use App\Models\SessionUpdate;
use App\Models\User;
use App\Scopes\OrganizationScope;
use App\Services\CallOrigination\OriginationCategoryResolver;
use App\Services\CallQueue\QueueCallLifecycleService;
use App\Services\VoiceRouting\AttendedTransferService;
use App\Services\VoiceRouting\CallTransferService;
use App\Services\VoiceRouting\CoachRoutingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * SR-12: the transfer, coach, queue-transfer and agent dial-in log lines write no full number.
 * Every case goes through the real route, with the provider faked.
 */
final class VoicePathLogMaskingTest extends TestCase
{
    use RefreshDatabase;

    private const OUTSIDE_NUMBER = '+12025550199';

    private const MASKED_OUTSIDE_NUMBER = '***0199';

    // The extension column holds 5 characters at most and the voice route accepts digits only in From, so
    // through the route a found extension is never a full number. The two found-extension lines are
    // therefore called directly, with a stored value the mask does not leave readable.
    private const LONG_EXTENSION = 'ab123';

    private const MASKED_LONG_EXTENSION = '***';

    private const CALL_ID_CALLER = 'caller-leg@pbx.test';

    private const CALL_ID_WEBPHONE = 'webphone-leg@pbx.test';

    private const CALL_ID_CONSULT = 'consult-leg@pbx.test';

    private const TOKEN = 'voice-key';

    private Organization $org;

    private User $agent;

    /** @var array<string, array<string, mixed>> last context per message, every level */
    private array $contexts = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (array_merge(Redis::keys('*call:leg:*'), Redis::keys('*xfer:*')) as $key) {
            Redis::del(str_replace(config('database.redis.options.prefix', ''), '', $key));
        }

        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->contexts[$event->message] = $event->context;
        });

        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id,
            'domain_name' => 'voice.example.com',
            'domain_requests_api_key' => self::TOKEN,
            'webhook_base_url' => 'https://opbx.example.com',
        ]);

        $this->agent = User::factory()->create(['organization_id' => $this->org->id, 'role' => UserRole::PBX_USER]);
        $this->extension('1006', $this->agent, '5006');

        // A target that never fetches its consult URL is given up on quickly here.
        $this->app->bind(AttendedTransferService::class, fn ($app) => new AttendedTransferService(
            $app->make(CallTransferService::class), $app->make(QueueCallLifecycleService::class), $app->make(OriginationCategoryResolver::class), 0.3,
        ));
    }

    private function extension(string $number, ?User $user, string $subscriberId = ''): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->org->id, 'user_id' => $user?->id, 'type' => ExtensionType::USER,
            'status' => 'active', 'extension_number' => $number, 'cloudonix_subscriber_id' => $subscriberId,
        ]);
    }

    private function row(array $attributes): SessionUpdate
    {
        return OrganizationScope::bypass(fn () => SessionUpdate::factory()->create($attributes + [
            'organization_id' => $this->org->id,
            'session_token' => 'sess-tok',
            'subscriber_id' => null,
            'status' => 'answer',
            'action' => 'updated',
        ]));
    }

    /** An inbound call that rang the Web Phone (extension 1006) inside the caller's session. */
    private function inboundCall(): void
    {
        $this->row(['direction' => 'incoming', 'caller_id' => '+15551230000', 'destination' => '+12025550101', 'call_ids' => [self::CALL_ID_CALLER]]);
        $this->row(['direction' => 'internal', 'caller_id' => '+15551230000', 'destination' => '+1006', 'call_ids' => [self::CALL_ID_CALLER, self::CALL_ID_WEBPHONE]]);
    }

    private function answeredQueueCall(): void
    {
        $queue = CallQueue::factory()->create(['organization_id' => $this->org->id]);
        QueueCall::factory()->create([
            'organization_id' => $this->org->id,
            'call_queue_id' => $queue->id,
            'call_id' => 'sess-tok',
            'entered_at' => now()->subMinutes(3),
            'answered_at' => now()->subMinute(),
            'agent_user_id' => $this->agent->id,
        ]);
    }

    /** @return array<string, mixed> */
    private function contextOf(string $message): array
    {
        $this->assertArrayHasKey($message, $this->contexts, "expected a '{$message}' log entry");

        return $this->contexts[$message];
    }

    private function blindTransfer(string $destination): void
    {
        Http::fake(fn () => Http::response([], 200));
        $this->inboundCall();
        $this->answeredQueueCall();
        Sanctum::actingAs($this->agent);

        $this->postJson('/api/v1/webphone/transfer', ['call_id' => self::CALL_ID_WEBPHONE, 'destination' => $destination])
            ->assertOk();
    }

    public function test_blind_transfer_to_an_outside_number_logs_it_masked(): void
    {
        $this->blindTransfer(self::OUTSIDE_NUMBER);

        $this->assertSame(self::MASKED_OUTSIDE_NUMBER, $this->contextOf('CallTransferService: Blind transfer')['destination']);
    }

    public function test_the_web_phone_blind_transfer_request_logs_the_destination_masked(): void
    {
        $this->blindTransfer(self::OUTSIDE_NUMBER);

        $this->assertSame(self::MASKED_OUTSIDE_NUMBER, $this->contextOf('Web Phone blind transfer requested')['destination']);
    }

    public function test_a_transferred_queue_call_logs_the_destination_masked(): void
    {
        $this->blindTransfer(self::OUTSIDE_NUMBER);

        $this->assertSame(self::MASKED_OUTSIDE_NUMBER, $this->contextOf('Queue call transferred')['transferred_to']);
    }

    public function test_blind_transfer_to_an_extension_logs_it_readable(): void
    {
        $this->blindTransfer('100');

        $this->assertSame('100', $this->contextOf('CallTransferService: Blind transfer')['destination']);
        $this->assertSame('100', $this->contextOf('Queue call transferred')['transferred_to']);
    }

    public function test_attended_transfer_to_an_outside_number_logs_the_target_masked(): void
    {
        // The target's poll after its fork, as Cloudonix would make it.
        Http::fake(function (HttpRequest $request) {
            $consultUrl = (string) ($request['callee']['url'] ?? '');
            if (str_contains($consultUrl, '/attended-transfer-consult?')) {
                parse_str((string) parse_url($consultUrl, PHP_URL_QUERY), $query);
                $transfers = app(AttendedTransferService::class);
                $transfers->consultStatus((string) $transfers->verifiedContext($query['sd'], $query['sig'])['transfer'], 1);
            }

            return Http::response([], 200);
        });
        $this->inboundCall();
        $this->row(['session_token' => 'consult-tok', 'direction' => 'outgoing', 'subscriber_id' => '5006', 'caller_id' => '+1006',
            'destination' => self::OUTSIDE_NUMBER, 'call_ids' => [self::CALL_ID_CONSULT]]);
        Sanctum::actingAs($this->agent);

        $this->postJson('/api/v1/webphone/transfer/attended', ['call_id' => self::CALL_ID_WEBPHONE, 'consult_call_id' => self::CALL_ID_CONSULT])
            ->assertOk();

        $this->assertSame(self::MASKED_OUTSIDE_NUMBER, $this->contextOf('AttendedTransferService: Attended transfer')['target']);
    }

    private function coach(string $from): void
    {
        $this->postJson('/api/voice/route', [
            'Direction' => 'subscriber',
            'To' => 'spy_abc123def4567890',
            'From' => $from,
            'CallSid' => 'coach-call',
            'Domain' => 'voice.example.com',
        ], ['Authorization' => 'Bearer '.self::TOKEN])->assertOk();
    }

    public function test_an_unauthorized_coaching_attempt_logs_the_caller_masked(): void
    {
        $this->coach(self::OUTSIDE_NUMBER);

        $this->assertSame(self::MASKED_OUTSIDE_NUMBER, $this->contextOf('CoachRoutingService: unauthorized coaching attempt')['from']);
    }

    public function test_an_authorized_coaching_logs_the_caller_masked(): void
    {
        $supervisor = User::factory()->create(['organization_id' => $this->org->id, 'role' => UserRole::SUPERVISOR]);
        $this->extension(self::LONG_EXTENSION, $supervisor);
        $request = Request::create('/api/voice/route', 'POST', [
            'To' => 'spy_abc123def4567890',
            'From' => self::LONG_EXTENSION,
            '_organization_id' => $this->org->id,
        ]);

        OrganizationScope::bypass(fn () => app(CoachRoutingService::class)->tryHandle($request));

        $this->assertSame(self::MASKED_LONG_EXTENSION, $this->contextOf('CoachRoutingService: authorized coaching')['from']);
    }

    public function test_agent_dial_in_logs_the_caller_masked(): void
    {
        $dialInAgent = User::factory()->create(['organization_id' => $this->org->id, 'role' => UserRole::PBX_USER]);
        $this->extension(self::LONG_EXTENSION, $dialInAgent);
        $queue = CallQueue::factory()->create(['organization_id' => $this->org->id, 'name' => 'Support']);
        CallQueueAgent::factory()->create([
            'organization_id' => $this->org->id,
            'call_queue_id' => $queue->id,
            'user_id' => $dialInAgent->id,
        ]);
        Http::fake([
            'http://acd-worker:8084/queue/live' => Http::response([
                'waiting' => [],
                'agents' => [['userId' => (string) $dialInAgent->id, 'state' => 'LOGGED_OUT']],
            ], 200),
            'http://acd-worker:8084/*' => Http::response([], 204),
        ]);

        $request = Request::create('/api/voice/route', 'POST', [
            'From' => self::LONG_EXTENSION,
            '_organization_id' => $this->org->id,
        ]);

        app(QueueAgentDialController::class)->handle($request, $queue->id);

        $this->assertSame(self::MASKED_LONG_EXTENSION, $this->contextOf('QueueAgentDialController: Agent state toggled via dial-in')['from']);
    }
}
