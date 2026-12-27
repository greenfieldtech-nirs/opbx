<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\ExtensionType;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\IvrMenu;
use App\Models\IvrMenuOption;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Services\RoutingSentryService;
use App\Support\PhoneNumberMask;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** T-059a: a Forward extension or a USER `forward_to` dials an outside number only when a whitelist rule matches it. */
class ForwardWhitelistTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'forward-whitelist-api-key';

    private const NUMBER = '+12025550123';

    private const CALL_SID = 'CA-forward-whitelist';

    private Organization $organization;

    private DidNumber $did;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::del('ivr:call:'.self::CALL_SID);
        $this->organization = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->organization->id,
            'domain_name' => 'forward.example.com',
            'domain_requests_api_key' => self::API_KEY,
        ]);
        $this->did = DidNumber::factory()->create([
            'organization_id' => $this->organization->id,
            'phone_number' => '+12125550100',
            'status' => 'active',
        ]);
        $this->mock(RoutingSentryService::class, fn ($mock) => $mock->shouldReceive('checkInbound')->andReturn(['allowed' => true]));
    }

    protected function tearDown(): void
    {
        Redis::del('ivr:call:'.self::CALL_SID);
        parent::tearDown();
    }

    public function test_a_forward_extension_dials_a_whitelisted_number_exactly_as_before(): void
    {
        $this->whitelistUs();
        $this->routeDidTo($this->extensionOf(ExtensionType::FORWARD, '2100', self::NUMBER));

        $xml = $this->inboundCall();

        $this->assertStringContainsString('<Number>'.self::NUMBER.'</Number>', $xml);
        $this->assertStringNotContainsString('trunks=', $xml);
        $this->assertStringNotContainsString('callerId=', $xml);
    }

    public function test_a_forward_extension_with_no_rule_answers_like_one_with_no_forward_to(): void
    {
        $this->routeDidTo($this->extensionOf(ExtensionType::FORWARD, '2100', self::NUMBER));
        $skipped = $this->inboundCall();
        $this->routeDidTo($this->extensionOf(ExtensionType::FORWARD, '2101', ''));

        $unconfigured = $this->inboundCall();

        $this->assertSame($unconfigured, $skipped);
        $this->assertStringNotContainsString('12025550123', $skipped);
        $this->assertStringNotContainsString('<Dial', $skipped);
    }

    public function test_a_forward_extension_to_a_short_plus_value_is_never_dialed(): void
    {
        $this->whitelistUs();
        $this->routeDidTo($this->extensionOf(ExtensionType::FORWARD, '2100', '+123456'));

        $xml = $this->inboundCall();

        $this->assertStringNotContainsString('<Number>', $xml);
        $this->assertStringNotContainsString('<Dial', $xml);
    }

    public function test_a_forward_extension_reached_through_an_ivr_option_is_skipped_the_same_way(): void
    {
        $menu = IvrMenu::factory()->active()->create(['organization_id' => $this->organization->id, 'max_turns' => 3]);
        IvrMenuOption::create([
            'ivr_menu_id' => $menu->id, 'input_digits' => '2', 'description' => 'Forward',
            'destination_type' => 'extension', 'destination_id' => $this->extensionOf(ExtensionType::FORWARD, '2100', self::NUMBER)->id, 'priority' => 1,
        ]);
        $this->did->update(['routing_type' => 'ivr_menu', 'routing_config' => ['ivr_menu_id' => $menu->id]]);
        $this->inboundCall();

        $xml = $this->postJson(route('voice.ivr-input', ['menu_id' => $menu->id], false), $this->payload(['Digits' => '2']), $this->headers())
            ->assertOk()->getContent();

        $this->assertStringContainsString('Forward destination not configured', $xml);
        $this->assertStringNotContainsString('12025550123', $xml);
    }

    public function test_a_user_forward_with_no_rule_rings_the_users_own_extension(): void
    {
        $this->routeDidTo($this->extensionOf(ExtensionType::USER, '2001', self::NUMBER));

        $xml = $this->inboundCall();

        $this->assertStringContainsString('<Number>2001</Number>', $xml);
        $this->assertStringNotContainsString('12025550123', $xml);
    }

    public function test_a_user_forward_with_a_rule_is_dialed_as_before(): void
    {
        $this->whitelistUs();
        $this->routeDidTo($this->extensionOf(ExtensionType::USER, '2001', self::NUMBER));

        $xml = $this->inboundCall();

        $this->assertStringContainsString('<Number>'.self::NUMBER.'</Number>', $xml);
        $this->assertStringNotContainsString('<Number>2001</Number>', $xml);
    }

    /** @return array<string, array{0: ExtensionType, 1: string}> */
    public static function forwardingTypes(): array
    {
        return ['forward extension' => [ExtensionType::FORWARD, '2100'], 'user forward' => [ExtensionType::USER, '2001']];
    }

    #[DataProvider('forwardingTypes')]
    public function test_a_bare_number_with_a_rule_is_dialed_with_a_plus(ExtensionType $type, string $number): void
    {
        $this->whitelistUs();
        OutboundWhitelist::query()->withoutGlobalScopes()->update(['destination_prefix' => '+1202']);
        $this->routeDidTo($this->extensionOf($type, $number, '12025550123'));

        $xml = $this->inboundCall();

        $this->assertStringContainsString('<Number>'.self::NUMBER.'</Number>', $xml);
        $this->assertSame('12025550123', Extension::query()->withoutGlobalScopes()->where('extension_number', $number)->sole()->configuration['forward_to']);
    }

    /** Extension numbers are 3 to 5 digits, so the longest one never becomes an outside number. */
    #[DataProvider('forwardingTypes')]
    public function test_a_five_digit_internal_extension_target_gets_no_plus(ExtensionType $type, string $number): void
    {
        $this->whitelistUs();
        $this->extensionOf(ExtensionType::USER, '99999', '');
        $this->routeDidTo($this->extensionOf($type, $number, '99999'));

        $xml = $this->inboundCall();

        $this->assertStringContainsString('99999', $xml);
        $this->assertStringNotContainsString('+99999', $xml);
    }

    #[DataProvider('forwardingTypes')]
    public function test_a_bare_number_with_no_rule_is_not_dialed(ExtensionType $type, string $number): void
    {
        $this->routeDidTo($this->extensionOf($type, $number, '12025550123'));

        $this->assertStringNotContainsString('12025550123', $this->inboundCall());
    }

    public function test_a_forward_extension_to_an_internal_extension_dials_it_unchanged(): void
    {
        $this->extensionOf(ExtensionType::USER, '2999', '');
        $this->routeDidTo($this->extensionOf(ExtensionType::FORWARD, '2100', '2999'));

        $xml = $this->inboundCall();

        $this->assertStringContainsString('2999', $xml);
        $this->assertStringNotContainsString('+2999', $xml);
    }

    /** @return array<string, array{0: string}> */
    public static function sipForwards(): array
    {
        return ['lower case' => ['sip:+12025550123@gateway.example.com'], 'upper case' => ['SIP:+12025550123@gateway.example.com']];
    }

    #[DataProvider('sipForwards')]
    public function test_a_user_forward_to_a_sip_uri_is_skipped_even_with_a_rule(string $forwardTo): void
    {
        $this->whitelistUs();
        $this->routeDidTo($this->extensionOf(ExtensionType::USER, '2001', $forwardTo));
        $logged = $this->captureLogs();

        $xml = $this->inboundCall();

        $this->assertStringContainsString('<Number>2001</Number>', $xml);
        $this->assertStringNotContainsString('gateway.example.com', $xml);
        $this->assertSingleMaskedSkipWarning($logged, 'user_forward');
    }

    #[DataProvider('sipForwards')]
    public function test_a_forward_extension_to_a_sip_uri_answers_unavailable_even_with_a_rule(string $forwardTo): void
    {
        $this->whitelistUs();
        $this->routeDidTo($this->extensionOf(ExtensionType::FORWARD, '2100', $forwardTo));
        $logged = $this->captureLogs();

        $xml = $this->inboundCall();

        $this->assertStringContainsString('Forward destination not configured', $xml);
        $this->assertStringNotContainsString('<Dial', $xml);
        $this->assertStringNotContainsString('gateway.example.com', $xml);
        $this->assertSingleMaskedSkipWarning($logged, 'forward_extension');
    }

    /** @return array<string, array{0: string}> */
    public static function spokenForwardValues(): array
    {
        return [
            'a digit string that is no extension' => ['123456'],
            'a spaced number with a rule' => ['+1 202 555 0123'],
        ];
    }

    #[DataProvider('spokenForwardValues')]
    public function test_a_forward_extension_never_speaks_its_target_when_no_extension_matches(string $forwardTo): void
    {
        $this->whitelistUs();
        $this->routeDidTo($this->extensionOf(ExtensionType::FORWARD, '2100', $forwardTo));

        $xml = $this->inboundCall();

        $this->assertStringContainsString('Forward destination not configured', $xml);
        $this->assertStringNotContainsString('123456', $xml);
        $this->assertStringNotContainsString('202 555', $xml);
    }

    public function test_a_forward_extension_never_speaks_an_inactive_target_extension_number(): void
    {
        $this->extensionOf(ExtensionType::USER, '2999', 'x')->update(['status' => 'inactive']);
        $this->routeDidTo($this->extensionOf(ExtensionType::FORWARD, '2100', '2999'));

        $xml = $this->inboundCall();

        $this->assertStringContainsString('Forward destination not configured', $xml);
        $this->assertStringNotContainsString('2999', $xml);
    }

    public function test_a_user_forward_that_passes_the_gate_but_is_not_dialable_speaks_no_number(): void
    {
        $this->whitelistUs();
        $this->routeDidTo($this->extensionOf(ExtensionType::USER, '2001', '+1 202 555 0123'));

        $xml = $this->inboundCall();

        $this->assertStringNotContainsString('202 555', $xml);
        $this->assertStringNotContainsString('2025550123', $xml);
    }

    private function assertSingleMaskedSkipWarning(\ArrayObject $logged, string $source, string $reason = 'sip_address'): void
    {
        $warnings = array_values(array_filter($logged->getArrayCopy(), fn (array $line) => $line[0] === 'warning' && str_starts_with($line[1], 'Forward skipped')));
        $this->assertCount(1, $warnings);
        $this->assertSame($source, $warnings[0][2]['source']);
        $this->assertSame($reason, $warnings[0][2]['reason']);
        $this->assertSame('***0123', $warnings[0][2]['forward_to']);
        foreach ($logged->getArrayCopy() as $line) {
            $this->assertStringNotContainsString('gateway.example.com', json_encode($line));
        }
    }

    public function test_a_skipped_forward_writes_one_masked_warning_and_no_log_holds_the_number(): void
    {
        $extension = $this->extensionOf(ExtensionType::FORWARD, '2100', self::NUMBER);
        $this->routeDidTo($extension);
        $logged = $this->captureLogs();

        $this->inboundCall();

        $warnings = array_values(array_filter($logged->getArrayCopy(), fn (array $line) => $line[0] === 'warning' && str_starts_with($line[1], 'Forward skipped')));
        $this->assertCount(1, $warnings);
        $this->assertSame(
            ['source' => 'forward_extension', 'extension_id' => $extension->id, 'organization_id' => $this->organization->id, 'forward_to' => '***0123', 'reason' => 'no_whitelist_rule'],
            $warnings[0][2],
        );
        foreach ($logged->getArrayCopy() as $line) {
            $this->assertStringNotContainsString('12025550123', json_encode($line));
        }
    }

    public function test_a_skipped_user_forward_logs_the_user_forward_source(): void
    {
        $extension = $this->extensionOf(ExtensionType::USER, '2001', self::NUMBER);
        $this->routeDidTo($extension);
        $logged = $this->captureLogs();

        $this->inboundCall();

        $warnings = array_values(array_filter($logged->getArrayCopy(), fn (array $line) => $line[0] === 'warning' && str_starts_with($line[1], 'Forward skipped')));
        $this->assertCount(1, $warnings);
        $this->assertSame('user_forward', $warnings[0][2]['source']);
        $this->assertSame($extension->id, $warnings[0][2]['extension_id']);
    }

    public function test_an_unreachable_target_extension_warns_with_organization_and_a_not_found_reason(): void
    {
        $extension = $this->extensionOf(ExtensionType::FORWARD, '2100', '2999');
        $this->routeDidTo($extension);
        $logged = $this->captureLogs();

        $this->inboundCall();

        $this->assertUnreachableWarning($logged, $extension, 'not_found');
    }

    public function test_an_inactive_target_extension_warns_with_an_inactive_reason(): void
    {
        $this->extensionOf(ExtensionType::USER, '2999', 'x')->update(['status' => 'inactive']);
        $extension = $this->extensionOf(ExtensionType::FORWARD, '2100', '2999');
        $this->routeDidTo($extension);
        $logged = $this->captureLogs();

        $this->inboundCall();

        $this->assertUnreachableWarning($logged, $extension, 'inactive');
    }

    private function assertUnreachableWarning(\ArrayObject $logged, Extension $extension, string $reason): void
    {
        $warnings = array_values(array_filter($logged->getArrayCopy(), fn (array $line) => $line[0] === 'warning' && str_starts_with($line[1], 'ForwardRoutingStrategy:')));
        $this->assertCount(1, $warnings);
        $this->assertSame(
            ['extension_id' => $extension->id, 'organization_id' => $this->organization->id, 'reason' => $reason, 'forward_to' => PhoneNumberMask::mask('2999')],
            $warnings[0][2],
        );
    }

    public function test_an_allowed_forward_writes_no_skip_line(): void
    {
        $this->whitelistUs();
        $this->routeDidTo($this->extensionOf(ExtensionType::FORWARD, '2100', self::NUMBER));
        $logged = $this->captureLogs();

        $this->inboundCall();

        $this->assertSame([], array_filter($logged->getArrayCopy(), fn (array $line) => str_starts_with($line[1], 'Forward skipped')));
    }

    private function extensionOf(ExtensionType $type, string $number, string $forwardTo): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->organization->id,
            'extension_number' => $number,
            'type' => $type,
            'status' => 'active',
            'configuration' => ['forward_to' => $forwardTo],
        ]);
    }

    private function routeDidTo(Extension $extension): void
    {
        $this->did->update(['routing_type' => 'extension', 'routing_config' => ['extension_id' => $extension->id]]);
    }

    private function whitelistUs(): void
    {
        OutboundWhitelist::factory()->create([
            'organization_id' => $this->organization->id,
            'destination_country' => 'US',
            'destination_prefix' => null,
            'outbound_trunk_name' => 'trunk-us',
            'status' => 'active',
        ]);
    }

    private function inboundCall(): string
    {
        return $this->postJson(route('voice.route'), $this->payload(), $this->headers())->assertOk()->getContent();
    }

    /** @return array<string, string> */
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'From' => '+19875550111', 'To' => $this->did->phone_number, 'Direction' => 'inbound',
            'CallSid' => self::CALL_SID, 'Domain' => 'forward.example.com',
        ];
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['Authorization' => 'Bearer '.self::API_KEY, 'Accept' => 'application/xml'];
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
