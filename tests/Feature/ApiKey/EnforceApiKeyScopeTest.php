<?php

declare(strict_types=1);

namespace Tests\Feature\ApiKey;

use App\Models\Extension;
use App\Models\Organization;
use App\Models\User;
use App\Services\ApiKeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class EnforceApiKeyScopeTest extends TestCase
{
    use RefreshDatabase;

    private function keyFor(array $permissions): string
    {
        $org = Organization::factory()->create();
        [, $plaintext] = app(ApiKeyService::class)->create(
            organizationId: $org->id, name: 'k', permissions: $permissions, createdBy: null,
        );

        return $plaintext;
    }

    public function test_read_grant_allows_get_but_blocks_write(): void
    {
        $token = $this->keyFor([['resource' => 'business-hours', 'level' => 'read']]);

        $this->withToken($token)->getJson('/api/v1/business-hours')->assertStatus(200);
        $this->withToken($token)->postJson('/api/v1/business-hours', [])->assertStatus(403);
    }

    public function test_write_grant_allows_write_verbs(): void
    {
        $token = $this->keyFor([['resource' => 'business-hours', 'level' => 'write']]);

        // 422 (validation) is acceptable here — it proves the request passed the
        // scope gate and reached the controller. A 403 would mean the gate blocked it.
        $status = $this->withToken($token)->postJson('/api/v1/business-hours', [])->status();
        $this->assertNotSame(403, $status);
    }

    /**
     * Write implies read: a write grant must permit read verbs (GET). Guards
     * against a regression where WRITE stops covering GET/HEAD.
     */
    public function test_write_grant_permits_read_verbs(): void
    {
        $token = $this->keyFor([['resource' => 'business-hours', 'level' => 'write']]);

        $this->withToken($token)->getJson('/api/v1/business-hours')->assertStatus(200);
    }

    public function test_ungranted_resource_is_forbidden(): void
    {
        $token = $this->keyFor([['resource' => 'business-hours', 'level' => 'read']]);

        $this->withToken($token)->getJson('/api/v1/recordings')->assertStatus(403);
    }

    /**
     * A read grant must block ALL write verbs, not just POST. Guards against a
     * regression that narrows ApiKeyPermissionLevel::permitsMethod to reject
     * only POST while letting PUT/PATCH/DELETE slip through.
     */
    public function test_read_grant_blocks_all_write_verbs(): void
    {
        $token = $this->keyFor([['resource' => 'business-hours', 'level' => 'read']]);

        $this->withToken($token)->putJson('/api/v1/business-hours/1', [])->assertStatus(403);
        $this->withToken($token)->patchJson('/api/v1/business-hours/1', [])->assertStatus(403);
        $this->withToken($token)->deleteJson('/api/v1/business-hours/1')->assertStatus(403);
    }

    /**
     * Deny-by-default cornerstone: a route that is NOT a grantable resource
     * (fromRouteName returns null) must be forbidden for a key even with a read
     * verb. profile.show is a GET a User could call, but is not grantable.
     */
    public function test_non_grantable_route_is_forbidden_even_for_read_verb(): void
    {
        $token = $this->keyFor([['resource' => 'business-hours', 'level' => 'write']]);

        $this->withToken($token)->getJson('/api/v1/profile')->assertStatus(403);
    }

    /**
     * The scope check runs before route-model binding, so a key without the grant
     * cannot tell an existing record from a missing one.
     */
    public function test_ungranted_key_gets_the_same_403_for_existing_and_missing_ids(): void
    {
        $org = Organization::factory()->create();
        $extension = Extension::factory()->create(['organization_id' => $org->id]);
        [, $token] = app(ApiKeyService::class)->create(
            organizationId: $org->id, name: 'k', permissions: [['resource' => 'business-hours', 'level' => 'read']], createdBy: null,
        );

        $existing = $this->withToken($token)->getJson('/api/v1/extensions/'.$extension->id)->assertForbidden()->getContent();
        $missing = $this->withToken($token)->getJson('/api/v1/extensions/999999')->assertForbidden()->getContent();

        $this->assertSame($existing, $missing);
    }

    /** Proves the key principal was already resolved when the scope check ran. */
    public function test_granted_key_still_gets_200_for_existing_and_404_for_missing_ids(): void
    {
        $org = Organization::factory()->create();
        $extension = Extension::factory()->create(['organization_id' => $org->id]);
        [, $token] = app(ApiKeyService::class)->create(
            organizationId: $org->id, name: 'k', permissions: [['resource' => 'extensions', 'level' => 'read']], createdBy: null,
        );

        $this->withToken($token)->getJson('/api/v1/extensions/'.$extension->id)->assertOk();
        $this->withToken($token)->getJson('/api/v1/extensions/999999')->assertNotFound();
    }

    /** Refused key requests still count toward the organization's limit. */
    public function test_ungranted_key_requests_count_toward_the_organization_limit(): void
    {
        config(['rate_limiting.organization.api' => ['max_attempts' => 3, 'per_minutes' => 1]]);
        $org = Organization::factory()->create();
        [, $token] = app(ApiKeyService::class)->create(
            organizationId: $org->id, name: 'k', permissions: [['resource' => 'business-hours', 'level' => 'read']], createdBy: null,
        );

        foreach (range(1, 3) as $ignored) {
            $this->withToken($token)->getJson('/api/v1/extensions/999999')->assertForbidden();
        }

        $this->withToken($token)->getJson('/api/v1/extensions/999999')->assertStatus(429);
    }

    /** Pins the effective order: authenticate, operate-as, tenant scope, limiter, scope check, then binding. */
    public function test_middleware_run_in_the_order_that_keeps_the_scope_check_before_binding(): void
    {
        $route = Route::getRoutes()->getByName('extensions.show');
        $order = array_map(
            fn (string $name): string => class_basename(explode(':', $name)[0]),
            app('router')->gatherRouteMiddleware($route),
        );

        $positions = array_flip($order);
        $this->assertLessThan($positions['ApplyOperateAsOrganization'], $positions['ResolveApiKey']);
        $this->assertLessThan($positions['ApplyOperateAsOrganization'], $positions['Authenticate']);
        $this->assertLessThan($positions['EnsureTenantScope'], $positions['ApplyOperateAsOrganization']);
        $this->assertLessThan($positions['RateLimitPerOrganization'], $positions['EnsureTenantScope']);
        $this->assertLessThan($positions['EnforceApiKeyScope'], $positions['RateLimitPerOrganization']);
        $this->assertLessThan($positions['SubstituteBindings'], $positions['EnforceApiKeyScope']);
    }

    /**
     * A normal User is not subject to key scope enforcement: the same
     * non-grantable route a key is forbidden from must remain reachable for a
     * User, proving the middleware's instanceof-ApiKey guard passes Users through.
     */
    public function test_user_is_not_subject_to_scope_enforcement(): void
    {
        $org = Organization::factory()->create();
        $user = User::factory()->for($org)->create();

        $this->actingAs($user)->getJson('/api/v1/profile')->assertStatus(200);
    }
}
