<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\ExtensionType;
use App\Enums\RingGroupFallbackAction;
use App\Models\AiAssistant;
use App\Models\AiAssistantLoadBalancer;
use App\Models\CallQueue;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\QueueCall;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * T-067: the queue poll and the load-balancer follow-through run their fallbacks inside the
 * organization scope bypass, like the other voice webhooks, so a Forward to an internal extension works.
 */
class QueueAlbsScopeBypassTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'queue-albs-bypass-api-key-1234567890';

    private const DOMAIN = 'queue-albs-bypass.example.com';

    private const CALL_ID = 'queue-albs-bypass-call';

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
    }

    public function test_queue_overflow_to_a_forward_extension_dials_the_internal_user_it_names(): void
    {
        $this->extension('1002', ExtensionType::USER);

        $xml = $this->overflowToForward('1002');

        $this->assertStringContainsString('<Dial', $xml);
        $this->assertStringContainsString('1002', $xml);
        $this->assertStringNotContainsString('not found', $xml);
    }

    public function test_queue_overflow_to_a_forward_extension_does_not_reach_a_user_of_another_organization(): void
    {
        $this->extensionOf($this->otherOrganization(), '1002', ExtensionType::USER);

        $xml = $this->overflowToForward('1002');

        // The same answer as any refusal; that the lookup ran and found nothing is pinned by ForwardWhitelistTest's warning tests.
        $this->assertStringContainsString('Forward destination not configured', $xml);
        $this->assertStringNotContainsString('1002', $xml);
        $this->assertStringNotContainsString('<Dial', $xml);
        $this->assertDoesNotMatchRegularExpression('/>\s*1002\s*</', $xml);
    }

    public function test_balancer_follow_through_to_a_group_with_a_forward_member_dials_the_internal_user_it_names(): void
    {
        $this->extension('1002', ExtensionType::USER);

        $xml = $this->followThroughToGroupWithForwardMember('1002', '1003');

        $this->assertStringContainsString('1002', $xml);
        $this->assertStringNotContainsString('1003', $xml);
    }

    public function test_balancer_follow_through_to_a_group_with_a_forward_member_does_not_reach_a_user_of_another_organization(): void
    {
        $this->extensionOf($this->otherOrganization(), '1002', ExtensionType::USER);

        $xml = $this->followThroughToGroupWithForwardMember('1002', '1003');

        $this->assertStringNotContainsString('1002', $xml);
        $this->assertStringContainsString('1003', $xml);
    }

    public function test_queue_overflow_to_a_second_queue_the_call_already_entered_holds_and_keeps_one_queue_call_row(): void
    {
        $second = CallQueue::factory()->create(['organization_id' => $this->org->id]);
        $first = CallQueue::factory()->create([
            'organization_id' => $this->org->id,
            'fallback_action' => RingGroupFallbackAction::CALL_QUEUE,
            'fallback_call_queue_id' => $second->id,
        ]);
        QueueCall::factory()->create([
            'call_queue_id' => $first->id, 'organization_id' => $this->org->id,
            'call_id' => self::CALL_ID, 'entered_at' => now(),
        ]);
        QueueCall::factory()->create([
            'call_queue_id' => $second->id, 'organization_id' => $this->org->id,
            'call_id' => self::CALL_ID, 'entered_at' => now(),
        ]);
        Http::fake(['http://acd-worker:8084/*' => Http::response(['action' => 'overflow'], 200)]);

        $xml = $this->postJson(
            route('voice.queue-poll', ['session_data' => json_encode([
                'call_queue_id' => $first->id, 'call_id' => self::CALL_ID, 'callback_type' => 'queue_poll',
            ])]),
            ['CallSid' => self::CALL_ID, 'CallStatus' => 'in-progress', 'From' => '10000', 'To' => '20001', 'Domain' => self::DOMAIN],
            ['Authorization' => 'Bearer '.self::API_KEY],
        )->assertOk()->getContent();

        $this->assertStringNotContainsString('Goodbye', $xml);
        $this->assertStringNotContainsString('<Hangup', $xml);
        $this->assertSame(1, QueueCall::withoutGlobalScopes()->where('call_queue_id', $second->id)->where('call_id', self::CALL_ID)->count());
    }

    private function overflowToForward(string $forwardTo): string
    {
        $forward = $this->extension('2001', ExtensionType::FORWARD, ['forward_to' => $forwardTo]);
        $queue = CallQueue::factory()->create([
            'organization_id' => $this->org->id,
            'fallback_action' => RingGroupFallbackAction::EXTENSION,
            'fallback_extension_id' => $forward->id,
        ]);
        QueueCall::factory()->create([
            'call_queue_id' => $queue->id, 'organization_id' => $this->org->id,
            'call_id' => self::CALL_ID, 'entered_at' => now(),
        ]);
        Http::fake(['http://acd-worker:8084/*' => Http::response(['action' => 'overflow'], 200)]);

        return $this->postJson(
            route('voice.queue-poll', ['session_data' => json_encode([
                'call_queue_id' => $queue->id, 'call_id' => self::CALL_ID, 'callback_type' => 'queue_poll',
            ])]),
            ['CallSid' => self::CALL_ID, 'CallStatus' => 'in-progress', 'From' => '10000', 'To' => '20001', 'Domain' => self::DOMAIN],
            ['Authorization' => 'Bearer '.self::API_KEY],
        )->assertOk()->getContent();
    }

    private function followThroughToGroupWithForwardMember(string $forwardTo, string $secondMemberNumber): string
    {
        $group = RingGroup::factory()->sequential()->create(['organization_id' => $this->org->id, 'ring_turns' => 1]);
        $forward = $this->extension('2001', ExtensionType::FORWARD, ['forward_to' => $forwardTo]);
        $second = $this->extension($secondMemberNumber, ExtensionType::USER);
        RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $forward->id, 'priority' => 1]);
        RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $second->id, 'priority' => 2]);
        $balancer = AiAssistantLoadBalancer::factory()->create([
            'organization_id' => $this->org->id, 'follow_through' => false,
            'fallback_action' => RingGroupFallbackAction::RING_GROUP, 'fallback_ring_group_id' => $group->id,
        ]);
        $assistant = AiAssistant::factory()->create(['organization_id' => $this->org->id]);

        return $this->postJson(
            route('voice.albs-follow-through', ['albs_id' => $balancer->id, 'current_assistant_id' => $assistant->id]),
            ['CallSid' => self::CALL_ID, 'DialCallStatus' => 'busy', 'From' => '10000', 'To' => '20001', 'Domain' => self::DOMAIN],
            ['Authorization' => 'Bearer '.self::API_KEY],
        )->assertOk()->getContent();
    }

    private function otherOrganization(): Organization
    {
        return Organization::factory()->create(['status' => 'active']);
    }

    /** @param  array<string, mixed>  $config */
    private function extension(string $number, ExtensionType $type, array $config = []): Extension
    {
        return $this->extensionOf($this->org, $number, $type, $config);
    }

    /** @param  array<string, mixed>  $config */
    private function extensionOf(Organization $organization, string $number, ExtensionType $type, array $config = []): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $organization->id, 'type' => $type, 'status' => 'active',
            'extension_number' => $number, 'configuration' => $config,
        ]);
    }
}
