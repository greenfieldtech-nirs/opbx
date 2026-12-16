<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\ExtensionType;
use App\Enums\RingGroupFallbackAction;
use App\Enums\RingGroupStrategy;
use App\Models\CallTrackingCampaign;
use App\Models\CallTrackingNumber;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use App\Services\VoiceRouting\Strategies\RingGroupRoutingStrategy;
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
        return ['upper case' => ['SIP:1001@gw.example.com'], 'mixed sips' => ['SiPs:1001@gw.example.com']];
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
        $group = $this->ringGroup(RingGroupStrategy::SEQUENTIAL, '2025550123');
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
        foreach ($logged as $line) {
            $this->assertStringNotContainsString('2025550123', json_encode($line));
        }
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
