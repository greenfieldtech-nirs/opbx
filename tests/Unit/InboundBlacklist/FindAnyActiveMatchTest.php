<?php

declare(strict_types=1);

namespace Tests\Unit\InboundBlacklist;

use App\Models\InboundBlacklist;
use App\Models\Organization;
use App\Services\InboundBlacklist\InboundBlacklistService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class FindAnyActiveMatchTest extends TestCase
{
    use RefreshDatabase;

    private const NUMBER = '+12025550123';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::factory()->create();
    }

    private function entry(string $type, string $pattern, array $attributes = []): InboundBlacklist
    {
        return InboundBlacklist::create($attributes + [
            'organization_id' => $this->org->id,
            'match_type' => $type,
            'caller_id_pattern' => $pattern,
            'is_global' => true,
            'rejection_strategy' => 'drop',
            'status' => 'active',
        ]);
    }

    private function find(string $number = self::NUMBER, ?int $organizationId = null): ?InboundBlacklist
    {
        return app(InboundBlacklistService::class)->findAnyActiveMatch($number, $organizationId ?? $this->org->id);
    }

    public function test_it_matches_an_exact_entry_stored_with_plus_digits_only_or_nationally(): void
    {
        foreach (['+12025550123', '12025550123', '2025550123'] as $stored) {
            $entry = $this->entry('exact', $stored);

            $this->assertSame($entry->id, $this->find()?->id, $stored);
            $entry->delete();
        }
    }

    public function test_it_matches_prefix_and_wildcard_entries_in_each_form(): void
    {
        foreach ([['prefix', '202555'], ['prefix', '1202555'], ['wildcard', '+1202555*'], ['wildcard', '202555*']] as [$type, $stored]) {
            $entry = $this->entry($type, $stored);

            $this->assertNotNull($this->find(), "$type $stored");
            $entry->delete();
        }
    }

    /** @return array<string, array{string, string, string}> number, match type, stored pattern */
    public static function trunkPrefixAndInternationalForms(): array
    {
        return [
            'UK national exact' => ['+442071838750', 'exact', '02071838750'],
            'UK 00 exact' => ['+442071838750', 'exact', '00442071838750'],
            'UK national wildcard' => ['+442071838750', 'wildcard', '020718*'],
            'UK 00 prefix' => ['+442071838750', 'prefix', '0044207'],
            'IL national exact' => ['+972501234567', 'exact', '0501234567'],
            'IL 00 exact' => ['+972501234567', 'exact', '00972501234567'],
            'IL national wildcard' => ['+972501234567', 'wildcard', '05012*'],
            'NANP 00 exact' => [self::NUMBER, 'exact', '0012025550123'],
        ];
    }

    #[DataProvider('trunkPrefixAndInternationalForms')]
    public function test_it_matches_entries_stored_with_the_trunk_prefix_or_00(string $number, string $type, string $stored): void
    {
        $entry = $this->entry($type, $stored);

        $this->assertSame($entry->id, $this->find($number)?->id);
    }

    public function test_it_does_not_match_a_different_uk_number_in_trunk_prefix_form(): void
    {
        $this->entry('exact', '02071838751');

        $this->assertNull($this->find('+442071838750'));
    }

    public function test_it_ignores_inactive_entries_and_other_organizations(): void
    {
        $this->entry('exact', self::NUMBER, ['status' => 'inactive']);
        $this->entry('exact', self::NUMBER, ['organization_id' => Organization::factory()->create()->id]);

        $this->assertNull($this->find());
    }

    public function test_it_does_not_match_a_different_number_and_never_counts_a_block(): void
    {
        $entry = $this->entry('exact', '2025550999');
        $match = $this->entry('exact', self::NUMBER);

        $this->assertSame($match->id, $this->find()?->id);
        $this->assertSame(0, $match->fresh()->blocked_count);
        $this->assertSame(0, $entry->fresh()->blocked_count);
    }

    public function test_it_finds_an_entry_scoped_to_a_did(): void
    {
        $entry = $this->entry('exact', self::NUMBER, ['is_global' => false]);

        $this->assertSame($entry->id, $this->find()?->id);
    }
}
