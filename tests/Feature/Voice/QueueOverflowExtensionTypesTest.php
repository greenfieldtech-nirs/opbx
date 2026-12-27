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
use App\Models\QueueCall;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** T-068d: a queue whose overflow fallback is an extension of type RING_GROUP, IVR, QUEUE or CONFERENCE reaches it. */
class QueueOverflowExtensionTypesTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'queue-overflow-ext-api-key-1234567890';

    private const DOMAIN = 'queue-overflow-ext.example.com';

    private const CALL_ID = 'queue-overflow-ext-call';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id, 'domain_name' => self::DOMAIN,
            'domain_requests_api_key' => self::API_KEY, 'webhook_base_url' => 'https://example.com',
        ]);
        Http::fake(['http://acd-worker:8084/*' => Http::response(['action' => 'overflow', 'position' => 1], 200)]);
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
    public function test_overflow_to_an_extension_of_this_type_answers_that_destination(ExtensionType $type, string $expected): void
    {
        $fallback = $this->targetExtension('3001', $type);

        $xml = $this->overflowTo($fallback);

        $this->assertStringContainsString($expected, $xml);
        $this->assertStringNotContainsString('not found', $xml);
        $this->assertStringNotContainsString('No agents available', $xml);
    }

    public function test_overflow_to_a_conference_with_a_pin_asks_for_the_pin_and_does_not_join(): void
    {
        $room = ConferenceRoom::factory()->withPin('4321')->create(['organization_id' => $this->org->id]);
        $fallback = $this->extension('3001', ExtensionType::CONFERENCE, ['conference_room_id' => $room->id]);

        $xml = $this->overflowTo($fallback);

        $this->assertStringContainsString('<Gather', $xml);
        $this->assertStringContainsString('conference PIN', $xml);
        $this->assertStringNotContainsString('<Conference', $xml);
        $this->assertStringNotContainsString('4321', $xml);
    }

    public function test_overflow_to_the_queue_itself_is_refused_without_recursion_or_error_log(): void
    {
        $queue = $this->queue();
        $self = $this->extension('3001', ExtensionType::QUEUE, ['call_queue_id' => $queue->id]);
        $queue->update(['fallback_action' => RingGroupFallbackAction::EXTENSION, 'fallback_extension_id' => $self->id]);
        $this->enter($queue);
        $log = Log::spy();

        $xml = $this->poll($queue);

        $this->assertStringContainsString('No agents available. Goodbye.', $xml);
        $this->assertStringContainsString('<Hangup', $xml);
        $this->assertStringNotContainsString('queue-poll', $xml);
        $log->shouldNotHaveReceived('error');
        Http::assertSentCount(2); // poll decision and dequeue on overflow: the caller is not enqueued again
    }

    public function test_self_queue_overflow_with_a_string_queue_id_is_refused_and_a_second_poll_ends_quietly(): void
    {
        $queue = $this->queue();
        $self = $this->extension('3001', ExtensionType::QUEUE, ['call_queue_id' => (string) $queue->id]);
        $queue->update(['fallback_action' => RingGroupFallbackAction::EXTENSION, 'fallback_extension_id' => $self->id]);
        $this->enter($queue);

        $first = $this->poll($queue);
        $second = $this->poll($queue);

        $this->assertStringContainsString('No agents available. Goodbye.', $first);
        $this->assertStringNotContainsString('queue-poll', $first);
        $this->assertStringNotContainsString('No agents available', $second);
        $this->assertStringContainsString('<Hangup', $second);
        $this->assertSame(0, QueueCall::withoutGlobalScopes()->where('call_queue_id', $queue->id)->whereNull('disposition')->count());
        $this->assertSame(1, QueueCall::withoutGlobalScopes()->where('call_queue_id', $queue->id)->count());
    }

    /** @return array<string, array{0: ExtensionType, 1: array<string, mixed>, 2: string}> */
    public static function unchangedTypes(): array
    {
        return [
            'user dials itself' => [ExtensionType::USER, [], '<Number>3001</Number>'],
            'forward dials its target' => [ExtensionType::FORWARD, ['forward_to' => '1002'], '<Number>1002</Number>'],
        ];
    }

    /** @param  array<string, mixed>  $config */
    #[DataProvider('unchangedTypes')]
    public function test_overflow_to_a_user_or_forward_extension_still_dials_the_user(ExtensionType $type, array $config, string $expected): void
    {
        $this->extension('1002', ExtensionType::USER);
        $fallback = $this->extension('3001', $type, $config);

        $xml = $this->overflowTo($fallback);

        $this->assertStringContainsString($expected, $xml);
    }

    public function test_overflow_to_an_extension_of_another_organization_is_refused(): void
    {
        $foreignOrg = Organization::factory()->create(['status' => 'active']);
        $group = RingGroup::factory()->create(['organization_id' => $foreignOrg->id]);
        $foreign = Extension::factory()->create([
            'organization_id' => $foreignOrg->id, 'type' => ExtensionType::RING_GROUP, 'status' => 'active',
            'extension_number' => '3001', 'configuration' => ['ring_group_id' => $group->id],
        ]);

        $xml = $this->overflowTo($foreign);

        $this->assertStringContainsString('No agents available', $xml);
        $this->assertStringNotContainsString('<Dial', $xml);
    }

    private function overflowTo(Extension $fallback): string
    {
        $queue = $this->queue(['fallback_action' => RingGroupFallbackAction::EXTENSION, 'fallback_extension_id' => $fallback->id]);
        $this->enter($queue);

        return $this->poll($queue);
    }

    /** @param  array<string, mixed>  $attributes */
    private function queue(array $attributes = []): CallQueue
    {
        return CallQueue::factory()->create(['organization_id' => $this->org->id, ...$attributes]);
    }

    private function enter(CallQueue $queue): void
    {
        QueueCall::factory()->create([
            'call_queue_id' => $queue->id, 'organization_id' => $this->org->id,
            'call_id' => self::CALL_ID, 'entered_at' => now(),
        ]);
    }

    private function poll(CallQueue $queue): string
    {
        return $this->postJson(
            route('voice.queue-poll', ['session_data' => json_encode([
                'call_queue_id' => $queue->id, 'call_id' => self::CALL_ID, 'callback_type' => 'queue_poll',
            ])]),
            ['CallSid' => self::CALL_ID, 'CallStatus' => 'in-progress', 'From' => '10000', 'To' => '20001', 'Domain' => self::DOMAIN],
            ['Authorization' => 'Bearer '.self::API_KEY],
        )->assertOk()->getContent();
    }

    private function targetExtension(string $number, ExtensionType $type): Extension
    {
        $config = match ($type) {
            ExtensionType::RING_GROUP => ['ring_group_id' => $this->ringGroupWith('1005')->id],
            ExtensionType::IVR => ['ivr_menu_id' => IvrMenu::factory()->active()->create(['organization_id' => $this->org->id])->id],
            ExtensionType::QUEUE => ['call_queue_id' => $this->queue()->id],
            ExtensionType::CONFERENCE => ['conference_room_id' => ConferenceRoom::factory()->create(['organization_id' => $this->org->id])->id],
        };

        return $this->extension($number, $type, $config);
    }

    private function ringGroupWith(string $memberNumber): RingGroup
    {
        $group = RingGroup::factory()->create([
            'organization_id' => $this->org->id, 'strategy' => RingGroupStrategy::SEQUENTIAL, 'ring_turns' => 1,
        ]);
        $member = $this->extension($memberNumber, ExtensionType::USER);
        RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $member->id, 'priority' => 1]);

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
}
