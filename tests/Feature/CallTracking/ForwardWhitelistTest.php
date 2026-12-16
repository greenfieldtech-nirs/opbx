<?php

declare(strict_types=1);

namespace Tests\Feature\CallTracking;

use App\Models\CallTrackingCampaign;
use App\Models\CallTrackingNumber;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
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

    public function test_a_forward_to_an_internal_extension_number_is_dialed_without_a_rule(): void
    {
        $this->campaignForwardingTo('1001');

        $xml = $this->inboundCall();

        $this->assertStringContainsString('<Dial', $xml);
        $this->assertStringContainsString('1001', $xml);
    }

    /** @return array<string, array{0: string}> */
    public static function undialableTargets(): array
    {
        return ['digits only' => ['2025550123'], 'sip' => ['sip:1001@x'], 'sips' => ['sips:1001@x'], 'short plus' => ['+123456']];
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
