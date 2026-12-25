<?php

declare(strict_types=1);

namespace Tests\Feature\CallTracking;

use App\Enums\ExtensionType;
use App\Models\CallTrackingCampaign;
use App\Models\CallTrackingNumber;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** T-059b: a forwarding call-tracking campaign dials its number only when the forward policy allows it. */
class ForwardWhitelistTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'ct-forward-key';

    private Organization $org;

    private CallTrackingCampaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id,
            'domain_name' => 'ctf.example.com',
            'domain_requests_api_key' => self::API_KEY,
        ]);
    }

    public function test_a_forward_with_no_rule_answers_unavailable_and_logs_one_masked_warning(): void
    {
        $this->campaignForwardingTo('+12025550123');
        $logged = $this->captureLogs();

        $xml = $this->inboundCall();

        $this->assertStringNotContainsString('<Dial', $xml);
        $this->assertStringNotContainsString('12025550123', $xml);
        $warnings = array_values(array_filter($logged->getArrayCopy(), fn (array $l) => $l[0] === 'warning' && str_starts_with($l[1], 'Forward skipped')));
        $this->assertCount(1, $warnings);
        $this->assertSame('call_tracking_campaign', $warnings[0][2]['source']);
        $this->assertSame($this->campaign->id, $warnings[0][2]['campaign_id']);
        $this->assertSame('***0123', $warnings[0][2]['forward_to']);
        foreach ($logged->getArrayCopy() as $line) {
            $this->assertStringNotContainsString('12025550123', json_encode($line));
        }
    }

    public function test_a_forward_with_a_rule_is_dialed_as_before(): void
    {
        $this->whitelistUs();
        $this->campaignForwardingTo('+12025550123');

        $xml = $this->inboundCall();

        $this->assertStringContainsString('+12025550123', $xml);
        $this->assertStringContainsString('<Dial', $xml);
    }

    public function test_a_bare_number_with_a_rule_is_dialed_with_a_plus(): void
    {
        $this->whitelistUs();
        $this->campaignForwardingTo('12025550123');

        $this->assertStringContainsString('<Number>+12025550123</Number>', $this->inboundCall());
    }

    public function test_a_bare_number_with_no_rule_answers_unavailable(): void
    {
        $this->campaignForwardingTo('12025550123');

        $this->assertUnavailableWithoutDial($this->inboundCall());
    }

    public function test_a_forward_to_an_active_user_extension_is_dialed_without_a_rule(): void
    {
        $this->extension('1001');
        $this->campaignForwardingTo('1001');

        $xml = $this->inboundCall();

        $this->assertStringContainsString('<Dial', $xml);
        $this->assertStringContainsString('1001', $xml);
    }

    /** @return array<string, array{0: string}> */
    public static function refusedRawForms(): array
    {
        return [
            'short code with no extension' => ['911'],
            'feature code' => ['*72'],
            'user at host' => ['user@gw.example'],
            'tel uri' => ['tel:1001'],
            'trailing newline' => ["1001\n"],
            'leading space before sip' => [' sip:1001@gw.example'],
            'leading tab before sip' => ["\tsip:1001@gw.example"],
            'full-width digits' => ["\u{FF11}\u{FF10}\u{FF10}\u{FF11}"],
        ];
    }

    #[DataProvider('refusedRawForms')]
    public function test_a_raw_form_that_is_not_an_extension_number_answers_unavailable_even_with_an_extension_1001(string $target): void
    {
        $this->extension('1001');
        $this->campaignForwardingTo($target);

        $this->assertUnavailableWithoutDial($this->inboundCall());
    }

    public function test_a_forward_to_an_inactive_user_extension_answers_unavailable(): void
    {
        $this->extension('1001', status: 'inactive');
        $this->campaignForwardingTo('1001');

        $this->assertUnavailableWithoutDial($this->inboundCall());
    }

    public function test_a_forward_to_an_extension_that_is_not_a_user_answers_unavailable(): void
    {
        $this->extension('1001', ExtensionType::FORWARD);
        $this->campaignForwardingTo('1001');

        $this->assertUnavailableWithoutDial($this->inboundCall());
    }

    public function test_a_forward_to_another_organizations_extension_answers_unavailable(): void
    {
        $this->extension('1001', organization: Organization::factory()->create(['status' => 'active']));
        $this->campaignForwardingTo('1001');

        $this->assertUnavailableWithoutDial($this->inboundCall());
    }

    public function test_the_routing_log_carries_no_full_phone_number(): void
    {
        $this->whitelistUs();
        $this->campaignForwardingTo('+12025550123');
        $logged = $this->captureLogs();

        $this->inboundCall();

        $strategyLines = array_filter($logged->getArrayCopy(), fn (array $l) => str_starts_with($l[1], 'CallTrackingRoutingStrategy'));
        $this->assertNotEmpty($strategyLines);
        foreach ($strategyLines as $line) {
            $this->assertStringNotContainsString('14155551234', json_encode($line));
        }
    }

    private function extension(string $number, ExtensionType $type = ExtensionType::USER, string $status = 'active', ?Organization $organization = null): Extension
    {
        return Extension::factory()->create([
            'organization_id' => ($organization ?? $this->org)->id,
            'extension_number' => $number,
            'type' => $type,
            'status' => $status,
        ]);
    }

    private function assertUnavailableWithoutDial(string $xml): void
    {
        $this->assertStringNotContainsString('<Dial', $xml);
        $this->assertStringNotContainsString('<Sip', $xml);
    }

    /** @return array<string, array{0: string}> */
    public static function undialableTargets(): array
    {
        return ['leading zero' => ['02025550123'], 'sip' => ['sip:1001@x'], 'sips' => ['sips:1001@x'], 'short plus' => ['+123456'], 'rule matched but spaced' => ['20 2555 0123']];
    }

    #[DataProvider('undialableTargets')]
    public function test_an_undialable_target_answers_unavailable_whatever_the_rules_are(string $target): void
    {
        $this->whitelistUs();
        OutboundWhitelist::factory()->create(['organization_id' => $this->org->id, 'destination_country' => 'EG', 'destination_prefix' => null, 'outbound_trunk_name' => 't', 'status' => 'active']);
        $this->campaignForwardingTo($target);

        $xml = $this->inboundCall();

        $this->assertStringNotContainsString('<Dial', $xml);
        $this->assertStringNotContainsString('<Sip', $xml);
    }

    private function campaignForwardingTo(string $number): void
    {
        $this->campaign = CallTrackingCampaign::factory()->forwardTo($number)->create(['organization_id' => $this->org->id]);
        $did = DidNumber::factory()->create([
            'organization_id' => $this->org->id, 'phone_number' => '+14155551234', 'status' => 'active',
            'routing_type' => 'call_tracking', 'routing_config' => ['call_tracking_campaign_id' => $this->campaign->id],
        ]);
        CallTrackingNumber::factory()->create([
            'organization_id' => $this->org->id, 'call_tracking_campaign_id' => $this->campaign->id,
            'did_number_id' => $did->id, 'status' => 'active',
        ]);
    }

    private function whitelistUs(): void
    {
        OutboundWhitelist::factory()->create([
            'organization_id' => $this->org->id, 'destination_country' => 'US', 'destination_prefix' => null,
            'outbound_trunk_name' => 'trunk-us', 'status' => 'active',
        ]);
    }

    private function inboundCall(): string
    {
        return $this->postJson(route('voice.route'), [
            'From' => '+19875550111', 'To' => '+14155551234', 'Direction' => 'inbound',
            'CallSid' => 'CA'.md5(uniqid()), 'Domain' => 'ctf.example.com',
        ], ['Authorization' => 'Bearer '.self::API_KEY, 'Accept' => 'application/xml'])->assertOk()->getContent();
    }

    /** Records every log line as [level, message, context]. */
    private function captureLogs(): \ArrayObject
    {
        $logged = new \ArrayObject;
        $spy = Log::spy();
        foreach (['debug', 'info', 'notice', 'warning', 'error'] as $level) {
            $spy->shouldReceive($level)->andReturnUsing(
                function (string $message, array $context = []) use ($logged, $level) {
                    $logged[] = [$level, $message, $context];
                }
            );
        }

        return $logged;
    }
}
