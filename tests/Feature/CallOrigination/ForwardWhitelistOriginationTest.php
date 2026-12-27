<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\ExtensionType;
use App\Models\Extension;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\CallOrigination\Support\BuildsOriginationCallbacks;
use Tests\TestCase;

/** T-059a: click-to-call reaches a forward through the connect step and meets the same whitelist gate as an inbound call. */
class ForwardWhitelistOriginationTest extends TestCase
{
    use BuildsOriginationCallbacks;
    use RefreshDatabase;

    private const DESTINATION = '200';

    private const FORWARD_TO = '+12025550123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = $this->createOrganizationWithExtensions();
    }

    public function test_connect_to_a_user_with_an_unwhitelisted_forward_dials_the_users_own_extension(): void
    {
        $this->destinationOf(ExtensionType::USER);
        $call = $this->placingCall(null, 'originRinging', ['destination' => self::DESTINATION]);

        $xml = $this->postConnect($call, ['Session' => $call->session_token])->assertOk()->getContent();

        $this->assertStringContainsString('<Number>'.self::DESTINATION.'</Number>', $xml);
        $this->assertStringNotContainsString('12025550123', $xml);
    }

    public function test_connect_to_a_forward_extension_with_no_rule_answers_unavailable(): void
    {
        $this->destinationOf(ExtensionType::FORWARD);
        $call = $this->placingCall(null, 'originRinging', ['destination' => self::DESTINATION]);

        $xml = $this->postConnect($call, ['Session' => $call->session_token])->assertOk()->getContent();

        $this->assertStringContainsString('Forward destination not configured', $xml);
        $this->assertStringNotContainsString('<Dial', $xml);
        $this->assertStringNotContainsString('12025550123', $xml);
    }

    private function destinationOf(ExtensionType $type): void
    {
        Extension::factory()->create([
            'organization_id' => $this->org->id,
            'extension_number' => self::DESTINATION,
            'type' => $type,
            'configuration' => ['forward_to' => self::FORWARD_TO],
        ]);
    }
}
