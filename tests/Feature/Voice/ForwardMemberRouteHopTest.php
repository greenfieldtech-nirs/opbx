<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\ExtensionType;
use App\Enums\RingGroupFallbackAction;
use App\Enums\RingGroupStrategy;
use App\Models\CallQueue;
use App\Models\CloudonixSettings;
use App\Models\ConferenceRoom;
use App\Models\Extension;
use App\Models\IvrMenu;
use App\Models\Organization;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** T-068a: a Forward member's hop to an IVR, queue or conference, reached through the real ring-group callback route. */
class ForwardMemberRouteHopTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake(['http://acd-worker:8084/*' => Http::response(['position' => 1], 200)]);
        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id, 'domain_name' => 'fmr.example.com',
            'domain_requests_api_key' => 'fmr-key', 'webhook_base_url' => 'https://example.com',
        ]);
    }

    /** @return array<string, array{0: ExtensionType, 1: string}> */
    public static function hopTypes(): array
    {
        return [
            'ivr' => [ExtensionType::IVR, '<Gather'],
            'queue' => [ExtensionType::QUEUE, 'queue-poll'],
            'conference' => [ExtensionType::CONFERENCE, '<Conference'],
        ];
    }

    #[DataProvider('hopTypes')]
    public function test_the_callback_after_a_no_answer_hops_a_forward_member_to_its_target_destination(ExtensionType $type, string $expected): void
    {
        $config = match ($type) {
            ExtensionType::IVR => ['ivr_menu_id' => IvrMenu::factory()->active()->create(['organization_id' => $this->org->id])->id],
            ExtensionType::QUEUE => ['call_queue_id' => CallQueue::factory()->create(['organization_id' => $this->org->id])->id],
            default => ['conference_room_id' => ConferenceRoom::factory()->create(['organization_id' => $this->org->id])->id],
        };
        $this->extension('3001', $type, $config);
        $group = $this->group([$this->extension('1001', ExtensionType::USER), $this->extension('1002', ExtensionType::FORWARD, ['forward_to' => '3001'])]);

        $xml = $this->postCallback($group);

        $this->assertStringContainsString($expected, $xml);
        $this->assertStringNotContainsString('not found', $xml);
    }

    public function test_the_callback_with_a_forward_member_pointing_at_its_own_group_ends_in_hangup(): void
    {
        $group = $this->group([$this->extension('1001', ExtensionType::USER), $this->extension('1002', ExtensionType::FORWARD, ['forward_to' => '3001'])]);
        $this->extension('3001', ExtensionType::RING_GROUP, ['ring_group_id' => $group->id]);

        $xml = $this->postCallback($group);

        $this->assertStringContainsString('<Hangup', $xml);
        $this->assertStringNotContainsString('<Number', $xml);
    }

    /** Team-lead decision 2026-12-20: a broken target answers the manager's error CXML, as a direct call to that extension does. */
    public function test_a_forward_member_pointing_at_a_ring_group_extension_with_no_ring_group_answers_the_error_cxml(): void
    {
        $this->extension('3001', ExtensionType::RING_GROUP, ['ring_group_id' => 999999]);
        $group = $this->group([$this->extension('1001', ExtensionType::USER), $this->extension('1002', ExtensionType::FORWARD, ['forward_to' => '3001']), $this->extension('1003', ExtensionType::USER)]);

        $xml = $this->postCallback($group);

        $this->assertStringContainsString('Ring group not found', $xml);
        $this->assertStringContainsString('<Hangup', $xml);
        $this->assertStringNotContainsString('<Number>1003</Number>', $xml);
    }

    /** G1 hops to G2; G2 exhausts and falls back to G1; G1 hops to G2 again: every webhook ends on its own, no recursion. */
    public function test_a_hop_and_a_fallback_between_two_groups_end_each_webhook(): void
    {
        $g2 = $this->group([$this->extension('1005', ExtensionType::USER)]);
        $this->extension('3002', ExtensionType::RING_GROUP, ['ring_group_id' => $g2->id]);
        $g1 = $this->group([$this->extension('1001', ExtensionType::USER), $this->extension('1002', ExtensionType::FORWARD, ['forward_to' => '3002'])]);
        $this->extension('3001', ExtensionType::RING_GROUP, ['ring_group_id' => $g1->id]);
        $g2->update(['fallback_action' => RingGroupFallbackAction::RING_GROUP, 'fallback_ring_group_id' => $g1->id]);

        $first = $this->postCallback($g1);
        $second = $this->postCallback($g2);
        $third = $this->postCallback($g1);

        $this->assertStringContainsString('<Number>1005</Number>', $first);
        $this->assertStringContainsString('<Number>1001</Number>', $second);
        $this->assertStringContainsString('<Number>1005</Number>', $third);
    }

    /** @param  list<Extension>  $members */
    private function group(array $members): RingGroup
    {
        $group = RingGroup::factory()->create([
            'organization_id' => $this->org->id, 'strategy' => RingGroupStrategy::SEQUENTIAL,
            'ring_turns' => 1, 'fallback_action' => RingGroupFallbackAction::HANGUP,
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

    /** The provider's callback after member 1 did not answer: the next attempt is the Forward member. */
    private function postCallback(RingGroup $group): string
    {
        $token = 'fmr-'.uniqid();

        return $this->postJson(
            route('voice.ring-group-callback', ['ring_group_id' => $group->id, 'attempt_number' => 1], false),
            [
                'From' => '+15559876543', 'To' => '+12025550111', 'Direction' => 'inbound',
                'CallSid' => $token, 'Session' => $token, 'Domain' => 'fmr.example.com', 'DialCallStatus' => 'no-answer',
            ],
            ['Authorization' => 'Bearer fmr-key', 'Accept' => 'application/xml'],
        )->assertOk()->getContent();
    }
}
