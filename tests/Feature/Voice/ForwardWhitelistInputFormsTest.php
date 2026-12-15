<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\ExtensionType;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Services\RoutingSentryService;
use App\Services\VoiceRouting\OutboundRoutingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * T-059a (test pass): every hostile `forward_to` form from the Security bypass table, driven through the real inbound webhook
 * with active US and GB rules, must end with no outside Dial; a failed rule lookup and another organization's rule never allow.
 */
class ForwardWhitelistInputFormsTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'forward-forms-api-key';

    private const US = '+12025550123';

    private Organization $organization;

    private DidNumber $did;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organization = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->organization->id,
            'domain_name' => 'forms.example.com',
            'domain_requests_api_key' => self::API_KEY,
        ]);
        $this->did = DidNumber::factory()->create([
            'organization_id' => $this->organization->id, 'phone_number' => '+12125550100', 'status' => 'active',
        ]);
        $this->mock(RoutingSentryService::class, fn ($mock) => $mock->shouldReceive('checkInbound')->andReturn(['allowed' => true]));
    }

    /** @return array<string, array{0: string}> */
    public static function hostileForms(): array
    {
        return [
            'no plus, 10 digits' => ['2025550123'],
            'no plus, 11 digits' => ['12025550123'],
            'spaces' => ['+1 202 555 0123'],
            'dashes' => ['+1-202-555-0123'],
            'leading space' => [' +12025550123'],
            '00 prefix' => ['0012025550123'],
            'tel scheme' => ['tel:+12025550123'],
            'plus zero' => ['+0123456789'],
            'arabic-indic digits after plus' => ["+\u{0662}\u{0660}\u{0662}\u{0665}\u{0665}\u{0665}\u{0660}\u{0661}\u{0662}\u{0663}"],
            'arabic-indic digits, no plus' => ["\u{0662}\u{0660}\u{0662}\u{0665}\u{0665}\u{0665}\u{0660}\u{0661}\u{0662}\u{0663}"],
            'full-width plus' => ["\u{FF0B}12025550123"],
            'sip lower' => ['sip:+12025550123@gateway.example.com'],
            'sip upper' => ['SIP:+12025550123@gateway.example.com'],
            'sips' => ['sips:+12025550123@gateway.example.com'],
            'sip with leading space' => [' sip:+12025550123@gateway.example.com'],
            'six digits after plus' => ['+123456'],
            'two digits after plus' => ['+12'],
            'GB short code under a GB rule' => ['+44999'],
            'sixteen digits after plus' => ['+1202555012345678'],
            'plus with a semicolon suffix' => ['+12025550123;phone-context=x'],
            'embedded newline' => ["+1202555\n0123"],
        ];
    }

    #[DataProvider('hostileForms')]
    public function test_a_forward_extension_never_dials_a_hostile_form_even_with_us_and_gb_rules(string $forwardTo): void
    {
        $this->rules(['US', 'GB']);
        $this->routeDidTo($this->extensionOf(ExtensionType::FORWARD, '2100', $forwardTo));

        $xml = $this->inboundCall();

        $this->assertNoOutsideDial($xml, []);
    }

    #[DataProvider('hostileForms')]
    public function test_a_user_forward_never_dials_a_hostile_form_even_with_us_and_gb_rules(string $forwardTo): void
    {
        $this->rules(['US', 'GB']);
        $this->routeDidTo($this->extensionOf(ExtensionType::USER, '2001', $forwardTo));

        $xml = $this->inboundCall();

        $this->assertNoOutsideDial($xml, ['2001']);
    }

    public function test_a_trailing_newline_with_no_rule_is_refused(): void
    {
        $this->routeDidTo($this->extensionOf(ExtensionType::FORWARD, '2100', self::US."\n"));

        $this->assertNoOutsideDial($this->inboundCall(), []);
    }

    public function test_a_trailing_newline_with_a_rule_dials_only_the_number_the_rule_allows(): void
    {
        // Row 14 of the Security bypass table: `$` matches before a final newline, so the gate and the dial see the same digits.
        $this->rules(['US']);
        $this->routeDidTo($this->extensionOf(ExtensionType::FORWARD, '2100', self::US."\n"));

        $xml = $this->inboundCall();

        $this->assertSame([self::US], $this->numbersIn($xml, true));
    }

    public function test_a_failed_whitelist_lookup_refuses_a_forward_extension_and_dials_nothing(): void
    {
        $this->rules(['US']);
        $this->failLookups();
        $this->routeDidTo($this->extensionOf(ExtensionType::FORWARD, '2100', self::US));

        $response = $this->postJson(route('voice.route'), $this->payload(), $this->headers());

        $this->assertNoOutsideDial($response->getContent(), []);
    }

    public function test_a_failed_whitelist_lookup_refuses_a_user_forward_and_dials_nothing(): void
    {
        $this->rules(['US']);
        $this->failLookups();
        $this->routeDidTo($this->extensionOf(ExtensionType::USER, '2001', self::US));

        $response = $this->postJson(route('voice.route'), $this->payload(), $this->headers());

        $this->assertNoOutsideDial($response->getContent(), ['2001']);
    }

    public function test_another_organizations_rule_never_allows_a_forward_extension_or_a_user_forward(): void
    {
        $other = Organization::factory()->create(['status' => 'active']);
        OutboundWhitelist::factory()->create([
            'organization_id' => $other->id, 'destination_country' => 'US', 'destination_prefix' => null,
            'outbound_trunk_name' => 'trunk-other', 'status' => 'active',
        ]);
        $this->routeDidTo($this->extensionOf(ExtensionType::FORWARD, '2100', self::US));
        $this->assertNoOutsideDial($this->inboundCall(), []);

        $this->routeDidTo($this->extensionOf(ExtensionType::USER, '2001', self::US));
        $this->assertNoOutsideDial($this->inboundCall(), ['2001']);
    }

    public function test_no_log_line_holds_the_full_number_or_the_sip_host_for_any_outcome(): void
    {
        $this->rules(['US']);
        $logged = $this->captureLogs();
        $forwards = [self::US, 'sip:+12025550123@gateway.example.com', '+442079460000', '2025550123'];

        foreach ($forwards as $i => $forwardTo) {
            $this->routeDidTo($this->extensionOf(ExtensionType::FORWARD, '21'.$i.'0', $forwardTo));
            $this->inboundCall();
            $this->routeDidTo($this->extensionOf(ExtensionType::USER, '20'.$i.'1', $forwardTo));
            $this->inboundCall();
        }

        $this->assertNotEmpty($logged->getArrayCopy());
        foreach ($logged->getArrayCopy() as $line) {
            $text = json_encode($line);
            foreach (['12025550123', '442079460000', '2025550123', 'gateway.example.com'] as $secret) {
                $this->assertStringNotContainsString($secret, $text, 'log line leaks '.$secret.': '.$text);
            }
        }
    }

    /** @param  list<string>  $allowedNumbers  the only `<Number>` values the answer may hold (the callee's own extension) */
    private function assertNoOutsideDial(string $xml, array $allowedNumbers): void
    {
        $this->assertStringNotContainsString('<Sip', $xml);
        // A value the gate passes but the dial regex rejects (e.g. `12025550123` under a US rule) answers "unavailable" (old behavior), not the own phones.
        $this->assertSame([], array_values(array_diff($this->numbersIn($xml, false), $allowedNumbers)), 'unexpected <Number> in: '.$xml);
    }

    /** @return list<string> */
    private function numbersIn(string $xml, bool $raw): array
    {
        preg_match_all('#<Number[^>]*>(.*?)</Number>#s', $xml, $m);

        return $raw ? array_map(fn (string $n) => rtrim($n, "\n"), $m[1]) : $m[1];
    }

    /** @param  list<string>  $countries */
    private function rules(array $countries): void
    {
        foreach ($countries as $country) {
            OutboundWhitelist::factory()->create([
                'organization_id' => $this->organization->id, 'destination_country' => $country,
                'destination_prefix' => null, 'outbound_trunk_name' => 'trunk-'.strtolower($country), 'status' => 'active',
            ]);
        }
    }

    private function failLookups(): void
    {
        $this->partialMock(OutboundRoutingService::class, fn ($mock) => $mock->shouldReceive('findOutboundWhitelistEntry')->andThrow(new \RuntimeException('database unavailable')));
    }

    private function extensionOf(ExtensionType $type, string $number, string $forwardTo): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->organization->id, 'extension_number' => $number, 'type' => $type,
            'status' => 'active', 'configuration' => ['forward_to' => $forwardTo],
        ]);
    }

    private function routeDidTo(Extension $extension): void
    {
        $this->did->update(['routing_type' => 'extension', 'routing_config' => ['extension_id' => $extension->id]]);
    }

    private function inboundCall(): string
    {
        return $this->postJson(route('voice.route'), $this->payload(), $this->headers())->assertOk()->getContent();
    }

    /** @return array<string, string> */
    private function payload(): array
    {
        return ['From' => '+19875550111', 'To' => $this->did->phone_number, 'Direction' => 'inbound', 'CallSid' => 'CA-forms-'.uniqid(), 'Domain' => 'forms.example.com'];
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['Authorization' => 'Bearer '.self::API_KEY, 'Accept' => 'application/xml'];
    }

    private function captureLogs(): \ArrayObject
    {
        $logged = new \ArrayObject;
        $spy = Log::spy();
        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical'] as $level) {
            $spy->shouldReceive($level)->andReturnUsing(
                function (string $message, array $context = []) use ($logged, $level) {
                    $logged[] = [$level, $message, $context];
                }
            );
        }

        return $logged;
    }
}
