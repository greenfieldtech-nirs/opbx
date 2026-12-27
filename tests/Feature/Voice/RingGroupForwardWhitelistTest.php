<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\ExtensionType;
use App\Enums\RingGroupFallbackAction;
use App\Enums\RingGroupStrategy;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use App\Scopes\OrganizationScope;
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

/** T-059b: a ring-group Forward member is rung only when the forward policy allows its target. */
class RingGroupForwardWhitelistTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'rg-forward-key';

    private const NUMBER = '+12025550123';

    private Organization $org;

    private DidNumber $did;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id,
            'domain_name' => 'rgf.example.com',
            'domain_requests_api_key' => self::API_KEY,
            'webhook_base_url' => 'https://example.com',
        ]);
        $this->did = DidNumber::factory()->create(['organization_id' => $this->org->id, 'phone_number' => '+12025550101', 'status' => 'active']);
    }

    public function test_sequential_forward_member_with_no_rule_is_skipped_for_the_next_member(): void
    {
        $group = $this->group(RingGroupStrategy::SEQUENTIAL, self::NUMBER);
        $logged = $this->captureLogs();

        $xml = $this->sequentialAttempt($group);

        $this->assertStringContainsString('<Number>1002</Number>', $xml);
        $this->assertStringNotContainsString('12025550123', $xml);
        $this->assertSingleSkipWarning($logged);
    }

    public function test_sequential_forward_member_with_a_rule_is_dialed_with_the_action_callback(): void
    {
        $this->whitelistUs();
        $group = $this->group(RingGroupStrategy::SEQUENTIAL, self::NUMBER);

        $xml = $this->sequentialAttempt($group);

        $this->assertStringContainsString('<Number>'.self::NUMBER.'</Number>', $xml);
        $this->assertStringContainsString('ring-group', $xml);
        $this->assertStringEndsWith('</Dial><Pause length="3"/><Hangup/></Response>', trim(preg_replace('/>\s+</', '><', $xml)));
    }

    public function test_sequential_forward_member_with_a_bare_number_and_a_rule_is_dialed_with_a_plus(): void
    {
        $this->whitelistUs();
        $group = $this->group(RingGroupStrategy::SEQUENTIAL, '12025550123');

        $xml = $this->sequentialAttempt($group);

        $this->assertStringContainsString('<Number>'.self::NUMBER.'</Number>', $xml);
    }

    public function test_an_inbound_call_to_a_sequential_group_dials_a_bare_member_number_with_a_plus(): void
    {
        $this->whitelistUs();
        $this->group(RingGroupStrategy::SEQUENTIAL, '12025550123');

        $this->assertStringContainsString('<Number>'.self::NUMBER.'</Number>', $this->callArrives());
    }

    public function test_simultaneous_forward_member_with_a_bare_number_and_a_rule_is_offered_with_a_plus(): void
    {
        $this->whitelistUs();
        $this->group(RingGroupStrategy::SIMULTANEOUS, '12025550123');
        $this->fakeCloudonix();

        $this->callArrives();

        $this->assertEqualsCanonicalizing(['1002', self::NUMBER], $this->offeredDestinations());
    }

    public function test_sequential_forward_member_with_a_bare_number_and_no_rule_is_skipped(): void
    {
        $group = $this->group(RingGroupStrategy::SEQUENTIAL, '12025550123');

        $xml = $this->sequentialAttempt($group);

        $this->assertStringContainsString('<Number>1002</Number>', $xml);
        $this->assertStringNotContainsString('12025550123', $xml);
    }

    public function test_simultaneous_forward_member_with_a_bare_number_and_no_rule_is_left_out(): void
    {
        $this->group(RingGroupStrategy::SIMULTANEOUS, '12025550123');
        $this->fakeCloudonix();

        $this->callArrives();

        $this->assertSame(['1002'], $this->offeredDestinations());
    }

    /** @return array<string, array{0: string}> */
    public static function undialableTargets(): array
    {
        return ['sip uri' => ['sip:1001@gateway.example.com'], 'sips uri' => ['sips:1001@gateway.example.com'], 'leading zero' => ['02025550123'], 'short plus' => ['+123456'], 'rule matched but spaced' => ['20 2555 0123']];
    }

    #[DataProvider('undialableTargets')]
    public function test_sequential_forward_member_with_an_undialable_target_is_skipped_even_with_rules(string $target): void
    {
        $this->whitelistUs();
        OutboundWhitelist::factory()->create(['organization_id' => $this->org->id, 'destination_country' => 'EG', 'destination_prefix' => null, 'outbound_trunk_name' => 't', 'status' => 'active']);
        $group = $this->group(RingGroupStrategy::SEQUENTIAL, $target);

        $xml = $this->sequentialAttempt($group);

        $this->assertStringContainsString('<Number>1002</Number>', $xml);
        $this->assertStringNotContainsString('2025550123', $xml);
        $this->assertStringNotContainsString('gateway.example.com', $xml);
    }

    public function test_sequential_skipped_last_member_goes_to_the_fallback(): void
    {
        $group = $this->group(RingGroupStrategy::SEQUENTIAL, self::NUMBER, withUser: false);

        $xml = $this->sequentialAttempt($group);

        $this->assertStringContainsString('1009', $xml);
        $this->assertStringNotContainsString('12025550123', $xml);
    }

    public function test_simultaneous_forward_member_with_no_rule_is_left_out_of_the_offer(): void
    {
        $this->group(RingGroupStrategy::SIMULTANEOUS, self::NUMBER);
        $this->fakeCloudonix();
        $logged = $this->captureLogs();

        $this->callArrives();

        $this->assertSame(['1002'], $this->offeredDestinations());
        $this->assertSingleSkipWarning($logged);
    }

    public function test_simultaneous_with_only_a_refused_forward_member_makes_no_request_and_falls_back(): void
    {
        $this->group(RingGroupStrategy::SIMULTANEOUS, self::NUMBER, withUser: false);
        $this->fakeCloudonix();

        $xml = $this->callArrives();

        $this->assertSame([], $this->offeredDestinations());
        $this->assertStringContainsString('1009', $xml);
    }

    public function test_simultaneous_with_a_rule_offers_both_members(): void
    {
        $this->whitelistUs();
        $this->group(RingGroupStrategy::SIMULTANEOUS, self::NUMBER);
        $this->fakeCloudonix();

        $this->callArrives();

        $this->assertEqualsCanonicalizing(['1002', self::NUMBER], $this->offeredDestinations());
    }

    public function test_simultaneous_forward_member_to_an_active_user_extension_is_still_offered(): void
    {
        $this->extension('1003', ExtensionType::USER);
        $this->group(RingGroupStrategy::SIMULTANEOUS, '1003');
        $this->fakeCloudonix();

        $this->callArrives();

        $this->assertEqualsCanonicalizing(['1002', '1003'], $this->offeredDestinations());
    }

    public function test_sequential_forward_member_to_an_active_user_extension_still_routes_without_a_rule(): void
    {
        $this->extension('1003', ExtensionType::USER);
        $group = $this->group(RingGroupStrategy::SEQUENTIAL, '1003');
        $logged = $this->captureLogs();

        $xml = $this->sequentialAttempt($group);

        $this->assertStringContainsString('<Number>1003</Number>', $xml);
        $this->assertNoSkipWarning($logged);
    }

    public function test_sequential_forward_member_to_a_ring_group_extension_is_not_skipped_without_a_rule(): void
    {
        $this->extension('1003', ExtensionType::RING_GROUP);
        $group = $this->group(RingGroupStrategy::SEQUENTIAL, '1003');
        $logged = $this->captureLogs();

        $xml = $this->sequentialAttempt($group);

        $this->assertStringNotContainsString('<Number>1002</Number>', $xml);
        $this->assertNoSkipWarning($logged);
    }

    public function test_sequential_forward_member_to_another_organizations_extension_is_neither_dialed_nor_routed(): void
    {
        Extension::factory()->create([
            'organization_id' => Organization::factory()->create()->id, 'type' => ExtensionType::USER,
            'status' => 'active', 'extension_number' => '1003',
        ]);
        $group = $this->group(RingGroupStrategy::SEQUENTIAL, '1003');

        $xml = $this->sequentialAttempt($group);

        $this->assertStringNotContainsString('<Number>1003</Number>', $xml);
        $this->assertStringContainsString('<Number>1002</Number>', $xml);
    }

    public function test_simultaneous_forward_member_to_another_organizations_extension_is_left_out(): void
    {
        Extension::factory()->create([
            'organization_id' => Organization::factory()->create()->id, 'type' => ExtensionType::USER,
            'status' => 'active', 'extension_number' => '1003',
        ]);
        $this->group(RingGroupStrategy::SIMULTANEOUS, '1003');
        $this->fakeCloudonix();

        $this->callArrives();

        $this->assertSame(['1002'], $this->offeredDestinations());
    }

    #[DataProvider('undialableTargets')]
    public function test_simultaneous_forward_member_with_an_undialable_target_is_left_out_even_with_rules(string $target): void
    {
        $this->whitelistUs();
        OutboundWhitelist::factory()->create(['organization_id' => $this->org->id, 'destination_country' => 'EG', 'destination_prefix' => null, 'outbound_trunk_name' => 't', 'status' => 'active']);
        $this->group(RingGroupStrategy::SIMULTANEOUS, $target);
        $this->fakeCloudonix();

        $this->callArrives();

        $this->assertSame(['1002'], $this->offeredDestinations());
    }

    private function group(RingGroupStrategy $strategy, string $forwardTo, bool $withUser = true): RingGroup
    {
        $group = RingGroup::factory()->create([
            'organization_id' => $this->org->id,
            'strategy' => $strategy,
            'ring_turns' => 1,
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

    private function sequentialAttempt(RingGroup $group): string
    {
        $request = Request::create('/voice/route', 'POST', ['_organization_id' => $this->org->id]);

        // The webhook controller runs the strategy inside this bypass; the extension lookup needs it.
        return OrganizationScope::bypass(fn () => app(RingGroupRoutingStrategy::class)
            ->route($request, new DidNumber, ['ring_group' => $group])
            ->getContent());
    }

    private function whitelistUs(): void
    {
        OutboundWhitelist::factory()->create([
            'organization_id' => $this->org->id, 'destination_country' => 'US', 'destination_prefix' => null,
            'outbound_trunk_name' => 'trunk-us', 'status' => 'active',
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
        $token = 'rgf-'.uniqid();
        Redis::del('rg:'.$token);

        return $this->postJson(route('voice.route'), [
            'From' => '+15559876543', 'To' => '+12025550101', 'Direction' => 'inbound',
            'CallSid' => $token, 'Session' => $token, 'Domain' => 'rgf.example.com',
        ], ['Authorization' => 'Bearer '.self::API_KEY, 'Accept' => 'application/xml'])->assertOk()->getContent();
    }

    /** @return list<string> */
    private function offeredDestinations(): array
    {
        $destinations = [];
        foreach (Http::recorded() as [$request]) {
            if (! str_contains($request->url(), '/sessions/') && str_ends_with($request->url(), '/application')) {
                $destinations[] = $request['destination'];
            }
        }

        return $destinations;
    }

    private function assertNoSkipWarning(\ArrayObject $logged): void
    {
        $skips = array_filter($logged->getArrayCopy(), fn (array $line) => $line[0] === 'warning' && str_starts_with($line[1], 'Forward skipped'));
        $this->assertSame([], array_values($skips));
    }

    private function assertSingleSkipWarning(\ArrayObject $logged): void
    {
        $lines = $logged->getArrayCopy();
        $warnings = array_values(array_filter($lines, fn (array $line) => $line[0] === 'warning' && str_starts_with($line[1], 'Forward skipped')));
        $this->assertCount(1, $warnings);
        $this->assertSame('ring_group_member', $warnings[0][2]['source']);
        $this->assertSame('***0123', $warnings[0][2]['forward_to']);
        foreach ($lines as $line) {
            $this->assertStringNotContainsString('12025550123', json_encode($line));
        }
    }

    /** Records every log line as [level, message, context]. */
    private function captureLogs(): \ArrayObject
    {
        $logged = new \ArrayObject;
        $spy = Log::spy();
        foreach (['debug', 'info', 'notice', 'warning', 'error'] as $level) {
            $spy->shouldReceive($level)->andReturnUsing(
                function (string $message, array $context = []) use ($logged, $level) {
                    $logged[] = [$level, $message, $context];
                }
            );
        }

        return $logged;
    }
}
