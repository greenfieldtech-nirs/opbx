<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Models\ApiKey;
use App\Models\CallOrigination;
use App\Models\Organization;
use App\Scopes\OrganizationScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CallOriginationIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_query_without_an_auth_context_returns_no_rows(): void
    {
        CallOrigination::factory()->create();

        $this->assertSame(0, CallOrigination::count());
        $this->assertSame(1, OrganizationScope::bypass(fn () => CallOrigination::count()));
    }

    public function test_deleting_the_api_key_nulls_the_foreign_key_and_keeps_the_row(): void
    {
        $org = Organization::factory()->create();
        $key = ApiKey::factory()->create(['organization_id' => $org->id]);
        $call = CallOrigination::factory()->for($org)->create(['api_key_id' => $key->id]);

        $key->delete();

        $row = OrganizationScope::bypass(fn () => CallOrigination::find($call->id));
        $this->assertNotNull($row);
        $this->assertNull($row->api_key_id);
    }

    public function test_deleting_the_organization_cascades_to_its_calls_only(): void
    {
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        CallOrigination::factory()->for($orgA)->create();
        $keep = CallOrigination::factory()->for($orgB)->create();

        $orgA->forceDelete(); // Organization is soft-deleted by delete(); the FK cascade fires on a real delete

        $ids = OrganizationScope::bypass(fn () => CallOrigination::pluck('id')->all());
        $this->assertSame([$keep->id], $ids);
    }
}
