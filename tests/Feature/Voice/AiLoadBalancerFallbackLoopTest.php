<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\ExtensionType;
use App\Enums\RingGroupFallbackAction;
use App\Models\AiAssistantLoadBalancer;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** T-065: a load balancer reached again by its own fallbacks within one webhook ends in a hangup. */
class AiLoadBalancerFallbackLoopTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'albs-loop-requests-api-key-1234567890';

    private const DOMAIN = 'albs-loop.example.com';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id, 'domain_name' => self::DOMAIN,
            'domain_requests_api_key' => self::API_KEY, 'webhook_base_url' => 'https://example.com',
        ]);
    }

    public function test_a_balancer_falling_back_to_an_extension_that_points_to_itself_answers_hangup(): void
    {
        $balancer = $this->balancerWithoutAssistant();
        $entry = $this->balancerExtension('3001', $balancer);
        $balancer->update(['fallback_action' => RingGroupFallbackAction::EXTENSION, 'fallback_extension_id' => $entry->id]);
        Log::spy();

        $xml = $this->dial('3001');

        $this->assertStringContainsString('<Hangup', $xml);
        $this->assertStringNotContainsString('<Dial', $xml);
        Log::shouldHaveReceived('warning')
            ->with('AiLoadBalancerRoutingStrategy: Fallback reached again in one request, hanging up', ['ai_load_balancer_id' => $balancer->id])
            ->once();
    }

    public function test_a_sequential_group_whose_forward_member_reaches_a_balancer_that_falls_back_to_the_group_answers_hangup(): void
    {
        $group = RingGroup::factory()->sequential()->create(['organization_id' => $this->org->id, 'ring_turns' => 1]);
        $balancer = $this->balancerWithoutAssistant();
        $this->balancerExtension('3001', $balancer);
        $forward = $this->extension('2001', ExtensionType::FORWARD, ['forward_to' => '3001']);
        RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $forward->id, 'priority' => 1]);
        $balancer->update(['fallback_action' => RingGroupFallbackAction::RING_GROUP, 'fallback_ring_group_id' => $group->id]);
        $this->extension('4000', ExtensionType::RING_GROUP, ['ring_group_id' => $group->id]);

        $xml = $this->dial('4000');

        $this->assertStringContainsString('<Hangup', $xml);
        $this->assertStringNotContainsString('<Dial', $xml);
    }

    public function test_the_first_visit_to_a_balancer_still_uses_its_fallback_extension(): void
    {
        $user = $this->extension('1002', ExtensionType::USER);
        $balancer = $this->balancerWithoutAssistant();
        $balancer->update(['fallback_action' => RingGroupFallbackAction::EXTENSION, 'fallback_extension_id' => $user->id]);
        $this->balancerExtension('3001', $balancer);

        $xml = $this->dial('3001');

        $this->assertStringContainsString('<Dial', $xml);
        $this->assertStringContainsString('1002', $xml);
    }

    private function balancerWithoutAssistant(): AiAssistantLoadBalancer
    {
        return AiAssistantLoadBalancer::factory()->create(['organization_id' => $this->org->id]);
    }

    private function balancerExtension(string $number, AiAssistantLoadBalancer $balancer): Extension
    {
        return $this->extension($number, ExtensionType::AI_LOAD_BALANCER, ['ai_load_balancer_id' => $balancer->id]);
    }

    /** @param  array<string, mixed>  $config */
    private function extension(string $number, ExtensionType $type, array $config = []): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->org->id, 'type' => $type, 'status' => 'active',
            'extension_number' => $number, 'configuration' => $config,
        ]);
    }

    /** A subscriber dials the extension number through the real voice webhook. */
    private function dial(string $extensionNumber): string
    {
        return $this->postJson(route('voice.route'), [
            'From' => '60000', 'To' => $extensionNumber, 'Direction' => 'subscriber',
            'CallSid' => 'albs-loop-call', 'Session' => 'albs-loop-call', 'Domain' => self::DOMAIN,
        ], ['Authorization' => 'Bearer '.self::API_KEY, 'Accept' => 'application/xml'])
            ->assertOk()->getContent();
    }
}
