<?php

declare(strict_types=1);

namespace Tests\Unit\CallOrigination;

use App\Enums\CallOriginationPartyType;
use App\Models\CallOrigination;
use App\Models\Organization;
use App\Services\CallOrigination\OriginationCategoryResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class OriginationCategoryResolverTest extends TestCase
{
    use RefreshDatabase;

    private function rowFor(Organization $org, CallOriginationPartyType $origin, string $token): CallOrigination
    {
        $row = CallOrigination::factory()->create(['organization_id' => $org->id, 'origin_type' => $origin]);
        $row->forceFill(['session_token' => $token])->save();

        return $row;
    }

    public function test_an_extension_origin_is_internal_and_an_outside_origin_is_outbound(): void
    {
        $org = Organization::factory()->create();
        $this->rowFor($org, CallOriginationPartyType::EXTENSION, 'tok-ext');
        $this->rowFor($org, CallOriginationPartyType::EXTERNAL, 'tok-out');
        $resolver = app(OriginationCategoryResolver::class);

        $this->assertSame('internal', $resolver->forSession($org->id, 'tok-ext'));
        $this->assertSame('outbound', $resolver->forSession($org->id, 'tok-out'));
    }

    public function test_an_unknown_token_has_no_category(): void
    {
        $org = Organization::factory()->create();

        $this->assertNull(app(OriginationCategoryResolver::class)->forSession($org->id, 'tok-none'));
    }

    public function test_a_token_that_differs_only_in_case_is_an_ordinary_call(): void
    {
        $org = Organization::factory()->create();
        $this->rowFor($org, CallOriginationPartyType::EXTERNAL, 'Tok-Mixed');
        $resolver = app(OriginationCategoryResolver::class);

        $this->assertNull($resolver->forSession($org->id, 'tok-mixed'));
        $this->assertSame('inbound', $resolver->forSessionOrOrdinary($org->id, 'tok-mixed'));
        $this->assertSame('outbound', $resolver->forSession($org->id, 'Tok-Mixed'));
    }

    public function test_a_token_of_another_organization_has_no_category(): void
    {
        $owner = Organization::factory()->create();
        $other = Organization::factory()->create();
        $this->rowFor($owner, CallOriginationPartyType::EXTERNAL, 'tok-owned');

        $this->assertNull(app(OriginationCategoryResolver::class)->forSession($other->id, 'tok-owned'));
    }

    /** @return array<string, array{string}> */
    public static function storableCategories(): array
    {
        return ['internal' => ['internal'], 'outbound' => ['outbound']];
    }

    #[DataProvider('storableCategories')]
    public function test_a_remembered_category_is_returned_for_a_session_with_no_row(string $category): void
    {
        $resolver = app(OriginationCategoryResolver::class);

        $resolver->remember(7, 'tok-stored', $category);

        $this->assertSame($category, $resolver->forSession(7, 'tok-stored'));
        $this->assertSame($category, $resolver->forSessionOrOrdinary(7, 'tok-stored'));
    }

    #[DataProvider('unstorableCategories')]
    public function test_only_internal_and_outbound_are_remembered(string $category): void
    {
        $resolver = app(OriginationCategoryResolver::class);

        $resolver->remember(7, 'tok-stored', $category);

        $this->assertFalse(Cache::has('callcategory:7:tok-stored'));
        $this->assertNull($resolver->forSession(7, 'tok-stored'));
    }

    /** @return array<string, array{string}> */
    public static function unstorableCategories(): array
    {
        return ['inbound' => ['inbound'], 'anything else' => ['record-everything'], 'empty' => ['']];
    }

    public function test_a_remembered_category_of_another_organization_is_not_returned(): void
    {
        $resolver = app(OriginationCategoryResolver::class);
        $resolver->remember(7, 'tok-stored', 'internal');

        $this->assertNull($resolver->forSession(8, 'tok-stored'));
    }

    public function test_a_remembered_category_needs_the_exact_token(): void
    {
        $resolver = app(OriginationCategoryResolver::class);
        $resolver->remember(7, 'Tok-Stored', 'internal');

        $this->assertNull($resolver->forSession(7, 'tok-stored'));
    }

    public function test_the_origination_row_wins_over_a_remembered_category(): void
    {
        $org = Organization::factory()->create();
        $this->rowFor($org, CallOriginationPartyType::EXTERNAL, 'tok-both');
        $resolver = app(OriginationCategoryResolver::class);
        $resolver->remember($org->id, 'tok-both', 'internal');

        $this->assertSame('outbound', $resolver->forSession($org->id, 'tok-both'));
    }

    public function test_a_remembered_category_expires_after_four_hours(): void
    {
        $resolver = app(OriginationCategoryResolver::class);
        $resolver->remember(7, 'tok-stored', 'internal');

        $this->travel(14399)->seconds();
        $this->assertSame('internal', $resolver->forSession(7, 'tok-stored'));

        $this->travel(2)->seconds();
        $this->assertNull($resolver->forSession(7, 'tok-stored'));
    }

    public function test_a_failing_cache_write_does_not_fail_the_call(): void
    {
        Cache::shouldReceive('put')->once()->andThrow(new RuntimeException('cache down'));

        app(OriginationCategoryResolver::class)->remember(7, 'tok-stored', 'internal');

        $this->assertTrue(true);
    }
}
