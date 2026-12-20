<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\ExtensionType;
use App\Enums\RingGroupFallbackAction;
use App\Enums\RingGroupStrategy;
use App\Models\CallQueue;
use App\Models\CloudonixSettings;
use App\Models\ConferenceRoom;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\IvrMenu;
use App\Models\Organization;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use App\Scopes\OrganizationScope;
use App\Services\VoiceRouting\Strategies\RingGroupRoutingStrategy;
use App\Services\VoiceRouting\VoiceRoutingManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** T-068a: a sequential ring group's Forward member whose target is a RING_GROUP, IVR, QUEUE or CONFERENCE extension reaches it. */
class ForwardMemberExtensionTypesTest extends TestCase
{
    use RefreshDatabase;

    private const HOP_SKIPPED = 'RingGroupRoutingStrategy: Forward member hop skipped, ring group already on the hop path';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake(['http://acd-worker:8084/*' => Http::response(['position' => 1], 200)]);
        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id, 'domain_name' => 'fme.example.com',
            'domain_requests_api_key' => 'fme-key', 'webhook_base_url' => 'https://example.com',
        ]);
    }

    /** @return array<string, array{0: ExtensionType, 1: string}> */
    public static function reachableTypes(): array
    {
        return [
            'ring group' => [ExtensionType::RING_GROUP, '<Number>1005</Number>'],
            'ivr' => [ExtensionType::IVR, '<Gather'],
            'queue' => [ExtensionType::QUEUE, 'queue-poll'],
            'conference' => [ExtensionType::CONFERENCE, '<Conference'],
        ];
    }

    #[DataProvider('reachableTypes')]
    public function test_a_forward_member_reaches_the_destination_of_its_target_extension(ExtensionType $type, string $expected): void
    {
        $target = $this->targetExtension('3001', $type);
        $group = $this->group('G1', [$this->forwardMember('1001', '3001'), $this->user('1002')]);

        $xml = $this->runGroup($group);

        $this->assertStringContainsString($expected, $xml);
        $this->assertStringNotContainsString('not found', $xml);
        $this->assertStringNotContainsString('<Number>1002</Number>', $xml);
        $this->assertNotNull($target);
    }

    public function test_a_forward_member_pointing_at_its_own_group_skips_to_the_next_member_once(): void
    {
        $group = $this->group('G1', [$this->forwardMember('1001', '3001'), $this->user('1002')]);
        $this->groupExtension('3001', $group);
        $logged = $this->captureLogs();

        $xml = $this->runGroup($group);

        $this->assertStringContainsString('<Number>1002</Number>', $xml);
        $this->assertSingleHopSkip($logged);
    }

    public function test_two_groups_forwarding_to_each_other_end_in_the_first_groups_next_member(): void
    {
        $first = $this->group('G1', [$this->forwardMember('1001', '3002'), $this->user('1002')]);
        $second = $this->group('G2', [$this->forwardMember('1003', '3001'), $this->user('1004')]);
        $this->groupExtension('3001', $first);
        $this->groupExtension('3002', $second);
        $logged = $this->captureLogs();

        $xml = $this->runGroup($first);

        $this->assertStringContainsString('<Number>1002</Number>', $xml);
        $this->assertSingleHopSkip($logged);
    }

    public function test_a_hop_at_a_later_attempt_rings_the_first_member_of_the_other_group(): void
    {
        $other = $this->group('G2', [$this->user('1005'), $this->user('1006')]);
        $this->groupExtension('3002', $other);
        $first = $this->group('G1', [$this->user('1001'), $this->forwardMember('1003', '3002')]);

        $xml = $this->runGroup($first, ['attempt_number' => 1, 'ring_group_id' => $first->id]);

        $this->assertStringContainsString('<Number>1005</Number>', $xml);
    }

    /** @return array<string, array{0: ExtensionType}> */
    public static function unchangedTypes(): array
    {
        return [
            'user' => [ExtensionType::USER],
            'forward' => [ExtensionType::FORWARD],
            'ai assistant' => [ExtensionType::AI_ASSISTANT],
            'ai load balancer' => [ExtensionType::AI_LOAD_BALANCER],
        ];
    }

    #[DataProvider('unchangedTypes')]
    public function test_other_target_types_answer_what_their_own_strategy_answers(ExtensionType $type): void
    {
        $target = $this->targetExtension('3001', $type);
        $group = $this->group('G1', [$this->forwardMember('1001', '3001'), $this->user('1002')]);

        $xml = $this->runGroup($group);

        $direct = OrganizationScope::bypass(fn () => app(VoiceRoutingManager::class)
            ->executeStrategy($type, $this->request(), new DidNumber, ['extension' => $target])->getContent());
        $this->assertSame($direct, $xml);
    }

    public function test_an_inactive_target_extension_skips_to_the_next_member(): void
    {
        $this->groupExtension('3001', $this->group('G2', [$this->user('1005')]))->update(['status' => 'inactive']);
        $group = $this->group('G1', [$this->forwardMember('1001', '3001'), $this->user('1002')]);

        $this->assertStringContainsString('<Number>1002</Number>', $this->runGroup($group));
    }

    public function test_a_target_extension_of_another_organization_skips_to_the_next_member(): void
    {
        $foreign = RingGroup::factory()->create(['organization_id' => Organization::factory()->create()->id]);
        Extension::factory()->create([
            'organization_id' => $foreign->organization_id, 'type' => ExtensionType::RING_GROUP, 'status' => 'active',
            'extension_number' => '3001', 'configuration' => ['ring_group_id' => $foreign->id],
        ]);
        $group = $this->group('G1', [$this->forwardMember('1001', '3001'), $this->user('1002')]);

        $this->assertStringContainsString('<Number>1002</Number>', $this->runGroup($group));
    }

    private function targetExtension(string $number, ExtensionType $type): Extension
    {
        $config = match ($type) {
            ExtensionType::RING_GROUP => ['ring_group_id' => $this->group('G2', [$this->user('1005')])->id],
            ExtensionType::IVR => ['ivr_menu_id' => IvrMenu::factory()->active()->create(['organization_id' => $this->org->id])->id],
            ExtensionType::QUEUE => ['call_queue_id' => CallQueue::factory()->create(['organization_id' => $this->org->id])->id],
            ExtensionType::CONFERENCE => ['conference_room_id' => ConferenceRoom::factory()->create(['organization_id' => $this->org->id])->id],
            ExtensionType::FORWARD => ['forward_to' => '1002'],
            default => [],
        };

        return $this->extension($number, $type, $config);
    }

    private function groupExtension(string $number, RingGroup $group): Extension
    {
        return $this->extension($number, ExtensionType::RING_GROUP, ['ring_group_id' => $group->id]);
    }

    /** @param  list<Extension>  $members */
    private function group(string $name, array $members): RingGroup
    {
        $group = RingGroup::factory()->create([
            'organization_id' => $this->org->id, 'name' => $name, 'strategy' => RingGroupStrategy::SEQUENTIAL,
            'ring_turns' => 1, 'fallback_action' => RingGroupFallbackAction::HANGUP,
        ]);
        foreach ($members as $i => $member) {
            RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $member->id, 'priority' => $i + 1]);
        }

        return $group;
    }

    private function forwardMember(string $number, string $target): Extension
    {
        return $this->extension($number, ExtensionType::FORWARD, ['forward_to' => $target]);
    }

    private function user(string $number): Extension
    {
        return $this->extension($number, ExtensionType::USER);
    }

    /** @param  array<string, mixed>  $config */
    private function extension(string $number, ExtensionType $type, array $config = []): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->org->id, 'type' => $type, 'status' => 'active',
            'extension_number' => $number, 'configuration' => $config,
        ]);
    }

    /** @param  array<string, mixed>  $input */
    private function request(array $input = []): Request
    {
        return Request::create('/voice/route', 'POST', [
            '_organization_id' => $this->org->id, 'CallSid' => 'fme-call', 'Session' => 'fme-session',
            'From' => '1100', 'To' => '1001', ...$input,
        ]);
    }

    /** @param  array<string, mixed>  $input */
    private function runGroup(RingGroup $group, array $input = []): string
    {
        // The webhook controller runs the strategy inside this bypass; the extension lookups need it.
        return OrganizationScope::bypass(fn () => app(RingGroupRoutingStrategy::class)
            ->route($this->request($input), new DidNumber, ['ring_group' => $group])
            ->getContent());
    }

    private function assertSingleHopSkip(\ArrayObject $logged): void
    {
        $levels = array_column($logged->getArrayCopy(), 0);
        $this->assertNotContains('error', $levels);
        $skips = array_filter($logged->getArrayCopy(), fn (array $l) => $l[1] === self::HOP_SKIPPED);
        $this->assertCount(1, $skips);
        $this->assertSame('warning', array_values($skips)[0][0]);
    }

    private function captureLogs(): \ArrayObject
    {
        $logged = new \ArrayObject;
        $spy = Log::spy();
        foreach (['debug', 'info', 'notice', 'warning', 'error'] as $level) {
            $spy->shouldReceive($level)->andReturnUsing(function (string $m, array $c = []) use ($logged, $level) {
                $logged[] = [$level, $m, $c];
            });
        }

        return $logged;
    }
}
