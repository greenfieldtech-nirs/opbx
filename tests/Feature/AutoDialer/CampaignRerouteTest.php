<?php

declare(strict_types=1);

namespace Tests\Feature\AutoDialer;

use App\Enums\CallQueueStrategy;
use App\Enums\ExtensionType;
use App\Enums\QueueCallDisposition;
use App\Enums\RingGroupFallbackAction;
use App\Enums\RingGroupStrategy;
use App\Enums\RoutingDestinationType;
use App\Enums\UserRole;
use App\Http\Controllers\Voice\CampaignRouteController;
use App\Jobs\ExpireRingGroupOfferJob;
use App\Models\CallQueue;
use App\Models\CallQueueAgent;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\QueueCall;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use App\Models\SessionUpdate;
use App\Models\User;
use App\Services\CallQueue\QueueCallLifecycleService;
use App\Services\VoiceRouting\RingGroupConferenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A campaign call detected as voicemail is sent through its ring group or call queue a second time, on
 * the same session: the second pass rings people again and nothing left of the first pass cuts it off.
 */
final class CampaignRerouteTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'reroute-key';

    private const BASE = 'https://hooks.example.com';

    private Organization $org;

    private string $session;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (array_merge(Redis::keys('*rg:*'), Redis::keys('*acd:*')) as $key) {
            Redis::del(str_replace(config('database.redis.options.prefix', ''), '', $key));
        }
        Queue::fake();

        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id,
            'domain_name' => 'reroute.example.com',
            'domain_requests_api_key' => self::API_KEY,
            'webhook_base_url' => self::BASE,
        ]);
        $this->session = Str::random(32);

        $legs = 0;
        Http::fake(function (HttpRequest $request) use (&$legs) {
            if (! str_contains($request->url(), '/sessions/') && str_ends_with($request->url(), '/application')) {
                return Http::response(['token' => 'leg-'.(++$legs)], 200);
            }

            if (str_ends_with($request->url(), '/queue/poll')) {
                return Http::response(['action' => 'dial', 'agents' => [
                    ['userId' => $request['agents'][0]['userId'], 'extensionNumber' => $request['agents'][0]['extensionNumber']],
                ]], 200);
            }

            return Http::response([], 200);
        });
    }

    private function member(string $number): User
    {
        $user = User::factory()->create(['organization_id' => $this->org->id, 'role' => UserRole::PBX_USER]);
        Extension::factory()->create([
            'organization_id' => $this->org->id, 'user_id' => $user->id, 'type' => ExtensionType::USER,
            'status' => 'active', 'extension_number' => $number,
        ]);

        return $user;
    }

    private function ringGroup(): RingGroup
    {
        $this->member('1005');
        $this->member('1006');
        $this->member('1009');
        $extensions = Extension::withoutGlobalScopes()->pluck('id', 'extension_number');

        $group = RingGroup::factory()->create([
            'organization_id' => $this->org->id,
            'strategy' => RingGroupStrategy::SIMULTANEOUS,
            'timeout' => 25,
            'fallback_action' => RingGroupFallbackAction::EXTENSION,
            'fallback_extension_id' => $extensions['1009'],
        ]);
        foreach (['1005', '1006'] as $i => $number) {
            RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $extensions[$number], 'priority' => $i + 1]);
        }

        return $group;
    }

    private function queue(bool $conference = false): CallQueue
    {
        $queue = CallQueue::factory()->create([
            'organization_id' => $this->org->id,
            'moh_recording_id' => null,
            'immediate_connect' => true,
            'conference_ring_all' => $conference,
            'strategy' => $conference ? CallQueueStrategy::RING_ALL : CallQueueStrategy::ROUND_ROBIN,
        ]);
        CallQueueAgent::factory()->create([
            'organization_id' => $this->org->id, 'call_queue_id' => $queue->id, 'user_id' => $this->member('1001')->id,
        ]);

        return $queue;
    }

    /** The answered campaign call fetching the campaign route, on the caller's session. */
    private function campaignPass(RoutingDestinationType $type, int $id, bool $rerouted = false): string
    {
        $url = CampaignRouteController::signedUrl($this->org->id, $type, $id, $rerouted ? $this->session : null);

        return $this->fetchCampaignRoute($url, ['CallSid' => $this->session]);
    }

    /** @param array<string, mixed> $callSid */
    private function fetchCampaignRoute(string $url, array $callSid): string
    {
        return $this->post(substr($url, strlen(self::BASE)), $callSid + [
            'From' => '+15550000001', 'To' => '+15550000002', 'Direction' => 'outbound-api',
            'Session' => $this->session, 'Domain' => 'reroute.example.com',
        ])->assertOk()->getContent();
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function foreignCallSids(): array
    {
        return [
            'another call' => [['CallSid' => 'another-call']],
            'missing' => [[]],
            'array' => [['CallSid' => ['a']]],
        ];
    }

    /** @param array<string, mixed> $callSid */
    #[DataProvider('foreignCallSids')]
    public function test_a_reroute_url_works_only_for_the_call_it_was_signed_for(array $callSid): void
    {
        $queue = $this->queue();
        $this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id);
        $this->dialedAgentAnswers();
        $url = CampaignRouteController::signedUrl($this->org->id, RoutingDestinationType::CALL_QUEUE, $queue->id, $this->session);

        $xml = $this->fetchCampaignRoute($url, $callSid);

        $this->assertStringContainsString('<Hangup', $xml);
        $this->assertStringNotContainsString('<Dial', $xml);
        $this->assertNotNull($this->queueCall()->answered_at);
        $this->assertSame(1, QueueCall::withoutGlobalScopes()->count());
        $this->assertSame(0, $this->sent('/events', fn (HttpRequest $r) => $r['type'] === 'requeue'));
    }

    public function test_queue_first_dial_callback_is_stale_even_within_the_same_second(): void
    {
        $this->freezeSecond();
        $queue = $this->queue();
        $first = $this->dialActionUrl($this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id));
        $this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id, rerouted: true);

        $xml = $this->dialEnds($first, 'canceled', 0);

        $this->assertStringContainsString('/voice/queue-poll', $xml);
        $this->assertNotNull(Redis::get('acd:dial:'.$this->session));
        $this->assertNull(Redis::get('acd:dialresult:'.$this->session));
    }

    public function test_queue_first_agent_leg_ending_after_the_second_claim_keeps_the_new_winner(): void
    {
        $queue = $this->queue(conference: true);
        $this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id);
        $this->legAnswers(1);
        $this->post($this->callerSwitchUrl(), ['CallSid' => $this->session, 'Domain' => 'reroute.example.com'])
            ->assertOk()->assertSee('<Conference', false);
        $this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id, rerouted: true);
        $this->legAnswers(2);

        $this->sessionEnds('leg-1');

        $this->assertNotNull($this->queueCall()->answered_at);
        $this->assertNotNull(Redis::get('acd:confwinner:'.$this->session));
    }

    private function callerSwitchUrl(): string
    {
        [$request] = Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), "/sessions/{$this->session}/application"))->first();

        return substr($request['url'], strlen(self::BASE));
    }

    /** @return array<int, string> the member/agent-connect URL of every originated leg, keyed by leg number */
    private function legUrls(): array
    {
        $urls = [];
        foreach (Http::recorded() as [$request]) {
            if (! str_contains($request->url(), '/sessions/') && str_ends_with($request->url(), '/application')) {
                $urls[count($urls) + 1] = substr($request['url'], strlen(self::BASE));
            }
        }

        return $urls;
    }

    private function legAnswers(int $leg): string
    {
        return $this->post($this->legUrls()[$leg], [
            'CallSid' => 'leg-'.$leg, 'Session' => 'leg-'.$leg, 'Domain' => 'reroute.example.com',
        ])->assertOk()->getContent();
    }

    private function sessionEnds(string $token): void
    {
        app(QueueCallLifecycleService::class)->handleSessionEnd($this->org->id, null, 'completed', 'deleted', $token, now()->getTimestampMs());
    }

    private function sent(string $suffix, ?callable $where = null): int
    {
        return Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), $suffix) && ($where === null || $where($r)))->count();
    }

    private function callerSwitches(): int
    {
        return $this->sent("/sessions/{$this->session}/application");
    }

    private function endedSessions(): array
    {
        $ended = [];
        foreach (Http::recorded() as [$request]) {
            if ($request->method() === 'DELETE') {
                $ended[] = basename($request->url());
            }
        }
        sort($ended);

        return $ended;
    }

    private function queueCall(): QueueCall
    {
        return QueueCall::withoutGlobalScopes()->where('call_id', $this->session)->sole();
    }

    /** The agent of a <Dial> queue picks up: a second leg shows up on the caller's session. */
    private function dialedAgentAnswers(): void
    {
        app(QueueCallLifecycleService::class)->handleSessionUpdate(SessionUpdate::factory()->create([
            'organization_id' => $this->org->id,
            'session_token' => $this->session,
            'call_ids' => ['sip-caller', 'sip-agent'],
            'status' => 'connected',
        ]));
        $this->assertNotNull($this->queueCall()->answered_at);
    }

    public function test_ring_group_answered_call_rings_again_and_the_first_legs_late_end_is_ignored(): void
    {
        $group = $this->ringGroup();
        $this->campaignPass(RoutingDestinationType::RING_GROUP, $group->id);
        $this->assertStringContainsString('<Conference', $this->legAnswers(1));

        $this->campaignPass(RoutingDestinationType::RING_GROUP, $group->id, rerouted: true);
        $this->sessionEnds('leg-1');

        $this->assertSame(0, $this->callerSwitches());
        $this->assertStringContainsString('<Conference', $this->legAnswers(3));
    }

    public function test_ring_group_still_ringing_ends_the_first_legs_when_it_rings_again(): void
    {
        $group = $this->ringGroup();
        $this->campaignPass(RoutingDestinationType::RING_GROUP, $group->id);

        $this->campaignPass(RoutingDestinationType::RING_GROUP, $group->id, rerouted: true);

        $this->assertSame(['leg-1', 'leg-2'], $this->endedSessions());
        $this->sessionEnds('leg-1');
        $this->sessionEnds('leg-2');
        $this->assertSame(0, $this->callerSwitches());
        $this->assertStringContainsString('<Hangup', $this->legAnswers(1));
        $this->assertStringContainsString('<Conference', $this->legAnswers(4));
    }

    public function test_first_rounds_ring_timeout_does_not_end_the_second_round(): void
    {
        $group = $this->ringGroup();
        $this->campaignPass(RoutingDestinationType::RING_GROUP, $group->id);
        $this->campaignPass(RoutingDestinationType::RING_GROUP, $group->id, rerouted: true);
        [$first, $second] = Queue::pushed(ExpireRingGroupOfferJob::class)->all();

        $first->handle(app(RingGroupConferenceService::class));
        $this->assertSame(0, $this->callerSwitches());

        $second->handle(app(RingGroupConferenceService::class));
        $this->assertSame(1, $this->callerSwitches());
    }

    public function test_queue_answered_call_is_offered_to_an_agent_again(): void
    {
        $queue = $this->queue();
        $this->assertStringContainsString('<Dial', $this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id));
        $this->dialedAgentAnswers();

        $xml = $this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id, rerouted: true);

        $this->assertStringContainsString('<Dial', $xml);
        $this->assertStringContainsString('1001', $xml);
        $call = $this->queueCall();
        $this->assertNull($call->answered_at);
        $this->assertNull($call->agent_user_id);
        $this->assertNull($call->disposition);
        $this->assertSame(1, $this->sent('/events', fn (HttpRequest $r) => $r['type'] === 'requeue'));
    }

    public function test_queue_first_agent_leg_ending_late_keeps_the_caller(): void
    {
        $queue = $this->queue(conference: true);
        $this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id);
        $this->legAnswers(1);
        $this->assertNotNull($this->queueCall()->answered_at);

        $this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id, rerouted: true);
        $this->assertCount(2, $this->legUrls());
        $this->sessionEnds('leg-1');

        $this->assertNull($this->queueCall()->disposition);
        $this->assertStringContainsString('<Pause', $this->legAnswers(2));
        $this->assertNotNull($this->queueCall()->answered_at);
    }

    /** The <Dial> action URL Cloudonix calls when that dial ends. */
    private function dialActionUrl(string $xml): string
    {
        $this->assertSame(1, preg_match('/<Dial[^>]* action="([^"]+)"/', $xml, $match), $xml);

        return substr(html_entity_decode($match[1], ENT_QUOTES | ENT_XML1), strlen(self::BASE));
    }

    private function dialEnds(string $actionUrl, string $status, int $mediaSeconds): string
    {
        return $this->postJson($actionUrl, [
            'CallSid' => $this->session, 'Session' => $this->session, 'Domain' => 'reroute.example.com',
            'From' => '+15550000001', 'To' => '+15550000002', 'CallStatus' => $status, 'DialMediaDuration' => (string) $mediaSeconds,
        ], ['Authorization' => 'Bearer '.self::API_KEY])->assertOk()->getContent();
    }

    /** The first <Dial> is still ringing when the call is re-routed; the switch cancels it. */
    public function test_queue_first_dial_callback_without_media_leaves_the_second_offer_alone(): void
    {
        $queue = $this->queue();
        $first = $this->dialActionUrl($this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id));
        $this->travel(20)->seconds();
        $this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id, rerouted: true);

        $this->dialEnds($first, 'canceled', 0);

        $this->assertNotNull(Redis::get('acd:dial:'.$this->session), 'second offer marker removed');
        $this->assertNull(Redis::get('acd:dialresult:'.$this->session), 'second offer marked failed');
        $this->assertSame(0, $this->sent('/events', fn (HttpRequest $r) => $r['type'] === 'dial_failed'));
        $this->assertSame(2, $this->sent('/queue/poll'), 'a third offer was made');
    }

    /** The first <Dial> had bridged; its callback arrives after the second offer was made. */
    public function test_queue_first_dial_callback_with_media_does_not_hang_up_the_second_pass(): void
    {
        $queue = $this->queue();
        $first = $this->dialActionUrl($this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id));
        $this->dialedAgentAnswers();
        $this->travel(20)->seconds();
        $this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id, rerouted: true);

        $xml = $this->dialEnds($first, 'completed', 8);

        $this->assertStringNotContainsString('<Hangup', $xml);
        $this->assertNull(Redis::get('acd:dialresult:'.$this->session), 'second offer marked answered');
    }

    /** A repeated 'connected' update for the old agent leg may mark the new wait; a failed dial undoes it. */
    public function test_queue_stale_connected_update_does_not_strand_the_caller_when_the_second_dial_fails(): void
    {
        $queue = $this->queue();
        $this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id);
        $this->dialedAgentAnswers();
        $second = $this->dialActionUrl($this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id, rerouted: true));
        $this->dialedAgentAnswers();

        $xml = $this->dialEnds($second, 'no-answer', 0);

        // Offered again (a <Dial> ends with its own <Hangup/>, so look for the dial).
        $this->assertStringContainsString('<Dial', $xml);
        $this->assertNull($this->queueCall()->answered_at);
        $this->assertNull($this->queueCall()->disposition);
    }

    /** The first pass's bridge result must not turn an unanswered second wait into an answered call. */
    public function test_queue_caller_leaving_the_second_wait_counts_as_abandoned(): void
    {
        $queue = $this->queue(conference: true);
        $this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id);
        $this->legAnswers(1);
        $this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id, rerouted: true);

        app(QueueCallLifecycleService::class)->handleCdr($this->org->id, ['session' => [
            'token' => $this->session,
            'callAnswerTime' => now()->subMinute()->getTimestampMs(),
            'callEndTime' => now()->addSeconds(5)->getTimestampMs(),
        ]]);

        $this->assertSame(QueueCallDisposition::ABANDONED, $this->queueCall()->disposition);
    }

    public function test_webhook_retry_of_the_first_pass_does_not_restart_the_wait(): void
    {
        $queue = $this->queue();
        $this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id);
        $this->dialedAgentAnswers();

        $xml = $this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id);

        $this->assertStringNotContainsString('<Dial', $xml);
        $this->assertNotNull($this->queueCall()->answered_at);
        $this->assertSame(0, $this->sent('/events', fn (HttpRequest $r) => $r['type'] === 'requeue'));
    }

    public function test_webhook_retry_of_the_second_pass_does_not_restart_the_wait_again(): void
    {
        $queue = $this->queue();
        $this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id);
        $this->dialedAgentAnswers();
        $this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id, rerouted: true);
        $this->dialedAgentAnswers();

        $this->campaignPass(RoutingDestinationType::CALL_QUEUE, $queue->id, rerouted: true);

        $this->assertNotNull($this->queueCall()->answered_at);
        $this->assertSame(1, $this->sent('/events', fn (HttpRequest $r) => $r['type'] === 'requeue'));
    }
}
