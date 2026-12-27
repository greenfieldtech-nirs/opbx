<?php

declare(strict_types=1);

namespace Tests\Unit\VoiceRouting;

use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Services\PhoneNumberService;
use App\Services\VoiceRouting\OutboundRoutingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * T-024 / SR-07: an ISO-region whitelist rule matches only numbers of that region;
 * calling-code rules keep matching the whole calling code.
 * Numbers are libphonenumber example numbers (valid, fictional).
 */
class OutboundWhitelistRegionMatchTest extends TestCase
{
    use RefreshDatabase;

    private const US = '+12025550123';

    private const CA = '+15062345678';

    private const JM = '+18765230123';

    private const RU = '+73011234567';

    private const KZ = '+77123456789';

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
    }

    public function test_us_rule_matches_us_number_only(): void
    {
        $rule = $this->rule('US');

        $this->assertSame($rule->id, $this->match(self::US)?->id);
        $this->assertNull($this->match(self::CA));
        $this->assertNull($this->match(self::JM));
    }

    public function test_ca_and_jm_rules_match_their_own_number(): void
    {
        $ca = $this->rule('CA');
        $jm = $this->rule('JM');

        $this->assertSame($ca->id, $this->match(self::CA)?->id);
        $this->assertNull($this->match(self::US));
        $this->assertSame($jm->id, $this->match(self::JM)?->id);
    }

    #[DataProvider('plusOneRules')]
    public function test_plus_one_calling_code_rules_match_every_plus_one_number(string $country): void
    {
        $rule = $this->rule($country);

        foreach ([self::US, self::CA, self::JM] as $number) {
            $this->assertSame($rule->id, $this->match($number)?->id, $number);
        }
    }

    public static function plusOneRules(): array
    {
        return [['1'], ['+1']];
    }

    public function test_ru_rule_matches_ru_but_not_kz(): void
    {
        $rule = $this->rule('RU');

        $this->assertSame($rule->id, $this->match(self::RU)?->id);
        $this->assertNull($this->match(self::KZ));
    }

    public function test_kz_rule_matches_kz_only(): void
    {
        $rule = $this->rule('KZ');

        $this->assertSame($rule->id, $this->match(self::KZ)?->id);
        $this->assertNull($this->match(self::RU));
    }

    public function test_seven_calling_code_rule_matches_ru_and_kz(): void
    {
        $rule = $this->rule('7');

        $this->assertSame($rule->id, $this->match(self::RU)?->id);
        $this->assertSame($rule->id, $this->match(self::KZ)?->id);
    }

    public function test_longer_prefix_still_wins_between_two_matching_rules(): void
    {
        $this->rule('US', '+1');
        $longer = $this->rule('US', '+1202');

        $this->assertSame($longer->id, $this->match(self::US)?->id);
    }

    public function test_number_without_a_region_matches_no_iso_rule(): void
    {
        $this->rule('US');

        $this->assertNull($this->match('+15551234567'));
    }

    public function test_plus_one_rule_still_matches_a_number_without_a_region(): void
    {
        $rule = $this->rule('+1');

        $this->assertSame($rule->id, $this->match('+15551234567')?->id);
    }

    #[DataProvider('nonGeographicNumbers')]
    public function test_non_geographic_number_matches_no_iso_rule_even_one_stored_as_001(string $number): void
    {
        $this->rule('001');
        $this->rule('US');

        $this->assertNull($this->match($number));
    }

    public static function nonGeographicNumbers(): array
    {
        return [['+80012345678'], ['+882345678901']];
    }

    #[DataProvider('regionOfNumberCases')]
    public function test_region_of_number(string $number, ?string $expected): void
    {
        $this->assertSame($expected, app(PhoneNumberService::class)->regionOfNumber($number));
    }

    public static function regionOfNumberCases(): array
    {
        return [
            'us' => ['+12025550123', 'US'],
            'ca' => ['+15062345678', 'CA'],
            'kz' => ['+77123456789', 'KZ'],
            'unparseable' => ['abc', null],
            'plus one without region' => ['+15551234567', null],
            'non-geographic 800' => ['+80012345678', null],
            'non-geographic 882' => ['+882345678901', null],
        ];
    }

    private function rule(string $country, ?string $prefix = null): OutboundWhitelist
    {
        return OutboundWhitelist::factory()->create([
            'organization_id' => $this->organization->id,
            'destination_country' => $country,
            'destination_prefix' => $prefix,
            'outbound_trunk_name' => 'trunk-'.$country,
            'status' => 'active',
        ]);
    }

    private function match(string $number): ?OutboundWhitelist
    {
        $method = new \ReflectionMethod(OutboundRoutingService::class, 'findOutboundWhitelistEntry');

        return $method->invoke(app(OutboundRoutingService::class), $this->organization->id, $number);
    }
}
