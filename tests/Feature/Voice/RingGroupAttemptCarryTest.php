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
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Sequential attempt numbering through the real ring group callback route:
 * a fallback group starts at its own first member, and a refused member does not end the group early.
 */
final class RingGroupAttemptCarryTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'rg-carry-key';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id,
            'domain_name' => 'rg.example.com',
            'domain_requests_api_key' => self::API_KEY,
            'webhook_base_url' => 'https://example.com',
        ]);
        DidNumber::factory()->create(['organization_id' => $this->org->id, 'phone_number' => '+12025550111', 'status' => 'active']);
    }

    private function extension(string $number, ExtensionType $type = ExtensionType::USER): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->org->id, 'type' => $type, 'status' => 'active',
            'extension_number' => $number, 'configuration' => [],
        ]);
    }

    /** @param  list<Extension>  $members */
    private function group(array $members, array $attributes = []): RingGroup
    {
        $group = RingGroup::factory()->create($attributes + [
            'organization_id' => $this->org->id,
            'strategy' => RingGroupStrategy::SEQUENTIAL,
            'ring_turns' => 1,
        ]);
        foreach ($members as $i => $member) {
            RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $member->id, 'priority' => $i + 1]);
        }

        return $group;
    }

    private function noAnswerCallback(RingGroup $group, int $attemptNumber): string
    {
        $token = Str::random(32);

        return $this->postJson(
            route('voice.ring-group-callback', ['ring_group_id' => $group->id, 'attempt_number' => $attemptNumber], false),
            [
                'From' => '+15559876543', 'To' => '+12025550111', 'Direction' => 'inbound',
                'CallSid' => $token, 'Session' => $token, 'Domain' => 'rg.example.com',
                'DialCallStatus' => 'no-answer',
            ],
            ['Authorization' => 'Bearer '.self::API_KEY, 'Accept' => 'application/xml'],
        )->assertOk()->getContent();
    }

    /** The 4-digit extension the first <Dial> in the answer rings. */
    private function firstDial(string $xml): string
    {
        $this->assertMatchesRegularExpression('#<Dial[^>]*>\s*(?:<[^>]+>)?\s*(\d{4})#', $xml, 'no Dial in: '.$xml);
        preg_match('#<Dial[^>]*>\s*(?:<[^>]+>)?\s*(\d{4})#', $xml, $m);

        return $m[1];
    }

    /** @return array<string, array{int}> */
    public static function fallbackGroupSizes(): array
    {
        return ['B has 3 members' => [3], 'B has 2 members' => [2]];
    }

    #[DataProvider('fallbackGroupSizes')]
    public function test_fallback_group_starts_at_its_first_member_after_the_previous_group_is_used_up(int $bMembers): void
    {
        $bExtensions = array_map(fn (int $i) => $this->extension('300'.$i), range(1, $bMembers));
        $groupB = $this->group($bExtensions, ['fallback_action' => RingGroupFallbackAction::EXTENSION, 'fallback_extension_id' => $this->extension('1009')->id]);
        $groupA = $this->group(
            [$this->extension('2001'), $this->extension('2002')],
            ['fallback_action' => RingGroupFallbackAction::RING_GROUP, 'fallback_ring_group_id' => $groupB->id],
        );

        // A rang m1 (callback 1) and m2 (callback 2): the callback after m2 sends the call on to B.
        $this->assertSame('3001', $this->firstDial($this->noAnswerCallback($groupA, 2)));
    }

    public function test_refused_member_does_not_end_a_group_with_more_ring_turns_left(): void
    {
        // c is a Forward member without a destination: it is refused and the group moves on.
        $group = $this->group(
            [$this->extension('4001'), $this->extension('4002'), $this->extension('4003', ExtensionType::FORWARD)],
            ['ring_turns' => 2, 'fallback_action' => RingGroupFallbackAction::EXTENSION, 'fallback_extension_id' => $this->extension('1009')->id],
        );

        // Callback after b (attempt 2) picks c, which is refused: turn 2 starts at a (attempt 3).
        $this->assertSame('4001', $this->firstDial($this->noAnswerCallback($group, 2)));
    }

    public function test_whitelist_refused_member_does_not_end_a_group_with_more_ring_turns_left(): void
    {
        // No whitelist rule exists, so the outside number of c is refused by the dial gate.
        $group = $this->group(
            [$this->extension('5001'), $this->extension('5002'), $this->forwardTo('5003', '+442071230123')],
            ['ring_turns' => 2, 'fallback_action' => RingGroupFallbackAction::EXTENSION, 'fallback_extension_id' => $this->extension('1009')->id],
        );

        $xml = $this->noAnswerCallback($group, 2);

        $this->assertSame('5001', $this->firstDial($xml));
        $this->assertStringNotContainsString('442071230123', $xml);
    }

    public function test_all_members_refused_falls_back_within_one_request(): void
    {
        $group = $this->group(
            [$this->forwardTo('6001', '+442071230123'), $this->forwardTo('6002', '+442071230124')],
            ['ring_turns' => 2, 'fallback_action' => RingGroupFallbackAction::EXTENSION, 'fallback_extension_id' => $this->extension('1009')->id],
        );

        $xml = $this->noAnswerCallback($group, 0);

        $this->assertSame('1009', $this->firstDial($xml));
        $this->assertStringNotContainsString('4420712301', $xml);
    }

    public function test_simultaneous_fallback_group_rings_its_members_after_a_forward_member_callback(): void
    {
        $groupB = $this->group(
            [$this->extension('7101'), $this->extension('7102')],
            ['strategy' => RingGroupStrategy::SIMULTANEOUS, 'fallback_action' => RingGroupFallbackAction::EXTENSION, 'fallback_extension_id' => $this->extension('1009')->id],
        );
        $groupA = $this->group(
            [$this->extension('7001'), $this->forwardTo('7002', '+12025550199')],
            ['fallback_action' => RingGroupFallbackAction::RING_GROUP, 'fallback_ring_group_id' => $groupB->id],
        );
        $token = Str::random(32);
        Queue::fake();
        Http::fake(fn () => Http::response(['token' => 'leg-'.Str::random(8)], 200));

        // The callback after A's Forward member carries callback_type=ring_group_fallback (getRingGroupCallbackUrl).
        $xml = $this->postJson(
            route('voice.ring-group-callback', [
                'ring_group_id' => $groupA->id,
                'attempt_number' => 2,
                'session_data' => json_encode(['ring_group_id' => $groupA->id, 'attempt_number' => 2, 'callback_type' => 'ring_group_fallback']),
            ], false),
            [
                'From' => '+15559876543', 'To' => '+12025550111', 'Direction' => 'inbound',
                'CallSid' => $token, 'Session' => $token, 'Domain' => 'rg.example.com',
                'DialCallStatus' => 'no-answer',
            ],
            ['Authorization' => 'Bearer '.self::API_KEY, 'Accept' => 'application/xml'],
        )->assertOk()->getContent();

        $this->assertStringContainsString('<Conference', $xml, 'B did not ring its members: '.$xml);
    }

    private function forwardTo(string $number, string $target): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->org->id, 'type' => ExtensionType::FORWARD, 'status' => 'active',
            'extension_number' => $number, 'configuration' => ['forward_to' => $target],
        ]);
    }
}
