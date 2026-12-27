<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\ExtensionType;
use App\Enums\RingGroupFallbackAction;
use App\Models\AiAssistant;
use App\Models\AiAssistantLoadBalancer;
use App\Models\AiAssistantLoadBalancerMember;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * T-078: the switch cap must not hang up a legitimate balancer fallback when the follow-through request
 * names the call only the way AlbsFollowThroughController accepts besides CallSid (the X-Cx-Session header
 * or SessionData.callSid). The URL we build for the follow-through carries no call id in its query.
 */
class AlbsFollowThroughSwitchCapIdTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Cache::flush();
        Http::fake(fn () => Http::response([], 200));
        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id, 'domain_name' => 'albs.example.com',
            'domain_requests_api_key' => 'albs-key', 'webhook_base_url' => 'https://example.com',
        ]);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: array<string, string>}> */
    public static function callIdForms(): array
    {
        return [
            'CallSid in the body' => [['CallSid' => 'CA-albs-1'], []],
            'Session in the body' => [['Session' => 'CA-albs-1'], []],
            'X-Cx-Session header only' => [[], ['X-Cx-Session' => 'CA-albs-1']],
            'SessionData.callSid only' => [['SessionData' => ['callSid' => 'CA-albs-1']], []],
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    #[DataProvider('callIdForms')]
    public function test_a_balancer_falling_back_to_a_ring_group_still_dials_it(array $body, array $headers): void
    {
        $assistant = AiAssistant::factory()->create(['organization_id' => $this->org->id, 'provider' => 'retell', 'protocol' => 'sip', 'configuration' => ['phone_number' => '+12127773456']]);
        $member = Extension::factory()->create(['organization_id' => $this->org->id, 'type' => ExtensionType::USER, 'status' => 'active', 'extension_number' => '1001', 'configuration' => []]);
        $group = RingGroup::factory()->sequential()->create(['organization_id' => $this->org->id, 'ring_turns' => 1, 'fallback_action' => RingGroupFallbackAction::HANGUP]);
        RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $member->id, 'priority' => 1]);
        $balancer = AiAssistantLoadBalancer::factory()->create([
            'organization_id' => $this->org->id, 'follow_through' => false,
            'fallback_action' => RingGroupFallbackAction::RING_GROUP, 'fallback_ring_group_id' => $group->id,
        ]);
        AiAssistantLoadBalancerMember::factory()->create(['load_balancer_id' => $balancer->id, 'ai_assistant_id' => $assistant->id, 'priority' => 1, 'status' => 'active']);

        $xml = $this->postJson(
            route('voice.albs-follow-through', ['albs_id' => $balancer->id, 'current_assistant_id' => $assistant->id], false),
            ['DialCallStatus' => 'busy', 'Domain' => 'albs.example.com', 'To' => '+12025550111', 'From' => '+15559876543', ...$body],
            ['Authorization' => 'Bearer albs-key', 'Accept' => 'application/xml', ...$headers],
        )->assertOk()->getContent();

        $this->assertStringContainsString('<Dial', $xml);
        $this->assertDoesNotMatchRegularExpression('/No (agents|AI assistants) available/', $xml);
    }
}
