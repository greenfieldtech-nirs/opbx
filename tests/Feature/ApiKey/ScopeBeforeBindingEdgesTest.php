<?php

declare(strict_types=1);

namespace Tests\Feature\ApiKey;

use App\Enums\UserRole;
use App\Models\BusinessHoursSchedule;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\Recording;
use App\Models\User;
use App\Services\ApiKeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * T-061 edges: the tenant check and the limiter now run before route-model binding, so a
 * suspended organization answers 403 for any id, session users keep their 404s, and
 * operate-as is unaffected.
 */
final class ScopeBeforeBindingEdgesTest extends TestCase
{
    use RefreshDatabase;

    private function token(Organization $org, string $resource): string
    {
        return app(ApiKeyService::class)->create(
            organizationId: $org->id, name: 'k', permissions: [['resource' => $resource, 'level' => 'read']], createdBy: null,
        )[1];
    }

    public function test_key_with_grant_of_a_suspended_org_gets_403_for_existing_and_unknown_ids(): void
    {
        $org = Organization::factory()->create();
        $extension = Extension::factory()->create(['organization_id' => $org->id]);
        $token = $this->token($org, 'extensions');
        $this->withToken($token)->getJson('/api/v1/extensions/'.$extension->id)->assertOk();

        $org->update(['status' => 'suspended']);

        $existing = $this->withToken($token)->getJson('/api/v1/extensions/'.$extension->id)->assertForbidden()->getContent();
        $missing = $this->withToken($token)->getJson('/api/v1/extensions/999999')->assertForbidden()->getContent();
        $this->assertSame($existing, $missing);
    }

    public function test_session_user_of_a_suspended_org_gets_403_for_existing_and_unknown_ids(): void
    {
        $org = Organization::factory()->suspended()->create();
        $extension = Extension::factory()->create(['organization_id' => $org->id]);
        Sanctum::actingAs(User::factory()->create(['organization_id' => $org->id, 'role' => UserRole::OWNER]));

        $this->getJson('/api/v1/extensions/'.$extension->id)->assertForbidden();
        $this->getJson('/api/v1/extensions/999999')->assertForbidden();
    }

    public function test_session_user_keeps_404_for_missing_and_foreign_ids(): void
    {
        $org = Organization::factory()->create();
        $foreign = Extension::factory()->create(['organization_id' => Organization::factory()]);
        $own = Extension::factory()->create(['organization_id' => $org->id]);
        Sanctum::actingAs(User::factory()->create(['organization_id' => $org->id, 'role' => UserRole::OWNER]));

        $this->getJson('/api/v1/extensions/'.$own->id)->assertOk();
        $this->getJson('/api/v1/extensions/999999')->assertNotFound();
        $this->getJson('/api/v1/extensions/'.$foreign->id)->assertNotFound();
    }

    public function test_operate_as_resolves_the_target_org_and_still_404s_unknown_ids(): void
    {
        $home = Organization::factory()->create();
        $target = Organization::factory()->create();
        $extension = Extension::factory()->create(['organization_id' => $target->id]);
        $manager = User::factory()->create([
            'organization_id' => $home->id, 'role' => UserRole::OWNER, 'is_platform_manager' => true,
        ]);
        $header = ['X-Operate-As-Organization' => (string) $target->id];

        $this->asManager($manager, $header, '/api/v1/extensions/'.$extension->id)->assertOk();
        $this->asManager($manager, $header, '/api/v1/extensions/999999')->assertNotFound();
    }

    public function test_operate_as_requests_count_toward_the_target_org_limit(): void
    {
        config(['rate_limiting.organization.api' => ['max_attempts' => 2, 'per_minutes' => 1]]);
        $home = Organization::factory()->create();
        $target = Organization::factory()->create();
        $manager = User::factory()->create([
            'organization_id' => $home->id, 'role' => UserRole::OWNER, 'is_platform_manager' => true,
        ]);
        $header = ['X-Operate-As-Organization' => (string) $target->id];

        $this->asManager($manager, $header, '/api/v1/extensions/999999')->assertNotFound();
        $this->asManager($manager, $header, '/api/v1/extensions/999999')->assertNotFound();
        $this->asManager($manager, $header, '/api/v1/extensions/999999')->assertStatus(429);
    }

    /** The effective user is seeded into the guard, so each request must authenticate the real manager again. */
    private function asManager(User $manager, array $header, string $uri): TestResponse
    {
        Sanctum::actingAs($manager);

        return $this->withHeaders($header)->getJson($uri);
    }

    public function test_recordings_show_gives_identical_403_without_the_grant(): void
    {
        $org = Organization::factory()->create();
        $recording = Recording::factory()->create(['organization_id' => $org->id]);
        $token = $this->token($org, 'business-hours');

        $existing = $this->withToken($token)->getJson('/api/v1/recordings/'.$recording->id)->assertForbidden()->getContent();
        $missing = $this->withToken($token)->getJson('/api/v1/recordings/999999')->assertForbidden()->getContent();
        $this->assertSame($existing, $missing);

        $granted = $this->token($org, 'recordings');
        $this->withToken($granted)->getJson('/api/v1/recordings/999999')->assertNotFound();
    }

    public function test_business_hours_show_gives_identical_403_without_the_grant(): void
    {
        $org = Organization::factory()->create();
        $schedule = BusinessHoursSchedule::factory()->create(['organization_id' => $org->id]);
        $token = $this->token($org, 'extensions');

        $existing = $this->withToken($token)->getJson('/api/v1/business-hours/'.$schedule->id)->assertForbidden()->getContent();
        $missing = $this->withToken($token)->getJson('/api/v1/business-hours/999999')->assertForbidden()->getContent();
        $this->assertSame($existing, $missing);

        $granted = $this->token($org, 'business-hours');
        $this->withToken($granted)->getJson('/api/v1/business-hours/999999')->assertNotFound();
    }
}
