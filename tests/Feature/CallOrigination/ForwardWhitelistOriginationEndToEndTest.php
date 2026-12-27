<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\ExtensionType;
use App\Models\CallOrigination;
use App\Models\Extension;
use App\Models\OutboundWhitelist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\CallOrigination\Support\FakesCloudonixOrigination;
use Tests\TestCase;

/**
 * T-059a (test pass): click-to-call through the real POST /call-originations (M1 internal origin, M3 outside origin),
 * the inline origin-leg job and the provider's connect fetch reaches the same forward gate as an inbound call.
 */
final class ForwardWhitelistOriginationEndToEndTest extends TestCase
{
    use FakesCloudonixOrigination;
    use RefreshDatabase;

    private const ORIGIN = '+12025550123';

    private const FORWARD_TO = '+442079460000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrigination();
        Http::fake(['*/calls/*/application' => Http::response(['token' => self::PROVIDER_TOKEN], 200)]);
    }

    public function test_m1_to_a_user_with_an_unwhitelisted_forward_connects_to_the_users_own_extension(): void
    {
        $this->destinationOf(ExtensionType::USER);
        [, $token] = $this->keyWith([['resource' => 'call-originations', 'level' => 'write']]);

        $this->originate($token, ['origin' => '101', 'destination' => '200'])->assertStatus(202);
        $xml = $this->connectXml();

        $this->assertStringContainsString('<Number>200</Number>', $xml);
        $this->assertStringNotContainsString('442079460000', $xml);
        $this->assertSame('connected', CallOrigination::firstOrFail()->status->value);
    }

    public function test_m1_to_a_user_whose_forward_has_a_matching_rule_dials_the_forward(): void
    {
        $this->destinationOf(ExtensionType::USER);
        $this->rule('GB');
        [, $token] = $this->keyWith([['resource' => 'call-originations', 'level' => 'write']]);

        $this->originate($token, ['origin' => '101', 'destination' => '200'])->assertStatus(202);

        $this->assertStringContainsString('<Number>'.self::FORWARD_TO.'</Number>', $this->connectXml());
    }

    public function test_m3_to_a_forward_extension_with_no_rule_for_its_target_answers_unavailable_with_no_dial(): void
    {
        $this->destinationOf(ExtensionType::FORWARD);
        $this->rule('US'); // the origin's rule; it must not cover the GB forward target
        [, $token] = $this->keyWith([
            ['resource' => 'call-originations', 'level' => 'write'],
            ['resource' => 'call-originations-external', 'level' => 'write'],
        ]);

        $this->originate($token, ['origin' => self::ORIGIN, 'destination' => '200'])->assertStatus(202);
        $xml = $this->connectXml();

        $this->assertStringContainsString('Forward destination not configured', $xml);
        $this->assertStringNotContainsString('<Dial', $xml);
        $this->assertStringNotContainsString('442079460000', $xml);
        $this->assertSame('external', CallOrigination::firstOrFail()->origin_type->value);
    }

    public function test_m3_to_a_user_with_an_unwhitelisted_forward_connects_to_the_users_own_extension(): void
    {
        $this->destinationOf(ExtensionType::USER);
        $this->rule('US');
        [, $token] = $this->keyWith([
            ['resource' => 'call-originations', 'level' => 'write'],
            ['resource' => 'call-originations-external', 'level' => 'write'],
        ]);

        $this->originate($token, ['origin' => self::ORIGIN, 'destination' => '200'])->assertStatus(202);
        $xml = $this->connectXml();

        $this->assertStringContainsString('<Number>200</Number>', $xml);
        $this->assertStringNotContainsString('442079460000', $xml);
    }

    public function test_m3_to_a_forward_extension_with_a_matching_rule_dials_the_forward_like_an_inbound_call(): void
    {
        $this->destinationOf(ExtensionType::FORWARD);
        $this->rule('US');
        $this->rule('GB');
        [, $token] = $this->keyWith([
            ['resource' => 'call-originations', 'level' => 'write'],
            ['resource' => 'call-originations-external', 'level' => 'write'],
        ]);

        $this->originate($token, ['origin' => self::ORIGIN, 'destination' => '200'])->assertStatus(202);

        $this->assertStringContainsString('<Number>'.self::FORWARD_TO.'</Number>', $this->connectXml());
    }

    private function connectXml(): string
    {
        $requests = array_values(array_filter($this->providerRequests(), fn (Request $r) => str_contains($r->url(), '/application')));
        $this->assertCount(1, $requests);

        return $this->postJson($requests[0]->data()['url'], ['Session' => self::PROVIDER_TOKEN])->assertOk()->getContent();
    }

    private function destinationOf(ExtensionType $type): void
    {
        Extension::factory()->create([
            'organization_id' => $this->org->id, 'extension_number' => '200', 'type' => $type, 'status' => 'active',
            'configuration' => ['forward_to' => self::FORWARD_TO],
        ]);
    }

    private function rule(string $country): void
    {
        OutboundWhitelist::factory()->create([
            'organization_id' => $this->org->id, 'destination_country' => $country, 'destination_prefix' => null,
            'outbound_trunk_name' => 'carrier-'.strtolower($country), 'status' => 'active',
        ]);
    }
}
