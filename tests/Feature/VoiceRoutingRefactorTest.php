<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ExtensionType;
use App\Models\AiAssistant;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Models\RingGroup;
use App\Models\User;
use App\Scopes\OrganizationScope;
use App\Services\RoutingSentryService;
use App\Services\VoiceRouting\Strategies\AiAgentRoutingStrategy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class VoiceRoutingRefactorTest extends TestCase
{
    use DatabaseTransactions;

    protected Organization $organization;

    protected DidNumber $did;

    protected User $user;

    protected Extension $extension;

    protected CloudonixSettings $settings;

    protected string $apiKey = 'test-api-key';

    protected function setUp(): void
    {
        parent::setUp();

        // Create Organization
        $this->organization = Organization::factory()->create(['status' => 'active']);

        // Create User
        $this->user = User::factory()->create([
            'organization_id' => $this->organization->id,
            'status' => 'active',
        ]);

        // Create Extension
        $this->extension = Extension::factory()->create([
            'organization_id' => $this->organization->id,
            'user_id' => $this->user->id,
            'extension_number' => '1001',
            'type' => ExtensionType::USER,
            'status' => 'active',
        ]);

        // Create a second extension for internal call testing
        Extension::factory()->create([
            'organization_id' => $this->organization->id,
            'extension_number' => '1002',
            'type' => ExtensionType::USER,
            'status' => 'active',
        ]);

        // Create DID linked to Extension
        $this->did = DidNumber::factory()->create([
            'organization_id' => $this->organization->id,
            'phone_number' => '+1234567890',
            'status' => 'active',
            'routing_type' => 'extension',
            'routing_config' => ['extension_id' => $this->extension->id],
        ]);

        // Create Cloudonix Settings for Auth
        $this->settings = CloudonixSettings::factory()->create([
            'organization_id' => $this->organization->id,
            'domain_name' => 'test.example.com',
            'domain_requests_api_key' => $this->apiKey,
        ]);
    }

    private function getAuthHeaders(): array
    {
        return [
            'Authorization' => 'Bearer '.$this->apiKey,
            'Accept' => 'application/xml',
        ];
    }

    private function getBasePayload(array $overrides = []): array
    {
        return array_merge([
            'From' => '+1987654321',
            'To' => $this->did->phone_number,
            'Direction' => 'inbound',
            'CallSid' => 'CA'.md5(uniqid()),
            'Domain' => 'test.example.com',
        ], $overrides);
    }

    #[Test]
    public function it_routes_inbound_call_to_user_extension()
    {
        $response = $this->postJson(route('voice.route'), $this->getBasePayload(), $this->getAuthHeaders());

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/xml');

        $content = $response->getContent();
        $this->assertStringContainsString('<Dial', $content);
        $this->assertStringContainsString($this->extension->extension_number, $content);
    }

    #[Test]
    public function it_routes_to_ring_group()
    {
        $ringGroup = RingGroup::factory()->create([
            'organization_id' => $this->organization->id,
            'name' => 'Sales',
            'status' => 'active',
            'strategy' => 'simultaneous',
            'timeout' => 20,
        ]);

        $ringGroup->members()->create([
            'extension_id' => $this->extension->id,
            'priority' => 1,
        ]);

        $this->did->update([
            'routing_type' => 'ring_group',
            'routing_config' => ['ring_group_id' => $ringGroup->id],
        ]);

        $this->mock(RoutingSentryService::class, function ($mock) {
            $mock->shouldReceive('checkInbound')->andReturn(['allowed' => true]);
        });

        // Simultaneous groups ring each member in its own session; the caller waits in a room.
        Queue::fake();
        Http::fake(['*' => Http::response(['token' => 'member-leg'], 200)]);

        $response = $this->postJson(route('voice.route'), $this->getBasePayload(), $this->getAuthHeaders());

        $response->assertStatus(200);
        $this->assertStringContainsString('<Conference', $response->getContent());
        Http::assertSent(fn ($request) => $request['destination'] === $this->extension->extension_number && $request['timeout'] === 20);
    }

    #[Test]
    public function it_routes_internal_extension_call()
    {
        $this->mock(RoutingSentryService::class, function ($mock) {
            // Sentry check is skipped for internal calls in current Manager implementation
            $mock->shouldReceive('checkInbound')->never();
        });

        $response = $this->postJson(route('voice.route'), $this->getBasePayload([
            'To' => $this->extension->extension_number,
            'From' => '1002',
            'Direction' => 'subscriber',
        ]), $this->getAuthHeaders());

        $response->assertStatus(200);
        $content = $response->getContent();
        $this->assertStringContainsString('<Dial', $content);
        $this->assertStringContainsString($this->extension->extension_number, $content);
    }

    #[Test]
    public function it_routes_to_ai_assistant_extension()
    {
        $aiAssistant = AiAssistant::factory()->create([
            'organization_id' => $this->organization->id,
            'status' => 'active',
            'protocol' => 'sip',
        ]);

        $aiExtension = Extension::factory()->create([
            'organization_id' => $this->organization->id,
            'ai_assistant_id' => $aiAssistant->id,
            'extension_number' => '2030',
            'type' => ExtensionType::AI_ASSISTANT,
            'status' => 'active',
            'service_url' => 'https://ai-service.example.com/webhook',
            'service_token' => 'secret-token-123',
            'service_params' => ['model' => 'gpt-4', 'language' => 'en'],
        ]);

        $this->did->update([
            'routing_type' => 'extension',
            'routing_config' => ['extension_id' => $aiExtension->id],
        ]);

        $this->mock(RoutingSentryService::class, function ($mock) {
            $mock->shouldReceive('checkInbound')->andReturn(['allowed' => true]);
        });

        $response = $this->postJson(route('voice.route'), $this->getBasePayload(), $this->getAuthHeaders());

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/xml');

        $content = $response->getContent();
        $this->assertStringContainsString('<Dial>', $content);
        $this->assertStringContainsString('<Service', $content);
        $this->assertStringContainsString('https://ai-service.example.com/webhook</Service>', $content);
        $this->assertStringContainsString('token="secret-token-123"', $content);
        $this->assertStringContainsString('model="gpt-4"', $content);
        $this->assertStringContainsString('language="en"', $content);
    }

    #[Test]
    public function it_returns_unavailable_for_ai_assistant_without_service_url()
    {
        $aiAssistant = AiAssistant::factory()->create([
            'organization_id' => $this->organization->id,
            'status' => 'active',
            'provider' => 'vapi',
            'protocol' => 'sip',
            'configuration' => [],
        ]);

        $aiExtension = Extension::factory()->create([
            'organization_id' => $this->organization->id,
            'ai_assistant_id' => $aiAssistant->id,
            'extension_number' => '2031',
            'type' => ExtensionType::AI_ASSISTANT,
            'status' => 'active',
            'service_url' => null,
        ]);

        $this->did->update([
            'routing_type' => 'extension',
            'routing_config' => ['extension_id' => $aiExtension->id],
        ]);

        $this->mock(RoutingSentryService::class, function ($mock) {
            $mock->shouldReceive('checkInbound')->andReturn(['allowed' => true]);
        });

        $response = $this->postJson(route('voice.route'), $this->getBasePayload(), $this->getAuthHeaders());

        $response->assertStatus(200);
        $content = $response->getContent();
        $this->assertStringContainsString('AI Agent provider or phone number not configured', $content);
    }

    #[Test]
    public function ai_assistant_extension_has_service_configuration()
    {
        $aiExtension = Extension::factory()->create([
            'organization_id' => $this->organization->id,
            'extension_number' => '2032',
            'type' => ExtensionType::AI_ASSISTANT,
            'status' => 'active',
            'service_url' => 'https://ai-service.example.com/webhook',
            'service_token' => 'secret-token-123',
            'service_params' => ['model' => 'gpt-4', 'language' => 'en'],
        ]);

        $this->assertEquals('https://ai-service.example.com/webhook', $aiExtension->service_url);
        $this->assertEquals('secret-token-123', $aiExtension->service_token);
        $this->assertEquals(['model' => 'gpt-4', 'language' => 'en'], $aiExtension->service_params);
    }

    #[Test]
    public function ai_agent_routing_strategy_generates_correct_cxml()
    {
        $aiAssistant = AiAssistant::factory()->create([
            'organization_id' => $this->organization->id,
            'status' => 'active',
            'protocol' => 'sip',
        ]);

        $aiExtension = Extension::factory()->create([
            'organization_id' => $this->organization->id,
            'ai_assistant_id' => $aiAssistant->id,
            'extension_number' => '2033',
            'type' => ExtensionType::AI_ASSISTANT,
            'status' => 'active',
            'service_url' => 'https://ai-service.example.com/webhook',
            'service_token' => 'secret-token-123',
            'service_params' => ['model' => 'gpt-4', 'language' => 'en'],
        ]);

        $strategy = app(AiAgentRoutingStrategy::class);
        $request = new Request;
        $did = new DidNumber;
        $destination = ['extension' => $aiExtension];

        $response = OrganizationScope::bypass(fn () => $strategy->route($request, $did, $destination));

        $this->assertEquals(200, $response->status());
        $content = $response->getContent();
        $this->assertStringContainsString('<Dial>', $content);
        $this->assertStringContainsString('<Service', $content);
        $this->assertStringContainsString('https://ai-service.example.com/webhook</Service>', $content);
        $this->assertStringContainsString('token="secret-token-123"', $content);
        $this->assertStringContainsString('model="gpt-4"', $content);
        $this->assertStringContainsString('language="en"', $content);
    }

    #[Test]
    public function ai_agent_routing_strategy_handles_legacy_configuration()
    {
        $aiAssistant = AiAssistant::factory()->create([
            'organization_id' => $this->organization->id,
            'status' => 'active',
            'provider' => 'retell',
            'protocol' => 'sip',
            'configuration' => [
                'phone_number' => '+12127773456',
            ],
        ]);

        $aiExtension = Extension::factory()->create([
            'organization_id' => $this->organization->id,
            'ai_assistant_id' => $aiAssistant->id,
            'extension_number' => '2034',
            'type' => ExtensionType::AI_ASSISTANT,
            'status' => 'active',
            'service_url' => null,
            'service_token' => null,
            'service_params' => null,
        ]);

        $strategy = app(AiAgentRoutingStrategy::class);
        $request = new Request;
        $did = new DidNumber;
        $destination = ['extension' => $aiExtension];

        $response = OrganizationScope::bypass(fn () => $strategy->route($request, $did, $destination));

        $this->assertEquals(200, $response->status());
        $content = $response->getContent();
        $this->assertStringContainsString('<Dial>', $content);
        $this->assertStringContainsString('<Service', $content);
        $this->assertStringContainsString('provider="retell"', $content);
        $this->assertStringContainsString('+12127773456</Service>', $content);
    }

    #[Test]
    public function it_routes_to_forward_extension()
    {
        $forwardExtension = Extension::factory()->create([
            'organization_id' => $this->organization->id,
            'extension_number' => '2035',
            'type' => ExtensionType::FORWARD,
            'status' => 'active',
            'configuration' => [
                'forward_to' => '1001',
            ],
        ]);

        $this->did->update([
            'routing_type' => 'extension',
            'routing_config' => ['extension_id' => $forwardExtension->id],
        ]);

        $this->mock(RoutingSentryService::class, function ($mock) {
            $mock->shouldReceive('checkInbound')->andReturn(['allowed' => true]);
        });

        $response = $this->postJson(route('voice.route'), $this->getBasePayload(), $this->getAuthHeaders());

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/xml');

        $content = $response->getContent();
        $this->assertStringContainsString('<Dial', $content);
        $this->assertStringContainsString('<Number>1001</Number>', $content);
    }

    #[Test]
    public function forward_extension_returns_unavailable_when_target_not_found()
    {
        $forwardExtension = Extension::factory()->create([
            'organization_id' => $this->organization->id,
            'extension_number' => '2036',
            'type' => ExtensionType::FORWARD,
            'status' => 'active',
            'configuration' => [
                'forward_to' => '9999',
            ],
        ]);

        $this->did->update([
            'routing_type' => 'extension',
            'routing_config' => ['extension_id' => $forwardExtension->id],
        ]);

        $this->mock(RoutingSentryService::class, function ($mock) {
            $mock->shouldReceive('checkInbound')->andReturn(['allowed' => true]);
        });

        $response = $this->postJson(route('voice.route'), $this->getBasePayload(), $this->getAuthHeaders());

        $response->assertStatus(200);
        $content = $response->getContent();
        $this->assertStringContainsString('Forward destination not configured', $content);
        $this->assertStringNotContainsString('9999', $content);
    }

    #[Test]
    public function forward_extension_returns_unavailable_when_target_inactive()
    {
        $inactiveExtension = Extension::factory()->create([
            'organization_id' => $this->organization->id,
            'extension_number' => '1005',
            'type' => ExtensionType::USER,
            'status' => 'inactive',
        ]);

        $forwardExtension = Extension::factory()->create([
            'organization_id' => $this->organization->id,
            'extension_number' => '2037',
            'type' => ExtensionType::FORWARD,
            'status' => 'active',
            'configuration' => [
                'forward_to' => '1005',
            ],
        ]);

        $this->did->update([
            'routing_type' => 'extension',
            'routing_config' => ['extension_id' => $forwardExtension->id],
        ]);

        $this->mock(RoutingSentryService::class, function ($mock) {
            $mock->shouldReceive('checkInbound')->andReturn(['allowed' => true]);
        });

        $response = $this->postJson(route('voice.route'), $this->getBasePayload(), $this->getAuthHeaders());

        $response->assertStatus(200);
        $content = $response->getContent();
        $this->assertStringContainsString('Forward destination not configured', $content);
        $this->assertStringNotContainsString('1005', $content);
    }

    #[Test]
    public function it_routes_forward_to_external_phone_number()
    {
        // The forward is dialed only when a whitelist rule matches it (T-059a).
        OutboundWhitelist::factory()->create([
            'organization_id' => $this->organization->id, 'destination_country' => '+1', 'destination_prefix' => null, 'status' => 'active',
        ]);

        $forwardExtension = Extension::factory()->create([
            'organization_id' => $this->organization->id,
            'extension_number' => '2038',
            'type' => ExtensionType::FORWARD,
            'status' => 'active',
            'configuration' => [
                'forward_to' => '+12127773456',
            ],
        ]);

        $this->did->update([
            'routing_type' => 'extension',
            'routing_config' => ['extension_id' => $forwardExtension->id],
        ]);

        $this->mock(RoutingSentryService::class, function ($mock) {
            $mock->shouldReceive('checkInbound')->andReturn(['allowed' => true]);
        });

        $response = $this->postJson(route('voice.route'), $this->getBasePayload(), $this->getAuthHeaders());

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/xml');

        $content = $response->getContent();
        $this->assertStringContainsString('<Dial', $content);
        $this->assertStringContainsString('<Number>+12127773456</Number>', $content);
    }

    #[Test]
    public function it_does_not_dial_a_forward_to_a_sip_uri()
    {
        $forwardExtension = Extension::factory()->create([
            'organization_id' => $this->organization->id,
            'extension_number' => '2039',
            'type' => ExtensionType::FORWARD,
            'status' => 'active',
            'configuration' => [
                'forward_to' => 'sip:+12127773456@sip.gateway.com:5060',
            ],
        ]);

        $this->did->update([
            'routing_type' => 'extension',
            'routing_config' => ['extension_id' => $forwardExtension->id],
        ]);

        $this->mock(RoutingSentryService::class, function ($mock) {
            $mock->shouldReceive('checkInbound')->andReturn(['allowed' => true]);
        });

        $response = $this->postJson(route('voice.route'), $this->getBasePayload(), $this->getAuthHeaders());

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'application/xml');

        $content = $response->getContent();
        $this->assertStringNotContainsString('<Dial', $content);
        $this->assertStringNotContainsString('sip.gateway.com', $content);
    }
}
