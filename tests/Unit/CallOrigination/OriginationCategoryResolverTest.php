<?php

declare(strict_types=1);

namespace Tests\Unit\CallOrigination;

use App\Enums\CallOriginationPartyType;
use App\Models\CallOrigination;
use App\Models\Organization;
use App\Services\CallOrigination\OriginationCategoryResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
