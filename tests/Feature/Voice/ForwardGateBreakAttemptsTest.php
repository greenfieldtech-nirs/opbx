<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\ExtensionType;
use App\Enums\RingGroupFallbackAction;
use App\Enums\RingGroupStrategy;
use App\Models\AiAssistantLoadBalancer;
use App\Models\CallTrackingCampaign;
use App\Models\CallTrackingNumber;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use App\Scopes\OrganizationScope;
use App\Services\VoiceRouting\OutboundRoutingService;
use App\Services\VoiceRouting\Strategies\RingGroupRoutingStrategy;
use App\Services\VoiceRouting\VoiceRoutingManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** T-059b test-engineer break attempts: odd forms of a forward target on the three dial paths. */
class ForwardGateBreakAttemptsTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'fgb-key';

    private Organization $org;

    private DidNumber $did;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id, 'domain_name' => 'fgb.example.com',
            'domain_requests_api_key' => self::API_KEY, 'webhook_base_url' => 'https://example.com',
        ]);
        $this->did = DidNumber::factory()->create(['organization_id' => $this->org->id, 'phone_number' => '+12025550101', 'status' => 'active']);
    }

    /** @return array<string, array{0: string}> */
    public static function oddSipForms(): array
    {
        return ['upper case' => ['SIP:1001@gw.example.com'], 'mixed sips' => ['SiPs:1001@gw.example.com'], 'leading space' => [' sip:1001@gw.example.com'], 'leading tab' => ["\tsip:1001@gw.example.com"]];
    }

    #[DataProvider('oddSipForms')]
    public function test_simultaneous_offer_never_carries_a_sip_form(string $target): void
    {
        $this->ringGroup(RingGroupStrategy::SIMULTANEOUS, $target);
        $this->fakeCloudonix();

        $this->callArrives();

        $this->assertSame(['1002'], $this->offered());
    }

    #[DataProvider('oddSipForms')]
    public function test_sequential_never_dials_a_sip_form(string $target): void
    {
        $group = $this->ringGroup(RingGroupStrategy::SEQUENTIAL, $target);

        $xml = app(RingGroupRoutingStrategy::class)
            ->route(Request::create('/voice/route', 'POST', ['_organization_id' => $this->org->id]), new DidNumber, ['ring_group' => $group])
            ->getContent();

        $this->assertStringNotContainsStringIgnoringCase('sip:', $xml);
        $this->assertStringNotContainsStringIgnoringCase('sips:', $xml);
    }

    #[DataProvider('oddSipForms')]
    public function test_call_tracking_never_dials_a_sip_form(string $target): void
    {
        $campaign = CallTrackingCampaign::factory()->forwardTo($target)->create(['organization_id' => $this->org->id]);
        $did = DidNumber::factory()->create([
            'organization_id' => $this->org->id, 'phone_number' => '+14155551234', 'status' => 'active',
            'routing_type' => 'call_tracking', 'routing_config' => ['call_tracking_campaign_id' => $campaign->id],
        ]);
        CallTrackingNumber::factory()->create(['organization_id' => $this->org->id, 'call_tracking_campaign_id' => $campaign->id, 'did_number_id' => $did->id, 'status' => 'active']);

        $xml = $this->postJson(route('voice.route'), [
            'From' => '+19875550111', 'To' => '+14155551234', 'Direction' => 'inbound',
            'CallSid' => 'CA'.md5(uniqid()), 'Domain' => 'fgb.example.com',
        ], ['Authorization' => 'Bearer '.self::API_KEY, 'Accept' => 'application/xml'])->assertOk()->getContent();

        $this->assertStringNotContainsStringIgnoringCase('sip:', $xml);
        $this->assertStringNotContainsStringIgnoringCase('sips:', $xml);
    }

    public function test_simultaneous_unicode_digit_target_is_not_offered(): void
    {
        $this->ringGroup(RingGroupStrategy::SIMULTANEOUS, "\u{0662}\u{0660}\u{0662}\u{0665}\u{0665}\u{0665}\u{0665}\u{0660}\u{0661}\u{0662}\u{0663}");
        $this->fakeCloudonix();

        $this->callArrives();

        $this->assertSame(['1002'], $this->offered());
    }

    public function test_another_organizations_rule_does_not_allow_the_forward(): void
    {
        $other = Organization::factory()->create(['status' => 'active']);
        OutboundWhitelist::factory()->create(['organization_id' => $other->id, 'destination_country' => 'US', 'destination_prefix' => null, 'outbound_trunk_name' => 't', 'status' => 'active']);
        $this->ringGroup(RingGroupStrategy::SIMULTANEOUS, '+12025550123');
        $this->fakeCloudonix();

        $this->callArrives();

        $this->assertSame(['1002'], $this->offered());
    }

    public function test_inactive_rule_does_not_allow_the_forward(): void
    {
        OutboundWhitelist::factory()->create(['organization_id' => $this->org->id, 'destination_country' => 'US', 'destination_prefix' => null, 'outbound_trunk_name' => 't', 'status' => 'inactive']);
        $this->ringGroup(RingGroupStrategy::SIMULTANEOUS, '+12025550123');
        $this->fakeCloudonix();

        $this->callArrives();

        $this->assertSame(['1002'], $this->offered());
    }

    public function test_every_member_refused_in_a_sequential_group_ends_at_the_fallback_without_a_loop(): void
    {
        $group = $this->ringGroup(RingGroupStrategy::SEQUENTIAL, '+12025550123', withUser: false);
        $second = $this->extension('1003', ExtensionType::FORWARD, ['forward_to' => '+12025550124']);
        RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $second->id, 'priority' => 2]);

        $xml = app(RingGroupRoutingStrategy::class)
            ->route(Request::create('/voice/route', 'POST', ['_organization_id' => $this->org->id]), new DidNumber, ['ring_group' => $group])
            ->getContent();

        $this->assertStringContainsString('1009', $xml);
        $this->assertStringNotContainsString('1202555012', $xml);
    }

    public function test_sequential_rule_matched_non_strict_target_logs_only_masked_numbers(): void
    {
        OutboundWhitelist::factory()->create(['organization_id' => $this->org->id, 'destination_country' => 'EG', 'destination_prefix' => null, 'outbound_trunk_name' => 't', 'status' => 'active']);
        $group = $this->ringGroup(RingGroupStrategy::SEQUENTIAL, '20 2555 0123');
        $logged = new \ArrayObject;
        $spy = Log::spy();
        foreach (['debug', 'info', 'notice', 'warning', 'error'] as $level) {
            $spy->shouldReceive($level)->andReturnUsing(function (string $m, array $c = []) use ($logged, $level) {
                $logged[] = [$level, $m, $c];
            });
        }

        $xml = app(RingGroupRoutingStrategy::class)
            ->route(Request::create('/voice/route', 'POST', ['_organization_id' => $this->org->id]), new DidNumber, ['ring_group' => $group])
            ->getContent();

        $this->assertStringContainsString('<Number>1002</Number>', $xml);
        // The rule matched (no refusal): the member was skipped because no extension has this value.
        $this->assertContains('RingGroupRoutingStrategy: Forward destination extension not found', array_column($logged->getArrayCopy(), 1));
        foreach ($logged as $line) {
            foreach (['20 2555 0123', '2025550123', '25550123'] as $secret) {
                $this->assertStringNotContainsString($secret, json_encode($line));
            }
        }
    }

    /** @return array<string, array{0: string}> */
    public static function refusedRawForms(): array
    {
        return [
            'short code with no extension' => ['911'],
            'feature code' => ['*72'],
            'user at host' => ['user@gw.example'],
            'tel uri' => ['tel:1001'],
            'trailing newline' => ["1001\n"],
            'full-width digits' => ["\u{FF11}\u{FF10}\u{FF10}\u{FF13}"],
        ];
    }

    #[DataProvider('refusedRawForms')]
    public function test_simultaneous_offer_leaves_out_a_form_that_is_not_an_extension_number(string $target): void
    {
        $this->extension('1003', ExtensionType::USER);
        $this->ringGroup(RingGroupStrategy::SIMULTANEOUS, $target);
        $this->fakeCloudonix();

        $this->callArrives();

        $this->assertSame(['1002'], $this->offered());
    }

    #[DataProvider('refusedRawForms')]
    public function test_call_tracking_answers_unavailable_for_a_form_that_is_not_an_extension_number(string $target): void
    {
        $this->extension('1003', ExtensionType::USER);

        $this->assertStringNotContainsString('<Dial', $this->campaignCall($target));
    }

    /** @return array<string, array{0: ExtensionType, 1: string, 2: bool}> */
    public static function unusableExtensions(): array
    {
        return [
            'inactive user' => [ExtensionType::USER, 'inactive', false],
            'forward type' => [ExtensionType::FORWARD, 'active', false],
            'other organization' => [ExtensionType::USER, 'active', true],
        ];
    }

    #[DataProvider('unusableExtensions')]
    public function test_an_unusable_extension_is_neither_offered_nor_dialed(ExtensionType $type, string $status, bool $otherOrganization): void
    {
        $organization = $otherOrganization ? Organization::factory()->create(['status' => 'active']) : $this->org;
        Extension::factory()->create(['organization_id' => $organization->id, 'type' => $type, 'status' => $status, 'extension_number' => '1003']);
        $this->ringGroup(RingGroupStrategy::SIMULTANEOUS, '1003');
        $this->fakeCloudonix();

        $this->callArrives();

        $this->assertSame(['1002'], $this->offered());
        $this->assertStringNotContainsString('<Dial', $this->campaignCall('1003'));
    }

    public function test_an_active_user_extension_is_offered_and_dialed_without_a_rule(): void
    {
        $this->extension('1003', ExtensionType::USER);
        $this->ringGroup(RingGroupStrategy::SIMULTANEOUS, '1003');
        $this->fakeCloudonix();

        $this->callArrives();

        $this->assertEqualsCanonicalizing(['1002', '1003'], $this->offered());
        $this->assertStringContainsString('<Dial', $this->campaignCall('1003'));
    }

    public function test_a_group_that_falls_back_to_itself_answers_hangup(): void
    {
        $group = $this->loopGroup('2001');
        $group->update(['fallback_ring_group_id' => $group->id]);
        $this->fakeCloudonix();

        $xml = $this->callArrives();

        $this->assertStringContainsString('<Hangup', $xml);
    }

    public function test_two_groups_that_fall_back_to_each_other_answer_hangup(): void
    {
        $first = $this->loopGroup('2001');
        $second = $this->loopGroup('2002');
        $first->update(['fallback_ring_group_id' => $second->id]);
        $second->update(['fallback_ring_group_id' => $first->id]);
        $this->fakeCloudonix();

        $xml = $this->callArrives();

        $this->assertStringContainsString('<Hangup', $xml);
    }

    public function test_a_fallback_chain_to_a_group_that_can_ring_still_rings_it(): void
    {
        $first = $this->loopGroup('2001');
        $second = $this->loopGroup('2002', ringable: true);
        $first->update(['fallback_ring_group_id' => $second->id]);
        $this->fakeCloudonix();

        $this->callArrives();

        $this->assertSame(['1002'], $this->offered());
    }

    public function test_a_group_that_falls_back_through_a_load_balancer_to_itself_answers_hangup(): void
    {
        $group = $this->loopGroup('2001');
        $this->fallBackThroughLoadBalancerTo($group, $group);
        $this->fakeCloudonix();

        $this->assertStringContainsString('<Hangup', $this->callArrives());
    }

    /** The ring-group strategy has no group to ring from an extension destination, so it answers hangup on its own; the visited-group guard is not what ends this one. */
    public function test_a_fallback_to_an_extension_of_type_ring_group_answers_hangup(): void
    {
        $group = $this->loopGroup('2001');
        $extension = $this->extension('2003', ExtensionType::RING_GROUP, ['ring_group_id' => $group->id]);
        $group->update(['fallback_action' => RingGroupFallbackAction::EXTENSION, 'fallback_extension_id' => $extension->id]);
        $this->fakeCloudonix();

        $this->assertStringContainsString('<Hangup', $this->callArrives());
    }

    public function test_a_chain_of_two_groups_and_a_load_balancer_that_returns_to_the_first_answers_hangup(): void
    {
        $first = $this->loopGroup('2001');
        $second = $this->loopGroup('2002');
        $first->update(['fallback_ring_group_id' => $second->id]);
        $this->fallBackThroughLoadBalancerTo($second, $first);
        $this->fakeCloudonix();

        $this->assertStringContainsString('<Hangup', $this->callArrives());
    }

    /** Calls handleFallback directly: the guard lets the first fallback of a not-yet-visited group through. The real routes are in RingGroupFallbackRouteLoopTest. */
    public function test_handle_fallback_follows_a_first_self_fallback_once_before_the_guard_ends_it(): void
    {
        $group = RingGroup::factory()->create([
            'organization_id' => $this->org->id, 'strategy' => RingGroupStrategy::SEQUENTIAL, 'ring_turns' => 1,
            'fallback_action' => RingGroupFallbackAction::RING_GROUP,
        ]);
        $group->update(['fallback_ring_group_id' => $group->id]);
        RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $this->extension('1002', ExtensionType::USER)->id, 'priority' => 1]);
        $request = Request::create('/voice/ring-group-fallback', 'POST', ['_organization_id' => $this->org->id, 'CallSid' => 'gate-call-1']);

        $xml = OrganizationScope::bypass(fn () => app(RingGroupRoutingStrategy::class)->handleFallback($group->fresh(), $request))->getContent();

        $this->assertStringContainsString('<Number>1002</Number>', $xml);
    }

    public function test_a_failed_whitelist_lookup_dials_nothing_for_a_sequential_member(): void
    {
        $this->failWhitelistLookups();
        $this->ringGroup(RingGroupStrategy::SEQUENTIAL, '+12025550123');
        $this->fakeCloudonix();

        $xml = $this->callArrives();

        $this->assertStringNotContainsString('<Dial', $xml);
        $this->assertStringNotContainsString('12025550123', $xml);
        $this->assertSame([], $this->offered());
    }

    public function test_a_failed_whitelist_lookup_offers_no_raw_value_for_simultaneous_members(): void
    {
        $this->failWhitelistLookups();
        $this->extension('1003', ExtensionType::USER);
        $group = $this->ringGroup(RingGroupStrategy::SIMULTANEOUS, '+12025550123');
        foreach ([['1004', '+12025550124'], ['1005', '1003']] as $i => [$number, $target]) {
            $member = $this->extension($number, ExtensionType::FORWARD, ['forward_to' => $target]);
            RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $member->id, 'priority' => $i + 3]);
        }
        $this->fakeCloudonix();

        $xml = $this->callArrives();

        $this->assertStringNotContainsString('12025550123', $xml);
        $this->assertStringNotContainsString('12025550124', $xml);
        foreach (Http::recorded() as [$request]) {
            $this->assertStringNotContainsString('1202555012', json_encode($request->data()));
        }
    }

    public function test_a_failed_whitelist_lookup_dials_nothing_for_a_call_tracking_forward(): void
    {
        $this->failWhitelistLookups();

        $xml = $this->campaignCall('+12025550123');

        $this->assertStringNotContainsString('<Dial', $xml);
        $this->assertStringNotContainsString('12025550123', $xml);
    }

    /**
     * A matching US rule exists, so only the failing lookup can keep the numbers from being dialed. Call it first in a
     * test: the voice routing manager is built in setUp with the real lookup, so it is dropped here and rebuilt.
     */
    private function failWhitelistLookups(): void
    {
        OutboundWhitelist::factory()->create(['organization_id' => $this->org->id, 'destination_country' => 'US', 'destination_prefix' => null, 'outbound_trunk_name' => 't', 'status' => 'active']);
        $this->app->forgetInstance(VoiceRoutingManager::class);
        $this->partialMock(OutboundRoutingService::class, fn ($mock) => $mock->shouldReceive('findOutboundWhitelistEntry')->atLeast()->once()->andThrow(new \RuntimeException('lookup unavailable')));
    }

    /** Makes $from fall back to a load balancer with no assistants, which in turn falls back to $to. */
    private function fallBackThroughLoadBalancerTo(RingGroup $from, RingGroup $to): void
    {
        $balancer = AiAssistantLoadBalancer::factory()->withFallbackRingGroup($to)->create(['organization_id' => $this->org->id]);
        $from->update(['fallback_action' => RingGroupFallbackAction::AI_LOAD_BALANCER, 'fallback_ai_load_balancer_id' => $balancer->id]);
    }

    /** A simultaneous group whose only Forward member is refused (no rule), falling back to a ring group. */
    private function loopGroup(string $forwardNumber, bool $ringable = false): RingGroup
    {
        $group = RingGroup::factory()->create([
            'organization_id' => $this->org->id, 'strategy' => RingGroupStrategy::SIMULTANEOUS, 'ring_turns' => 1,
            'fallback_action' => RingGroupFallbackAction::RING_GROUP,
        ]);
        $members = [$this->extension($forwardNumber, ExtensionType::FORWARD, ['forward_to' => '+12025550123'])];
        if ($ringable) {
            $members[] = $this->extension('1002', ExtensionType::USER);
        }
        foreach ($members as $i => $member) {
            RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $member->id, 'priority' => $i + 1]);
        }
        $this->did->update(['routing_type' => 'ring_group', 'routing_config' => ['ring_group_id' => $group->id]]);

        return $group;
    }

    private function campaignCall(string $target): string
    {
        $campaign = CallTrackingCampaign::factory()->forwardTo($target)->create(['organization_id' => $this->org->id]);
        $did = DidNumber::factory()->create([
            'organization_id' => $this->org->id, 'phone_number' => '+14155551234', 'status' => 'active',
            'routing_type' => 'call_tracking', 'routing_config' => ['call_tracking_campaign_id' => $campaign->id],
        ]);
        CallTrackingNumber::factory()->create(['organization_id' => $this->org->id, 'call_tracking_campaign_id' => $campaign->id, 'did_number_id' => $did->id, 'status' => 'active']);

        return $this->postJson(route('voice.route'), [
            'From' => '+19875550111', 'To' => '+14155551234', 'Direction' => 'inbound',
            'CallSid' => 'CA'.md5(uniqid()), 'Domain' => 'fgb.example.com',
        ], ['Authorization' => 'Bearer '.self::API_KEY, 'Accept' => 'application/xml'])->assertOk()->getContent();
    }

    private function ringGroup(RingGroupStrategy $strategy, string $forwardTo, bool $withUser = true): RingGroup
    {
        $group = RingGroup::factory()->create([
            'organization_id' => $this->org->id, 'strategy' => $strategy, 'ring_turns' => 1,
            'fallback_action' => RingGroupFallbackAction::EXTENSION,
            'fallback_extension_id' => $this->extension('1009', ExtensionType::USER)->id,
        ]);
        $members = [$this->extension('1001', ExtensionType::FORWARD, ['forward_to' => $forwardTo])];
        if ($withUser) {
            $members[] = $this->extension('1002', ExtensionType::USER);
        }
        foreach ($members as $i => $extension) {
            RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $extension->id, 'priority' => $i + 1]);
        }
        $this->did->update(['routing_type' => 'ring_group', 'routing_config' => ['ring_group_id' => $group->id]]);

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

    private function fakeCloudonix(): void
    {
        $legs = 0;
        Http::fake(function (HttpRequest $request) use (&$legs) {
            if (! str_contains($request->url(), '/sessions/') && str_ends_with($request->url(), '/application')) {
                return Http::response(['token' => 'leg-tok-'.(++$legs)], 200);
            }

            return Http::response([], 200);
        });
    }

    private function callArrives(): string
    {
        $token = 'fgb-'.uniqid();
        Redis::del('rg:'.$token);

        return $this->postJson(route('voice.route'), [
            'From' => '+15559876543', 'To' => '+12025550101', 'Direction' => 'inbound',
            'CallSid' => $token, 'Session' => $token, 'Domain' => 'fgb.example.com',
        ], ['Authorization' => 'Bearer '.self::API_KEY, 'Accept' => 'application/xml'])->assertOk()->getContent();
    }

    /** @return list<string> */
    private function offered(): array
    {
        $destinations = [];
        foreach (Http::recorded() as [$request]) {
            if (! str_contains($request->url(), '/sessions/') && str_ends_with($request->url(), '/application')) {
                $destinations[] = $request['destination'];
            }
        }

        return $destinations;
    }
}
