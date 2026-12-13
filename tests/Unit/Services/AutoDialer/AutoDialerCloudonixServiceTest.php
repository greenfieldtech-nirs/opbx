<?php

declare(strict_types=1);

namespace Tests\Unit\Services\AutoDialer;

use App\Enums\RoutingDestinationType;
use App\Models\AutoDialerCampaign;
use App\Models\AutoDialerDestination;
use App\Models\CloudonixSettings;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Services\AutoDialer\AutoDialerCloudonixService;
use App\Services\PhoneNumberService;
use App\Services\VoiceRouting\OutboundRoutingService;
use Carbon\Carbon;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Auto Dialer Cloudonix Service Tests
 *
 * Tests the Cloudonix integration layer for the auto dialer.
 * Verifies organization-specific credentials and outbound whitelist routing.
 */
class AutoDialerCloudonixServiceTest extends TestCase
{
    private AutoDialerCloudonixService $service;

    private $mockOutboundRouting;

    private $mockPhoneNumberService;

    private Organization $organization;

    private CloudonixSettings $settings;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mockOutboundRouting = Mockery::mock(OutboundRoutingService::class);
        $this->mockPhoneNumberService = Mockery::mock(PhoneNumberService::class);

        $this->service = new AutoDialerCloudonixService(
            $this->mockOutboundRouting,
            $this->mockPhoneNumberService
        );

        $this->organization = Organization::factory()->make(['id' => 1]);

        // Create Cloudonix settings for the organization
        $this->settings = new CloudonixSettings([
            'organization_id' => $this->organization->id,
            'domain_uuid' => 'test-domain-uuid-123',
            'domain_api_key' => 'XI-test-not-a-real-key',
            'domain_name' => 'test.cloudonix.io',
        ]);
        $this->settings->id = 1;
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function createCampaign(array $overrides = []): AutoDialerCampaign
    {
        $defaults = [
            'id' => 1,
            'organization_id' => $this->organization->id,
            'name' => 'Test Campaign',
            'caller_id' => '+15551234567',
            'routing_destination_type' => RoutingDestinationType::AI_ASSISTANT,
            'routing_destination_id' => 5,
            'dial_timeout' => 30,
            'time_limit' => 3600,
            'record_calls' => true,
            'action_voicemail' => null,
            'action_human' => null,
            'action_unknown' => null,
            'retry_on_voicemail' => false,
            'voicemail_calls' => 0,
        ];

        $campaign = new AutoDialerCampaign(array_merge($defaults, $overrides));
        $campaign->id = $defaults['id'];

        return $campaign;
    }

    private function createDestination(array $overrides = []): AutoDialerDestination
    {
        $defaults = [
            'id' => 123,
            'organization_id' => $this->organization->id,
            'list_id' => 1,
            'phone_number' => '+12025551234',
            'status' => 'pending',
        ];

        $destination = new AutoDialerDestination(array_merge($defaults, $overrides));
        $destination->id = $defaults['id'];

        return $destination;
    }

    public function test_initiate_call_requires_cloudonix_configuration(): void
    {
        $campaign = $this->createCampaign();
        $destination = $this->createDestination();
        $webhookUrl = 'https://example.com/webhooks/cloudonix';

        // Create unconfigured settings
        $unconfiguredSettings = new CloudonixSettings([
            'organization_id' => $this->organization->id,
            'domain_uuid' => null,
            'domain_api_key' => null,
        ]);

        $result = $this->service->initiateCall($campaign, $destination, $unconfiguredSettings, $webhookUrl);

        $this->assertFalse($result['success']);
        $this->assertEquals('Cloudonix not configured for this organization', $result['error']);
    }

    public function test_initiate_call_with_whitelist_trunk(): void
    {
        $campaign = $this->createCampaign();
        $destination = $this->createDestination();
        $webhookUrl = 'https://example.com/webhooks/cloudonix';

        // Mock whitelist entry with trunk
        $whitelistEntry = new OutboundWhitelist([
            'organization_id' => $this->organization->id,
            'name' => 'US Calls',
            'destination_country' => 'US',
            'outbound_trunk_name' => 'twilio-us',
            'status' => 'active',
        ]);
        $whitelistEntry->id = 1;

        $this->mockOutboundRouting
            ->shouldReceive('findOutboundWhitelistEntry')
            ->once()
            ->with($this->organization->id, $destination->phone_number)
            ->andReturn($whitelistEntry);

        // Note: We can't mock the actual API call without mocking the HTTP client,
        // but we verify the service properly looks up the trunk
        $result = $this->service->initiateCall($campaign, $destination, $this->settings, $webhookUrl);

        // Since we're not mocking the HTTP layer, the call will fail,
        // but we can verify the error message doesn't mention missing configuration
        $this->assertNotEquals('Cloudonix not configured for this organization', $result['error']);
    }

    public function test_initiate_call_logs_the_destination_masked(): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.' '.json_encode($event->context);
        });
        Http::fake(['*' => Http::response(['id' => 'c1', 'token' => 't1'], 200)]);
        $destination = $this->createDestination(['phone_number' => '+12025550123']);
        $this->mockOutboundRouting->shouldReceive('findOutboundWhitelistEntry')
            ->andReturn(new OutboundWhitelist(['outbound_trunk_name' => 'trunk-us']));

        $this->service->initiateCall($this->createCampaign(), $destination, $this->settings, 'https://example.com/webhooks/cloudonix');

        $initiating = array_values(array_filter($logged, fn (string $line) => str_contains($line, 'Initiating call via Cloudonix')));
        $this->assertCount(1, $initiating);
        $this->assertStringContainsString('***0123', $initiating[0]);
        $this->assertStringNotContainsString('12025550123', $initiating[0]);
    }

    /** @return array<string, array{0: bool}> */
    public static function trunkPaths(): array
    {
        return ['whitelist rule without trunk' => [false], 'trunk from whitelist rule' => [true]];
    }

    #[DataProvider('trunkPaths')]
    public function test_initiate_call_info_lines_carry_no_full_destination_or_response_body(bool $ruleMatches): void
    {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            if ($event->level !== 'debug') {
                $logged[] = $event->message.' '.json_encode($event->context);
            }
        });
        Http::fake(['*' => Http::response(['id' => 'c1', 'token' => 't1', 'echo' => 'to +12025550123 via secret-body'], 200)]);
        $rule = new OutboundWhitelist(['outbound_trunk_name' => $ruleMatches ? 'trunk-us' : '']);
        $this->mockOutboundRouting->shouldReceive('findOutboundWhitelistEntry')->andReturn($rule);

        $this->service->initiateCall(
            $this->createCampaign(),
            $this->createDestination(['phone_number' => '+12025550123']),
            $this->settings,
            'https://example.com/webhooks/cloudonix'
        );

        $this->assertNotEmpty($logged);
        foreach ($logged as $line) {
            $this->assertStringNotContainsString('12025550123', $line);
            $this->assertStringNotContainsString('secret-body', $line);
        }
        $this->assertStringContainsString('***0123', implode("\n", $logged));
    }

    public function test_initiate_call_error_masks_numbers_in_the_exception_message(): void
    {
        Http::fake(['*' => fn () => throw new \RuntimeException('cannot reach +12025550123')]);
        $this->mockOutboundRouting->shouldReceive('findOutboundWhitelistEntry')
            ->andReturn(new OutboundWhitelist(['outbound_trunk_name' => 'trunk-us']));

        $result = $this->service->initiateCall(
            $this->createCampaign(),
            $this->createDestination(['phone_number' => '+12025550123']),
            $this->settings,
            'https://example.com/webhooks/cloudonix'
        );

        $this->assertFalse($result['success']);
        $this->assertSame('cannot reach ***0123', $result['error']);
    }

    public function test_initiate_call_without_matching_whitelist_rule_is_refused_without_provider_request(): void
    {
        $campaign = $this->createCampaign();
        $destination = $this->createDestination();
        Http::fake();

        $this->mockOutboundRouting
            ->shouldReceive('findOutboundWhitelistEntry')
            ->once()
            ->with($this->organization->id, $destination->phone_number)
            ->andReturn(null);

        $result = $this->service->initiateCall($campaign, $destination, $this->settings, 'https://example.com/webhooks/cloudonix');

        $this->assertFalse($result['success']);
        $this->assertSame('not_whitelisted', $result['error']);
        Http::assertNothingSent();
    }

    public function test_initiate_call_whitelist_entry_without_trunk(): void
    {
        $campaign = $this->createCampaign();
        $destination = $this->createDestination();
        $webhookUrl = 'https://example.com/webhooks/cloudonix';

        // Mock whitelist entry without trunk name
        $whitelistEntry = new OutboundWhitelist([
            'organization_id' => $this->organization->id,
            'name' => 'US Calls',
            'destination_country' => 'US',
            'outbound_trunk_name' => null, // No trunk configured
            'status' => 'active',
        ]);
        $whitelistEntry->id = 1;

        $this->mockOutboundRouting
            ->shouldReceive('findOutboundWhitelistEntry')
            ->once()
            ->with($this->organization->id, $destination->phone_number)
            ->andReturn($whitelistEntry);

        $result = $this->service->initiateCall($campaign, $destination, $this->settings, $webhookUrl);

        // Call should proceed without trunk (let Cloudonix determine)
        $this->assertNotEquals('Cloudonix not configured for this organization', $result['error']);
    }

    public function test_build_routing_payload_returns_cxml(): void
    {
        $campaign = $this->createCampaign([
            'routing_destination_type' => RoutingDestinationType::HANGUP,
        ]);
        $destination = $this->createDestination();

        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('buildRoutingPayload');
        $method->setAccessible(true);

        $options = $method->invoke($this->service, $campaign, $destination);

        // Should return cxml key with hangup CXML
        $this->assertArrayHasKey('cxml', $options);
        $this->assertStringContainsString('<Hangup/>', $options['cxml']);
    }

    public function test_generate_cxml_for_campaign_hangup(): void
    {
        $campaign = $this->createCampaign([
            'routing_destination_type' => RoutingDestinationType::HANGUP,
        ]);
        $destination = $this->createDestination();

        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('generateCxmlForCampaign');
        $method->setAccessible(true);

        $cxml = $method->invoke($this->service, $campaign, $destination);

        $this->assertStringContainsString('<Hangup/>', $cxml);
    }

    public function test_build_payload_includes_deadline_five_minutes_ahead(): void
    {
        $campaign = $this->createCampaign([
            'routing_destination_type' => RoutingDestinationType::HANGUP,
        ]);
        $destination = $this->createDestination();
        $webhookUrl = 'https://example.com/webhooks/cloudonix';

        // buildPayload -> determineOutboundTrunk consults the outbound routing service.
        $this->mockOutboundRouting
            ->shouldReceive('findOutboundWhitelistEntry')
            ->once()
            ->with($this->organization->id, $destination->phone_number)
            ->andReturn(new OutboundWhitelist(['outbound_trunk_name' => 'twilio-us']));

        $this->travelTo(now());

        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('buildPayload');
        $method->setAccessible(true);

        $payload = $method->invoke($this->service, $campaign, $destination, $webhookUrl, null);

        $this->assertArrayHasKey('deadline', $payload);

        // Deadline must be a valid ISO-8601 timestamp, 5 minutes ahead of now.
        $deadline = Carbon::parse($payload['deadline']);
        $this->assertEqualsWithDelta(
            now()->addMinutes(5)->getTimestamp(),
            $deadline->getTimestamp(),
            2,
            'Deadline should be ~5 minutes in the future'
        );
    }

    public function test_build_payload_passes_connect_when_as_execute(): void
    {
        $this->mockOutboundRouting->shouldReceive('findOutboundWhitelistEntry')
            ->andReturn(new OutboundWhitelist(['outbound_trunk_name' => 'twilio-us']));
        $method = (new \ReflectionClass($this->service))->getMethod('buildPayload');
        $method->setAccessible(true);

        foreach (['immediately' => 'immediately', 'connected' => 'connected'] as $stored => $expected) {
            $campaign = $this->createCampaign([
                'routing_destination_type' => RoutingDestinationType::HANGUP,
                'destination_connect' => $stored,
            ]);
            $payload = $method->invoke($this->service, $campaign, $this->createDestination(), 'https://example.com/w', null);

            $this->assertSame($expected, $payload['execute']);
        }
    }

    public function test_validate_credentials_delegates_to_client(): void
    {
        // This is a static method that delegates to CloudonixClient
        // We can't easily mock static calls, but we can verify it doesn't throw
        $result = AutoDialerCloudonixService::validateCredentials(
            'invalid-domain',
            'invalid-key'
        );

        // Should return invalid for bad credentials
        $this->assertFalse($result['valid']);
        $this->assertNull($result['profile']);
    }
}
