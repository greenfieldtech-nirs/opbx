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

/** T-068b: a ring group whose fallback is an extension of type RING_GROUP, IVR, QUEUE or CONFERENCE reaches that destination. */
class RingGroupFallbackExtensionTypesTest extends TestCase
{
    use RefreshDatabase;

    private const HANGUP = 'No agents available. Goodbye.';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake(['http://acd-worker:8084/*' => Http::response(['position' => 1], 200)]);
        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id, 'domain_name' => 'rgf.example.com',
            'domain_requests_api_key' => 'rgf-key', 'webhook_base_url' => 'https://example.com',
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
    public function test_a_fallback_extension_of_this_type_reaches_its_destination(ExtensionType $type, string $expected): void
    {
        $target = $this->targetExtension('3001', $type);

        $xml = $this->runGroup($this->emptyGroupFallingBackTo($target));

        $this->assertStringContainsString($expected, $xml);
        $this->assertStringNotContainsString('not found', $xml);
        $this->assertStringNotContainsString(self::HANGUP, $xml);
    }

    public function test_a_fallback_extension_that_is_the_groups_own_ends_in_the_hangup_without_an_error_log(): void
    {
        $group = $this->emptyGroupFallingBackTo(null);
        $own = $this->extension('3001', ExtensionType::RING_GROUP, ['ring_group_id' => $group->id]);
        $group->update(['fallback_extension_id' => $own->id]);
        $levels = $this->captureLogLevels();

        $xml = $this->runGroup($group->fresh());

        $this->assertStringContainsString(self::HANGUP, $xml);
        $this->assertNotContains('error', $levels->getArrayCopy());
    }

    /** @return array<string, array{0: ExtensionType}> */
    public static function unchangedTypes(): array
    {
        return [
            'user' => [ExtensionType::USER],
            'forward' => [ExtensionType::FORWARD],
            'ai assistant' => [ExtensionType::AI_ASSISTANT],
        ];
    }

    #[DataProvider('unchangedTypes')]
    public function test_other_fallback_types_answer_what_their_own_strategy_answers(ExtensionType $type): void
    {
        $target = $this->targetExtension('3001', $type);

        $xml = $this->runGroup($this->emptyGroupFallingBackTo($target));

        $direct = OrganizationScope::bypass(fn () => app(VoiceRoutingManager::class)
            ->executeStrategy($type, $this->request(), new DidNumber, ['extension' => $target])->getContent());
        $this->assertSame($direct, $xml);
    }

    public function test_an_inactive_fallback_extension_ends_in_the_hangup(): void
    {
        $target = $this->targetExtension('3001', ExtensionType::RING_GROUP);
        $target->update(['status' => 'inactive']);

        $this->assertStringContainsString(self::HANGUP, $this->runGroup($this->emptyGroupFallingBackTo($target)));
    }

    public function test_a_fallback_extension_of_another_organization_ends_in_the_hangup(): void
    {
        $foreign = RingGroup::factory()->create(['organization_id' => Organization::factory()->create()->id]);
        $target = Extension::factory()->create([
            'organization_id' => $foreign->organization_id, 'type' => ExtensionType::RING_GROUP, 'status' => 'active',
            'extension_number' => '3001', 'configuration' => ['ring_group_id' => $foreign->id],
        ]);

        $this->assertStringContainsString(self::HANGUP, $this->runGroup($this->emptyGroupFallingBackTo($target)));
    }

    /** Route level: the provider's callback after the only member did not answer; members are exhausted, the fallback extension answers. */
    #[DataProvider('reachableTypes')]
    public function test_the_callback_with_members_exhausted_reaches_the_fallback_extension_destination(ExtensionType $type, string $expected): void
    {
        $target = $this->targetExtension('3001', $type);
        $group = $this->groupWithOneMember('1001', $target);

        $xml = $this->postCallback($group);

        $this->assertStringContainsString($expected, $xml);
        $this->assertStringNotContainsString('not found', $xml);
        $this->assertStringNotContainsString(self::HANGUP, $xml);
    }

    /** T-069 carry: a fallback to another group's extension starts that group at its first member, not at the failed attempt. */
    public function test_the_callback_fallback_to_a_ring_group_extension_starts_that_group_at_its_first_member(): void
    {
        $other = $this->memberGroup();
        RingGroupMember::create(['ring_group_id' => $other->id, 'extension_id' => $this->extension('1006', ExtensionType::USER)->id, 'priority' => 2]);
        $target = $this->extension('3001', ExtensionType::RING_GROUP, ['ring_group_id' => $other->id]);

        $xml = $this->postCallback($this->groupWithOneMember('1001', $target));

        $this->assertStringContainsString('<Number>1005</Number>', $xml);
        $this->assertStringNotContainsString('<Number>1006</Number>', $xml);
    }

    public function test_the_callback_fallback_to_the_groups_own_extension_ends_in_the_hangup(): void
    {
        $group = $this->groupWithOneMember('1001', null);
        $own = $this->extension('3001', ExtensionType::RING_GROUP, ['ring_group_id' => $group->id]);
        $group->update(['fallback_extension_id' => $own->id]);

        $xml = $this->postCallback($group);

        $this->assertStringContainsString(self::HANGUP, $xml);
        $this->assertStringNotContainsString('<Number', $xml);
    }

    private function groupWithOneMember(string $number, ?Extension $fallback): RingGroup
    {
        $group = $this->emptyGroupFallingBackTo($fallback);
        RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $this->extension($number, ExtensionType::USER)->id, 'priority' => 1]);

        return $group;
    }

    private function postCallback(RingGroup $group): string
    {
        $token = 'rgf-'.uniqid();

        return $this->postJson(
            route('voice.ring-group-callback', ['ring_group_id' => $group->id, 'attempt_number' => 1], false),
            [
                'From' => '+15559876543', 'To' => '+12025550111', 'Direction' => 'inbound',
                'CallSid' => $token, 'Session' => $token, 'Domain' => 'rgf.example.com', 'DialCallStatus' => 'no-answer',
            ],
            ['Authorization' => 'Bearer rgf-key', 'Accept' => 'application/xml'],
        )->assertOk()->getContent();
    }

    private function targetExtension(string $number, ExtensionType $type): Extension
    {
        $config = match ($type) {
            ExtensionType::RING_GROUP => ['ring_group_id' => $this->memberGroup()->id],
            ExtensionType::IVR => ['ivr_menu_id' => IvrMenu::factory()->active()->create(['organization_id' => $this->org->id])->id],
            ExtensionType::QUEUE => ['call_queue_id' => CallQueue::factory()->create(['organization_id' => $this->org->id])->id],
            ExtensionType::CONFERENCE => ['conference_room_id' => ConferenceRoom::factory()->create(['organization_id' => $this->org->id])->id],
            ExtensionType::FORWARD => ['forward_to' => '1002'],
            default => [],
        };

        return $this->extension($number, $type, $config);
    }

    /** A group with one member (1005) that rings it. */
    private function memberGroup(): RingGroup
    {
        $group = RingGroup::factory()->create([
            'organization_id' => $this->org->id, 'name' => 'Members', 'strategy' => RingGroupStrategy::SEQUENTIAL,
            'ring_turns' => 1, 'fallback_action' => RingGroupFallbackAction::HANGUP,
        ]);
        RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $this->extension('1005', ExtensionType::USER)->id, 'priority' => 1]);

        return $group;
    }

    /** A group with no members: it falls back at once. */
    private function emptyGroupFallingBackTo(?Extension $fallback): RingGroup
    {
        return RingGroup::factory()->create([
            'organization_id' => $this->org->id, 'name' => 'Empty', 'strategy' => RingGroupStrategy::SEQUENTIAL,
            'ring_turns' => 1, 'fallback_action' => RingGroupFallbackAction::EXTENSION,
            'fallback_extension_id' => $fallback?->id,
        ]);
    }

    /** @param  array<string, mixed>  $config */
    private function extension(string $number, ExtensionType $type, array $config = []): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->org->id, 'type' => $type, 'status' => 'active',
            'extension_number' => $number, 'configuration' => $config,
        ]);
    }

    private function request(): Request
    {
        return Request::create('/voice/route', 'POST', [
            '_organization_id' => $this->org->id, 'CallSid' => 'rgf-call', 'Session' => 'rgf-session',
            'From' => '1100', 'To' => '1001',
        ]);
    }

    private function runGroup(RingGroup $group): string
    {
        // The webhook controller runs the strategy inside this bypass; the extension lookups need it.
        return OrganizationScope::bypass(fn () => app(RingGroupRoutingStrategy::class)
            ->route($this->request(), new DidNumber, ['ring_group' => $group])
            ->getContent());
    }

    private function captureLogLevels(): \ArrayObject
    {
        $levels = new \ArrayObject;
        $spy = Log::spy();
        foreach (['debug', 'info', 'notice', 'warning', 'error'] as $level) {
            $spy->shouldReceive($level)->andReturnUsing(function () use ($levels, $level) {
                $levels[] = $level;
            });
        }

        return $levels;
    }
}
