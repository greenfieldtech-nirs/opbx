<?php

declare(strict_types=1);

namespace Tests\Unit\VoiceRouting;

use App\Enums\ExtensionType;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Scopes\OrganizationScope;
use App\Services\VoiceRouting\ForwardTargetPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** T-059a: a forward to an outside number is allowed only when an active whitelist rule of the organization matches it. */
class ForwardTargetPolicyTest extends TestCase
{
    use RefreshDatabase;

    private const US_NUMBER = '+12025550123';

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organization = Organization::factory()->create();
    }

    /** @return array<string, array{0: string}> */
    public static function targetsInsideThePbx(): array
    {
        return [
            'extension number' => ['1001'],
            'six digits' => ['123456'],
        ];
    }

    /** @return array<string, array{0: string}> */
    public static function sipAddresses(): array
    {
        return [
            'sip uri' => ['sip:1001@x'],
            'upper case sip uri carrying a full number' => ['SIP:+12025550123@gateway.example'],
            'sips uri' => ['sips:1001@x'],
        ];
    }

    #[DataProvider('sipAddresses')]
    public function test_a_sip_address_is_refused_even_when_a_rule_exists(string $target): void
    {
        $this->rule('US');

        $this->assertFalse($this->policy()->isAllowed($this->organization->id, $target));
    }

    public function test_a_refused_sip_address_is_logged_masked_and_never_in_full(): void
    {
        Log::spy();

        $this->assertFalse($this->policy()->allowsAtDial($this->organization->id, 'SIP:+12025550123@gateway.example', ['source' => 'user_forward']));
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context) => $context['forward_to'] === '***0123' && ! str_contains(json_encode($context), 'gateway'),
        );
    }

    #[DataProvider('targetsInsideThePbx')]
    public function test_a_target_inside_the_pbx_is_allowed_without_a_whitelist_query(string $target): void
    {
        DB::enableQueryLog();

        $this->assertTrue($this->policy()->isAllowed($this->organization->id, $target));
        $this->assertSame([], DB::getQueryLog());
    }

    #[DataProvider('shortPlusTargets')]
    public function test_a_plus_target_is_outside_at_any_length_and_needs_a_rule(string $target): void
    {
        $this->assertFalse($this->policy()->isAllowed($this->organization->id, $target));
    }

    /** @return array<string, array{0: string}> */
    public static function shortPlusTargets(): array
    {
        return ['six digits' => ['+123456'], 'two digits' => ['+12']];
    }

    public function test_a_junk_plus_number_is_refused_even_when_a_rule_for_its_assigned_region_exists(): void
    {
        $this->rule('GB');

        $this->assertFalse($this->policy()->isAllowed($this->organization->id, '+44999'));
    }

    public function test_an_outside_number_with_an_active_matching_rule_is_allowed(): void
    {
        $this->rule('US');

        $this->assertTrue($this->policy()->isAllowed($this->organization->id, self::US_NUMBER));
    }

    public function test_an_outside_number_with_no_rule_is_refused(): void
    {
        $this->assertFalse($this->policy()->isAllowed($this->organization->id, self::US_NUMBER));
    }

    public function test_an_outside_number_with_an_inactive_rule_is_refused(): void
    {
        $this->rule('US', 'inactive');

        $this->assertFalse($this->policy()->isAllowed($this->organization->id, self::US_NUMBER));
    }

    public function test_an_outside_number_with_a_rule_only_in_another_organization_is_refused(): void
    {
        $this->rule('US', 'active', Organization::factory()->create());

        $this->assertFalse($this->policy()->isAllowed($this->organization->id, self::US_NUMBER));
    }

    public function test_a_ten_digit_number_without_a_plus_and_no_rule_is_refused(): void
    {
        $this->assertFalse($this->policy()->isAllowed($this->organization->id, '2025550123'));
    }

    public function test_a_refused_target_at_dial_time_writes_one_masked_warning(): void
    {
        Log::spy();

        $allowed = $this->policy()->allowsAtDial($this->organization->id, self::US_NUMBER, ['source' => 'forward_extension', 'extension_id' => 7]);

        $this->assertFalse($allowed);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context === [
            'source' => 'forward_extension',
            'extension_id' => 7,
            'organization_id' => $this->organization->id,
            'forward_to' => '***0123',
            'reason' => 'no_whitelist_rule',
        ]);
    }

    public function test_a_refused_sip_target_at_dial_time_logs_the_sip_address_reason(): void
    {
        Log::spy();

        $allowed = $this->policy()->allowsAtDial($this->organization->id, ' SIP:100@example.com', ['source' => 'forward_extension']);

        $this->assertFalse($allowed);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context['reason'] === 'sip_address');
    }

    public function test_an_allowed_target_at_dial_time_writes_no_warning(): void
    {
        $this->rule('US');
        Log::spy();

        $this->assertTrue($this->policy()->allowsAtDial($this->organization->id, self::US_NUMBER, ['source' => 'forward_extension']));
        Log::shouldNotHaveReceived('warning');
    }

    public function test_is_allowed_never_logs_a_warning(): void
    {
        Log::spy();

        $this->assertFalse($this->policy()->isAllowed($this->organization->id, self::US_NUMBER));
        Log::shouldNotHaveReceived('warning');
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function dialableForms(): array
    {
        return [
            'plus and 11 digits' => [self::US_NUMBER, true],
            'plus and 7 digits' => ['+1234567', true],
            'plus and 15 digits' => ['+123456789012345', true],
            'plus and 6 digits' => ['+123456', false],
            'plus and 16 digits' => ['+1234567890123456', false],
            'leading zero after plus' => ['+02025550123', false],
            'digits only' => ['2025550123', false],
            'double zero prefix' => ['0012025550123', false],
            'tel uri' => ['tel:+12025550123', false],
            'trailing newline' => ["+12025550123\n", false],
        ];
    }

    #[DataProvider('dialableForms')]
    public function test_only_a_strict_plus_e164_number_is_dialable(string $target, bool $expected): void
    {
        $this->assertSame($expected, $this->policy()->isDialableE164($target));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function dialTargets(): array
    {
        return [
            'bare 7 digits' => ['1234567', '+1234567'],
            'bare 15 digits' => ['123456789012345', '+123456789012345'],
            'already plus' => [self::US_NUMBER, self::US_NUMBER],
            'extension number' => ['1001', '1001'],
            'six digits' => ['123456', '123456'],
            'sixteen digits' => ['1234567890123456', '1234567890123456'],
            'leading zero' => ['02025550123', '02025550123'],
            'double zero prefix' => ['0012025550123', '0012025550123'],
            'sip' => ['sip:12025550123@x', 'sip:12025550123@x'],
            'spaced' => ['1 202 555 0123', '1 202 555 0123'],
            'trailing newline' => ["12025550123\n", "12025550123\n"],
        ];
    }

    #[DataProvider('dialTargets')]
    public function test_only_a_bare_outside_number_gets_a_plus(string $target, string $expected): void
    {
        $this->assertSame($expected, $this->policy()->dialTarget($target));
    }

    public function test_a_bare_number_matches_a_plus_prefix_rule_like_its_plus_form(): void
    {
        $this->rule('US')->update(['destination_prefix' => '+1202']);

        $this->assertTrue($this->policy()->isAllowed($this->organization->id, self::US_NUMBER));
        $this->assertTrue($this->policy()->isAllowed($this->organization->id, '12025550123'));
        $this->assertFalse($this->policy()->isAllowed($this->organization->id, '13055550123'));
    }

    public function test_a_raw_dial_needs_both_a_dialable_form_and_a_matching_rule(): void
    {
        $this->rule('US');
        $this->extension('1001');

        $this->assertTrue($this->policy()->allowsRawDialAtDial($this->organization->id, self::US_NUMBER, ['source' => 'test']));
        $this->assertTrue($this->policy()->allowsRawDialAtDial($this->organization->id, '1001', ['source' => 'test']));
        $this->assertFalse($this->policy()->allowsRawDialAtDial($this->organization->id, 'sip:1001@x', ['source' => 'test']));
        $this->assertFalse($this->policy()->allowsRawDialAtDial($this->organization->id, '2025550123', ['source' => 'test']));
    }

    public function test_a_raw_dial_to_strict_e164_without_a_rule_is_refused(): void
    {
        $this->assertFalse($this->policy()->allowsRawDialAtDial($this->organization->id, self::US_NUMBER, ['source' => 'test']));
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
            'empty' => [''],
        ];
    }

    #[DataProvider('refusedRawForms')]
    public function test_a_raw_dial_refuses_a_form_that_is_not_an_extension_number_even_with_an_extension_1001(string $target): void
    {
        $this->extension('1001');

        $this->assertFalse($this->policy()->allowsRawDialAtDial($this->organization->id, $target, ['source' => 'test']));
    }

    public function test_a_raw_dial_refuses_an_inactive_user_extension(): void
    {
        $this->extension('1001', status: 'inactive');

        $this->assertFalse($this->policy()->allowsRawDialAtDial($this->organization->id, '1001', ['source' => 'test']));
    }

    public function test_a_raw_dial_refuses_an_extension_that_is_not_a_user(): void
    {
        $this->extension('1001', ExtensionType::FORWARD);

        $this->assertFalse($this->policy()->allowsRawDialAtDial($this->organization->id, '1001', ['source' => 'test']));
    }

    public function test_a_raw_dial_refuses_another_organizations_extension(): void
    {
        $this->extension('1001', organization: Organization::factory()->create());

        $this->assertFalse($this->policy()->allowsRawDialAtDial($this->organization->id, '1001', ['source' => 'test']));
    }

    public function test_a_raw_dial_does_not_depend_on_the_global_organization_scope(): void
    {
        $this->extension('1001');

        $allowed = OrganizationScope::bypass(fn () => $this->policy()->allowsRawDialAtDial($this->organization->id, '1001', ['source' => 'test']));

        $this->assertTrue($allowed);
    }

    public function test_a_raw_dial_refused_for_its_form_runs_no_query(): void
    {
        DB::enableQueryLog();

        $this->assertFalse($this->policy()->allowsRawDialAtDial($this->organization->id, "\u{FF11}\u{FF10}\u{FF10}\u{FF11}", ['source' => 'test']));
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_a_refused_raw_dial_writes_one_masked_warning(): void
    {
        Log::spy();

        $allowed = $this->policy()->allowsRawDialAtDial($this->organization->id, '2025550123', ['source' => 'test']);

        $this->assertFalse($allowed);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context['forward_to'] === '***0123');
    }

    private function policy(): ForwardTargetPolicy
    {
        return app(ForwardTargetPolicy::class);
    }

    private function extension(string $number, ExtensionType $type = ExtensionType::USER, string $status = 'active', ?Organization $organization = null): Extension
    {
        return Extension::factory()->create([
            'organization_id' => ($organization ?? $this->organization)->id,
            'extension_number' => $number,
            'type' => $type,
            'status' => $status,
        ]);
    }

    private function rule(string $country, string $status = 'active', ?Organization $organization = null): OutboundWhitelist
    {
        return OutboundWhitelist::factory()->create([
            'organization_id' => ($organization ?? $this->organization)->id,
            'destination_country' => $country,
            'destination_prefix' => null,
            'outbound_trunk_name' => 'trunk-'.$country,
            'status' => $status,
        ]);
    }
}
