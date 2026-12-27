<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\ExtensionType;
use App\Enums\RingGroupFallbackAction;
use App\Enums\RingGroupStrategy;
use App\Models\AiAssistantLoadBalancer;
use App\Models\CallQueue;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use App\Services\VoiceRouting\RingGroupConferenceService;
use App\Services\VoiceRouting\RingGroupSwitchCap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** T-076: a call that keeps switching between ring groups across webhooks ends in the normal hangup. */
class RingGroupSwitchCapRouteTest extends TestCase
{
    use RefreshDatabase;

    /** The normal hangup of a group ("No agents available") or of a balancer ("No AI assistants available"). */
    private const HANGUP_PATTERN = '/No (agents|AI assistants) available\. Goodbye\./';

    private Organization $org;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id, 'domain_name' => 'swc.example.com',
            'domain_requests_api_key' => 'swc-key', 'webhook_base_url' => 'https://example.com',
        ]);
        $this->token = 'swc-'.uniqid();
        $legs = 0;
        Http::fake(function (Request $request) use (&$legs) {
            if (! str_contains($request->url(), '/sessions/') && str_ends_with($request->url(), '/application')) {
                return Http::response(['token' => 'leg-tok-'.(++$legs)], 200);
            }

            return Http::response([], 200);
        });
    }

    public function test_two_groups_forwarding_to_each_other_stop_at_the_sixth_switch(): void
    {
        $a = $this->group([$this->extension('1001', ExtensionType::USER), $this->extension('1002', ExtensionType::FORWARD, ['forward_to' => '3002'])]);
        $b = $this->group([$this->extension('1003', ExtensionType::USER), $this->extension('1004', ExtensionType::FORWARD, ['forward_to' => '3001'])]);
        $this->extension('3001', ExtensionType::RING_GROUP, ['ring_group_id' => $a->id]);
        $this->extension('3002', ExtensionType::RING_GROUP, ['ring_group_id' => $b->id]);

        $answers = $this->alternateCallbacks([$a, $b], 6);

        $this->assertStopsOnTheSixthAnswer($answers);
        $this->assertSame(6, $this->switchCount());
    }

    /** @return array<string, array{0: bool}> */
    public static function selfFallbackKinds(): array
    {
        return ['own ring group extension' => [true], 'own ring group id' => [false]];
    }

    #[DataProvider('selfFallbackKinds')]
    public function test_a_simultaneous_group_falling_back_to_itself_stops_after_the_fifth_lap(bool $viaExtension): void
    {
        $group = $this->group([$this->extension('1002', ExtensionType::USER)], RingGroupStrategy::SIMULTANEOUS);
        $own = $this->extension('3001', ExtensionType::RING_GROUP, ['ring_group_id' => $group->id]);
        $group->update($viaExtension
            ? ['fallback_action' => RingGroupFallbackAction::EXTENSION, 'fallback_extension_id' => $own->id]
            : ['fallback_action' => RingGroupFallbackAction::RING_GROUP, 'fallback_ring_group_id' => $group->id]);
        $url = $this->signedFallbackUrl($group);

        $answers = [];
        foreach (range(1, 6) as $ignored) {
            $answers[] = $this->postBody($url, []);
        }

        $this->assertStopsOnTheSixthAnswer($answers);
    }

    public function test_two_groups_falling_back_to_each_other_stop_at_the_sixth_switch(): void
    {
        [$a, $b] = $this->fallbackPair();
        $b->update(['fallback_action' => RingGroupFallbackAction::RING_GROUP, 'fallback_ring_group_id' => $a->id]);

        $answers = $this->alternateCallbacks([$a, $b], 6);

        $this->assertStopsOnTheSixthAnswer($answers);
    }

    /** @return array<string, array{0: bool}> */
    public static function balancerFallbackKinds(): array
    {
        return ['ring group extension' => [true], 'ring group id' => [false]];
    }

    /** A falls back to a balancer that falls back to B, B to a balancer that falls back to A. */
    #[DataProvider('balancerFallbackKinds')]
    public function test_two_groups_looping_through_balancers_stop_at_the_sixth_switch(bool $viaExtension): void
    {
        $a = $this->group([$this->extension('1001', ExtensionType::USER)]);
        $b = $this->group([$this->extension('1002', ExtensionType::USER)]);
        $this->balancerBetween($a, $b, '3001', $viaExtension);
        $this->balancerBetween($b, $a, '3002', $viaExtension);

        $answers = $this->alternateCallbacks([$a, $b], 6);

        $this->assertStopsOnTheSixthAnswer($answers);
    }

    public function test_one_fallback_to_another_group_dials_it_unchanged_and_counts_one(): void
    {
        [$a] = $this->fallbackPair();

        $xml = $this->postRingGroupCallback($a);

        $this->assertStringContainsString('<Number>1005</Number>', $xml);
        $this->assertSame(1, $this->switchCount());
    }

    public function test_a_chain_of_two_switches_still_dials_the_last_group(): void
    {
        [$a, $b] = $this->fallbackPair();
        $c = $this->group([$this->extension('1006', ExtensionType::USER)]);
        $b->update(['fallback_action' => RingGroupFallbackAction::RING_GROUP, 'fallback_ring_group_id' => $c->id]);

        $this->postRingGroupCallback($a);
        $xml = $this->postRingGroupCallback($b);

        $this->assertStringContainsString('<Number>1006</Number>', $xml);
        $this->assertSame(2, $this->switchCount());
    }

    /** A legitimate call: group A falls back to a balancer, that to B, B to C, C to D; three switches, and D rings. */
    public function test_a_legit_call_through_a_balancer_and_two_more_groups_still_connects(): void
    {
        $a = $this->group([$this->extension('1001', ExtensionType::USER)]);
        $b = $this->group([$this->extension('1002', ExtensionType::USER)]);
        $c = $this->group([$this->extension('1003', ExtensionType::USER)]);
        $d = $this->group([$this->extension('1008', ExtensionType::USER)]);
        $this->balancerBetween($a, $b, '3001', false);
        $b->update(['fallback_action' => RingGroupFallbackAction::RING_GROUP, 'fallback_ring_group_id' => $c->id]);
        $c->update(['fallback_action' => RingGroupFallbackAction::RING_GROUP, 'fallback_ring_group_id' => $d->id]);

        $answers = $this->alternateCallbacks([$a, $b, $c], 3);

        $this->assertStringContainsString('<Number>1008</Number>', $answers[2]);
        $this->assertDoesNotMatchRegularExpression(self::HANGUP_PATTERN, implode($answers));
        $this->assertSame(3, $this->switchCount());
    }

    public function test_ring_turns_retries_inside_one_group_never_create_a_counter(): void
    {
        $members = array_map(fn (string $n) => $this->extension($n, ExtensionType::USER), ['1011', '1012', '1013', '1014']);
        $group = $this->group($members, ringTurns: 3);

        foreach (range(1, 12) as $attempt) {
            $this->postRingGroupCallback($group, $attempt);
        }

        $this->assertNull($this->switchCount());
    }

    public function test_a_forward_member_hop_to_a_user_extension_is_not_counted(): void
    {
        $this->extension('3001', ExtensionType::USER);
        $group = $this->group([$this->extension('1001', ExtensionType::USER), $this->extension('1002', ExtensionType::FORWARD, ['forward_to' => '3001'])]);

        $this->postRingGroupCallback($group);

        $this->assertNull($this->switchCount());
    }

    public function test_a_forward_member_to_an_outside_number_is_not_counted(): void
    {
        $group = $this->group([$this->extension('1001', ExtensionType::USER), $this->extension('1002', ExtensionType::FORWARD, ['forward_to' => '+12025550123'])]);

        $this->postRingGroupCallback($group);

        $this->assertNull($this->switchCount());
    }

    public function test_a_second_call_starts_at_zero_after_the_first_was_stopped(): void
    {
        [$a, $b] = $this->fallbackPair();
        $b->update(['fallback_action' => RingGroupFallbackAction::RING_GROUP, 'fallback_ring_group_id' => $a->id]);
        $this->alternateCallbacks([$a, $b], 6);
        $this->token = 'swc-second-'.uniqid();

        $xml = $this->postRingGroupCallback($a);

        $this->assertStringContainsString('<Number>1005</Number>', $xml);
        $this->assertSame(1, $this->switchCount());
    }

    public function test_the_counters_of_two_organizations_never_meet(): void
    {
        Cache::put('ringgroup:switches:'.($this->org->id + 1).':'.$this->token, 5, 3600);
        [$a] = $this->fallbackPair();

        $xml = $this->postRingGroupCallback($a);

        $this->assertStringContainsString('<Number>1005</Number>', $xml);
    }

    public function test_a_stopped_call_logs_the_cap_warning_once_and_no_error(): void
    {
        [$a, $b] = $this->fallbackPair();
        $b->update(['fallback_action' => RingGroupFallbackAction::RING_GROUP, 'fallback_ring_group_id' => $a->id]);
        Log::spy();

        $this->alternateCallbacks([$a, $b], 6);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message) => $message === 'RingGroupSwitchCap: ring group switch cap reached, ending the call')
            ->once();
        Log::shouldNotHaveReceived('error');
    }

    /** T-078: queue Q overflows to group R (not counted here), R falls back to Q; each R to Q hand-over counts. */
    #[DataProvider('queueHandOverKinds')]
    public function test_a_queue_and_a_group_handing_the_call_back_and_forth_stop_at_the_sixth_switch(bool $viaExtension): void
    {
        $queue = CallQueue::factory()->create(['organization_id' => $this->org->id]);
        $group = $this->group([$this->extension('1001', ExtensionType::USER)]);
        $queueExtension = $this->extension('3001', ExtensionType::QUEUE, ['call_queue_id' => $queue->id]);
        $group->update($viaExtension
            ? ['fallback_action' => RingGroupFallbackAction::EXTENSION, 'fallback_extension_id' => $queueExtension->id]
            : ['fallback_action' => RingGroupFallbackAction::CALL_QUEUE, 'fallback_call_queue_id' => $queue->id]);

        $answers = $this->alternateCallbacks([$group], 6);

        $this->assertStopsOnTheSixthAnswer($answers);
        $this->assertSame(6, $this->switchCount());
    }

    /** @return array<string, array{0: bool}> */
    public static function queueHandOverKinds(): array
    {
        return ['queue extension' => [true], 'queue id' => [false]];
    }

    public function test_a_forward_member_hop_to_a_queue_extension_is_counted(): void
    {
        $queue = CallQueue::factory()->create(['organization_id' => $this->org->id]);
        $this->extension('3001', ExtensionType::QUEUE, ['call_queue_id' => $queue->id]);
        $group = $this->group([$this->extension('1001', ExtensionType::USER), $this->extension('1002', ExtensionType::FORWARD, ['forward_to' => '3001'])]);

        $this->postRingGroupCallback($group);

        $this->assertSame(1, $this->switchCount());
    }

    /** CallSid is required on the voice, ring group callback and queue callback requests; Session is optional on all. */
    public function test_one_call_counts_on_one_key_when_a_later_webhook_lacks_the_session(): void
    {
        [$a] = $this->fallbackPair();
        $path = route('voice.ring-group-callback', ['ring_group_id' => $a->id, 'attempt_number' => 1], false);

        $this->postBody($path, ['DialCallStatus' => 'no-answer', 'Session' => 'session-token-1']);
        $this->postBody($path, ['DialCallStatus' => 'no-answer', 'Session' => null]);

        $this->assertSame(2, $this->switchCount());
    }

    public function test_the_call_sid_wins_when_it_differs_from_the_session(): void
    {
        [$a] = $this->fallbackPair();
        $path = route('voice.ring-group-callback', ['ring_group_id' => $a->id, 'attempt_number' => 1], false);

        $this->postBody($path, ['DialCallStatus' => 'no-answer', 'Session' => 'other-session-token']);

        $this->assertSame(1, $this->switchCount());
        $this->assertNull(Cache::get('ringgroup:switches:'.$this->org->id.':other-session-token'));
    }

    public function test_a_switch_without_a_call_id_is_refused_with_a_warning(): void
    {
        Log::spy();

        $allowed = app(RingGroupSwitchCap::class)->allows($this->org->id, new HttpRequest);

        $this->assertFalse($allowed);
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context) => ($context['reason'] ?? null) === 'no_call_id')
            ->once();
    }

    /** @return array{0: RingGroup, 1: RingGroup} A (member 1001) falls back to B (member 1005). */
    private function fallbackPair(): array
    {
        $b = $this->group([$this->extension('1005', ExtensionType::USER)]);
        $a = $this->group([$this->extension('1001', ExtensionType::USER)]);
        $a->update(['fallback_action' => RingGroupFallbackAction::RING_GROUP, 'fallback_ring_group_id' => $b->id]);

        return [$a, $b];
    }

    /** Makes $from fall back to a new balancer whose own fallback is $to, by extension or by ring group id. */
    private function balancerBetween(RingGroup $from, RingGroup $to, string $toExtensionNumber, bool $viaExtension): void
    {
        $toExtension = $this->extension($toExtensionNumber, ExtensionType::RING_GROUP, ['ring_group_id' => $to->id]);
        $balancer = AiAssistantLoadBalancer::factory()->create(['organization_id' => $this->org->id]);
        $balancer->update($viaExtension
            ? ['fallback_action' => RingGroupFallbackAction::EXTENSION, 'fallback_extension_id' => $toExtension->id]
            : ['fallback_action' => RingGroupFallbackAction::RING_GROUP, 'fallback_ring_group_id' => $to->id]);
        $from->update(['fallback_action' => RingGroupFallbackAction::AI_LOAD_BALANCER, 'fallback_ai_load_balancer_id' => $balancer->id]);
    }

    /** @param  list<Extension>  $members */
    private function group(array $members, RingGroupStrategy $strategy = RingGroupStrategy::SEQUENTIAL, int $ringTurns = 1): RingGroup
    {
        $group = RingGroup::factory()->create([
            'organization_id' => $this->org->id, 'strategy' => $strategy,
            'ring_turns' => $ringTurns, 'fallback_action' => RingGroupFallbackAction::HANGUP,
        ]);
        foreach ($members as $i => $member) {
            RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $member->id, 'priority' => $i + 1]);
        }

        return $group;
    }

    /** @param  array<string, mixed>  $config */
    private function extension(string $number, ExtensionType $type, array $config = []): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->org->id, 'type' => $type, 'status' => 'active',
            'extension_number' => $number, 'configuration' => $config,
        ]);
    }

    /**
     * Posts the provider's callback for each group in turn, as the call moves along.
     *
     * @param  list<RingGroup>  $groups
     * @return list<string>
     */
    private function alternateCallbacks(array $groups, int $times): array
    {
        $answers = [];
        for ($i = 0; $i < $times; $i++) {
            $answers[] = $this->postRingGroupCallback($groups[$i % count($groups)]);
        }

        return $answers;
    }

    /** The provider's callback after a member did not answer; by default the first attempt, whose next step is the Forward member or the fallback. */
    private function postRingGroupCallback(RingGroup $group, int $attempt = 1): string
    {
        $path = route('voice.ring-group-callback', ['ring_group_id' => $group->id, 'attempt_number' => $attempt], false);

        return $this->postBody($path, ['DialCallStatus' => 'no-answer']);
    }

    /** @param  array<string, mixed>  $extra */
    private function postBody(string $path, array $extra): string
    {
        return $this->postJson(
            $path,
            ['From' => '+15559876543', 'To' => '+12025550111', 'Direction' => 'inbound',
                'CallSid' => $this->token, 'Session' => $this->token, 'Domain' => 'swc.example.com', ...$extra],
            ['Authorization' => 'Bearer swc-key', 'Accept' => 'application/xml'],
        )->assertOk()->getContent();
    }

    /** The signed URL the service hands the provider when nobody answered a simultaneous group. */
    private function signedFallbackUrl(RingGroup $group): string
    {
        app(RingGroupConferenceService::class)->fallBack($group->id, $this->org->id, $this->token);

        foreach (Http::recorded() as [$request]) {
            if (str_ends_with($request->url(), "/sessions/{$this->token}/application")) {
                return str_replace('https://example.com', '', $request['url']);
            }
        }

        $this->fail('The caller was not switched to the signed fallback URL.');
    }

    /** @param  list<string>  $answers */
    private function assertStopsOnTheSixthAnswer(array $answers): void
    {
        foreach (array_slice($answers, 0, 5) as $index => $answer) {
            $this->assertDoesNotMatchRegularExpression(self::HANGUP_PATTERN, $answer, 'Stopped early, on answer '.($index + 1));
        }
        $this->assertMatchesRegularExpression(self::HANGUP_PATTERN, $answers[5]);
    }

    private function switchCount(): ?int
    {
        return Cache::get('ringgroup:switches:'.$this->org->id.':'.$this->token);
    }
}
