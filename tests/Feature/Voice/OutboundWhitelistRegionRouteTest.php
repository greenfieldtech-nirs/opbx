<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\ExtensionType;
use App\Enums\UserStatus;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** T-024: a dialed outbound call to CA with only a US rule is refused; a CA rule dials on its trunk. */
class OutboundWhitelistRegionRouteTest extends TestCase
{
    use RefreshDatabase;

    private const DOMAIN = 'region-route.cloudonix.net';

    private const KEY = 'region-route-requests-api-key-1234567890';

    private const CA_NUMBER = '+15062345678';

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->organization->id,
            'domain_name' => self::DOMAIN,
            'domain_requests_api_key' => self::KEY,
        ]);
        Extension::factory()->create([
            'organization_id' => $this->organization->id,
            'extension_number' => '1001',
            'type' => ExtensionType::USER,
            'status' => UserStatus::ACTIVE,
        ]);
        $this->rule('US', 'trunk-us');
    }

    public function test_ca_number_with_only_a_us_rule_gets_the_not_allowed_cxml(): void
    {
        $content = $this->dial()->getContent();

        $this->assertStringContainsString('not allowed', $content);
        $this->assertStringNotContainsString('<Dial', $content);
    }

    public function test_ca_number_dials_on_the_ca_rule_trunk(): void
    {
        $this->rule('CA', 'trunk-ca');

        $content = $this->dial()->getContent();

        $this->assertStringContainsString('<Dial', $content);
        $this->assertStringContainsString('trunks="trunk-ca"', $content);
    }

    private function rule(string $country, string $trunk): void
    {
        OutboundWhitelist::factory()->create([
            'organization_id' => $this->organization->id,
            'destination_country' => $country,
            'destination_prefix' => null,
            'outbound_trunk_name' => $trunk,
            'status' => 'active',
        ]);
    }

    private function dial(): TestResponse
    {
        $response = $this->postJson('/api/voice/route', [
            'CallSid' => 'region-call', 'From' => '1001', 'To' => self::CA_NUMBER,
            'Domain' => self::DOMAIN, 'Direction' => 'subscriber',
        ], ['Authorization' => 'Bearer '.self::KEY]);
        $response->assertOk();

        return $response;
    }
}
