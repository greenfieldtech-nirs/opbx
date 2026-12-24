<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\RoutingDestinationType;
use App\Http\Controllers\Voice\CampaignRerouteController;
use App\Models\AiAssistant;
use App\Models\AiAssistantLoadBalancer;
use App\Models\AiAssistantLoadBalancerMember;
use App\Models\AutoDialerCallSession;
use App\Models\AutoDialerCampaign;
use App\Models\AutoDialerDestination;
use App\Models\CloudonixSettings;
use App\Models\Organization;
use App\Services\AutoDialer\AutoDialerCloudonixService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CampaignRerouteControllerTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create();
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id,
            'webhook_base_url' => 'https://hooks.example.com',
        ]);
    }

    private function callSession(RoutingDestinationType $type, int $destinationId, ?int $campaignOrganizationId = null): AutoDialerCallSession
    {
        $campaign = AutoDialerCampaign::factory()->create([
            'organization_id' => $campaignOrganizationId ?? $this->org->id,
            'routing_destination_type' => $type,
            'routing_destination_id' => $destinationId,
            'action_voicemail' => 'CONTINUE',
        ]);
        $destination = AutoDialerDestination::factory()->create(['organization_id' => $campaign->organization_id]);

        return AutoDialerCallSession::factory()->create([
            'organization_id' => $this->org->id,
            'campaign_id' => $campaign->id,
            'destination_id' => $destination->id,
        ]);
    }

    private function path(AutoDialerCallSession $session): string
    {
        $url = CampaignRerouteController::signedUrl($this->org->id, $session->id);
        $this->assertStringStartsWith('https://hooks.example.com/api/callbacks/voice/campaign-reroute?', $url);

        return substr($url, strlen('https://hooks.example.com'));
    }

    private function fetch(string $path, string $callSid): string
    {
        return $this->post($path, ['CallSid' => $callSid])->assertOk()->getContent();
    }

    public static function destinations(): array
    {
        return [
            'ring group' => [RoutingDestinationType::RING_GROUP, '/voice/campaign-route?'],
            'call queue' => [RoutingDestinationType::CALL_QUEUE, '/voice/campaign-route?'],
            'ai assistant' => [RoutingDestinationType::AI_ASSISTANT, '<Dial'],
            'ai load balancer' => [RoutingDestinationType::AI_LOAD_BALANCER, '<Dial'],
            'hangup' => [RoutingDestinationType::HANGUP, '<Hangup'],
        ];
    }

    #[DataProvider('destinations')]
    public function test_it_returns_the_destination_cxml_without_the_detection_stream(RoutingDestinationType $type, string $expected): void
    {
        $destinationId = match ($type) {
            RoutingDestinationType::AI_ASSISTANT => $this->assistant()->id,
            RoutingDestinationType::AI_LOAD_BALANCER => $this->loadBalancer()->id,
            default => 1,
        };

        $session = $this->callSession($type, $destinationId);
        $xml = $this->fetch($this->path($session), $session->session_token);

        $this->assertStringContainsString($expected, $xml);
        $this->assertStringNotContainsString('ws/amd/detect', $xml);
    }

    #[DataProvider('redirectedDestinations')]
    public function test_only_the_reroute_marks_the_campaign_route_link_as_rerouted(RoutingDestinationType $type): void
    {
        $session = $this->callSession($type, 1);

        // The first pass is the CXML the call is originated with.
        $dialer = app(AutoDialerCloudonixService::class);
        $firstPass = (new \ReflectionMethod($dialer, 'generateCxmlForCampaign'))->invoke(
            $dialer,
            AutoDialerCampaign::withoutGlobalScopes()->findOrFail($session->campaign_id),
            AutoDialerDestination::withoutGlobalScopes()->findOrFail($session->destination_id),
        );

        $this->assertStringContainsString('/voice/campaign-route?', $firstPass);
        $this->assertStringNotContainsString('rerouted', $firstPass);
        $reroute = $this->fetch($this->path($session), $session->session_token);
        $this->assertStringContainsString('rerouted', $reroute);
        $this->assertStringContainsString($session->session_token, $reroute);
    }

    public function test_another_call_cannot_use_the_link(): void
    {
        $session = $this->callSession(RoutingDestinationType::AI_ASSISTANT, $this->assistant()->id);

        $xml = $this->fetch($this->path($session), 'another-call');

        $this->assertStringContainsString('<Hangup', $xml);
        $this->assertStringNotContainsString('<Dial', $xml);
    }

    public static function redirectedDestinations(): array
    {
        return [
            'ring group' => [RoutingDestinationType::RING_GROUP],
            'call queue' => [RoutingDestinationType::CALL_QUEUE],
        ];
    }

    public function test_the_load_balancer_pick_is_recorded_for_the_call(): void
    {
        $session = $this->callSession(RoutingDestinationType::AI_LOAD_BALANCER, $this->loadBalancer()->id);

        $this->fetch($this->path($session), $session->session_token);

        $this->assertDatabaseHas('ai_call_attempts', [
            'organization_id' => $this->org->id,
            'call_id' => $session->session_token,
        ]);
    }

    private function assistant(): AiAssistant
    {
        return AiAssistant::factory()->create([
            'organization_id' => $this->org->id,
            'provider' => 'retell',
            'protocol' => 'sip',
            'configuration' => ['phone_number' => '+12127773456'],
        ]);
    }

    private function loadBalancer(): AiAssistantLoadBalancer
    {
        $loadBalancer = AiAssistantLoadBalancer::factory()->create([
            'organization_id' => $this->org->id,
            'strategy' => 'priority',
        ]);
        AiAssistantLoadBalancerMember::factory()->create([
            'load_balancer_id' => $loadBalancer->id,
            'ai_assistant_id' => $this->assistant()->id,
            'status' => 'active',
        ]);

        return $loadBalancer;
    }

    public function test_a_tampered_signature_hangs_up(): void
    {
        $session = $this->callSession(RoutingDestinationType::AI_ASSISTANT, $this->assistant()->id);

        $xml = $this->fetch($this->path($session).'0', $session->session_token);

        $this->assertStringContainsString('<Hangup', $xml);
        $this->assertStringNotContainsString('<Dial', $xml);
    }

    public function test_an_expired_url_hangs_up(): void
    {
        $session = $this->callSession(RoutingDestinationType::AI_ASSISTANT, $this->assistant()->id);
        $path = $this->path($session);
        $this->travel(6)->minutes();

        $this->assertStringNotContainsString('<Dial', $this->fetch($path, $session->session_token));
    }

    public function test_a_campaign_of_another_organization_hangs_up(): void
    {
        $other = Organization::factory()->create();
        $session = $this->callSession(RoutingDestinationType::CALL_QUEUE, 1, $other->id);

        $xml = $this->fetch($this->path($session), $session->session_token);

        $this->assertStringContainsString('<Hangup', $xml);
        $this->assertStringNotContainsString('campaign-route?', $xml);
    }

    public function test_the_signature_is_not_logged(): void
    {
        $session = $this->callSession(RoutingDestinationType::HANGUP, 1);
        $path = $this->path($session);
        $logged = [];
        Log::listen(function ($entry) use (&$logged): void {
            $logged[] = json_encode($entry->context);
        });

        $this->fetch($path, $session->session_token);

        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        $this->assertNotEmpty($logged);
        $this->assertStringNotContainsString($query['signature'], implode('', $logged));
    }
}
