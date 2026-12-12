<?php

declare(strict_types=1);

namespace Tests\Unit\CallOrigination;

use App\Enums\OriginationValueKind;
use App\Models\DidNumber;
use App\Models\Organization;
use App\Services\CallOrigination\OriginationClassifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class OriginationClassifierTest extends TestCase
{
    use RefreshDatabase;

    private const VALID_E164 = '+12025550123';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::factory()->create();
    }

    private function classify(string $value): array
    {
        $result = app(OriginationClassifier::class)->classify($value, $this->org->id);

        return [$result->kind, $result->number];
    }

    /** @return array<string, array{string, OriginationValueKind, string}> */
    public static function classifications(): array
    {
        return [
            'extension' => ['101', OriginationValueKind::EXTENSION, '101'],
            'padded extension is trimmed' => [' 101 ', OriginationValueKind::EXTENSION, '101'],
            'short digits are an extension, not an external number' => ['5550100', OriginationValueKind::EXTENSION, '5550100'],
            'leading zero digits' => ['0501234', OriginationValueKind::EXTENSION, '0501234'],
            'valid E.164' => [self::VALID_E164, OriginationValueKind::EXTERNAL, self::VALID_E164],
            'trailing newline is trimmed, not rejected' => ["101\n", OriginationValueKind::EXTENSION, '101'],
            'trunk 0 after the country code is canonicalized' => ['+4402071838750', OriginationValueKind::EXTERNAL, '+442071838750'],
            'padded E.164 is trimmed' => [' +12025550123 ', OriginationValueKind::EXTERNAL, self::VALID_E164],
            'letters' => ['abc', OriginationValueKind::INVALID, 'abc'],
            'star code' => ['*101#', OriginationValueKind::INVALID, '*101#'],
            'SIP URI' => ['sip:101@example.com', OriginationValueKind::INVALID, 'sip:101@example.com'],
            'coach code' => ['spy_101', OriginationValueKind::INVALID, 'spy_101'],
            'E.164 below 7 digits' => ['+123456', OriginationValueKind::INVALID, '+123456'],
            'E.164 above 15 digits' => ['+1202555012345678', OriginationValueKind::INVALID, '+1202555012345678'],
            'E.164 libphonenumber rejects' => ['+15550100123', OriginationValueKind::INVALID, '+15550100123'],
            'plus with letters' => ['+abc', OriginationValueKind::INVALID, '+abc'],
            'full-width digits' => ['１０１', OriginationValueKind::INVALID, '１０１'],
            'Arabic-Indic digits' => ['١٠١', OriginationValueKind::INVALID, '١٠١'],
            'trailing newline inside the value' => ["101\n102", OriginationValueKind::INVALID, "101\n102"],
            'empty' => ['', OriginationValueKind::INVALID, ''],
        ];
    }

    #[DataProvider('classifications')]
    public function test_a_value_is_classified_and_normalized(string $value, OriginationValueKind $kind, string $number): void
    {
        $this->assertSame([$kind, $number], $this->classify($value));
    }

    public function test_an_active_did_of_the_organization_is_an_own_did(): void
    {
        DidNumber::factory()->create(['organization_id' => $this->org->id, 'phone_number' => self::VALID_E164, 'status' => 'active']);

        $this->assertSame([OriginationValueKind::OWN_DID, self::VALID_E164], $this->classify(self::VALID_E164));
    }

    public function test_an_inactive_did_is_external(): void
    {
        DidNumber::factory()->create(['organization_id' => $this->org->id, 'phone_number' => self::VALID_E164, 'status' => 'inactive']);

        $this->assertSame(OriginationValueKind::EXTERNAL, $this->classify(self::VALID_E164)[0]);
    }

    public function test_a_did_of_another_organization_is_external(): void
    {
        $other = Organization::factory()->create();
        DidNumber::factory()->create(['organization_id' => $other->id, 'phone_number' => self::VALID_E164, 'status' => 'active']);

        $this->assertSame(OriginationValueKind::EXTERNAL, $this->classify(self::VALID_E164)[0]);
    }
}
