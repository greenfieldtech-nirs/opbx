<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\ExtensionType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Models\User;
use App\Services\ApiKeyService;
use App\Services\CloudonixClient\CloudonixSubscriberService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Edge cases around the T-059c save warning: PATCH, scoped API keys, normalisation, rule state, tenancy, type changes. */
final class ForwardSaveWarningHuntTest extends TestCase
{
    use RefreshDatabase;

    private const CODE = 'forward_target_not_whitelisted';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::factory()->create();
        $this->mock(CloudonixSubscriberService::class)->shouldIgnoreMissing(['success' => true]);
    }

    private function actAsOwner(): void
    {
        Sanctum::actingAs(User::factory()->create(['organization_id' => $this->org->id, 'role' => UserRole::OWNER]));
    }

    private function rule(Organization $org, string $status = 'active', string $prefix = '+1202'): void
    {
        OutboundWhitelist::factory()->create([
            'organization_id' => $org->id,
            'destination_country' => 'US',
            'destination_prefix' => $prefix,
            'status' => $status,
        ]);
    }

    private function forward(string $target): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->org->id,
            'type' => ExtensionType::FORWARD,
            'configuration' => ['forward_to' => $target],
        ]);
    }

    private function user(array $configuration = []): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->org->id,
            'type' => ExtensionType::USER,
            'status' => UserStatus::ACTIVE,
            'configuration' => $configuration,
        ]);
    }

    public function test_patch_forward_without_a_rule_warns_so_the_openapi_patch_claim_holds(): void
    {
        $this->actAsOwner();
        $ext = $this->forward('1001');

        $this->patchJson("/api/v1/extensions/{$ext->id}", ['configuration' => ['forward_to' => '+12025550123']])
            ->assertOk()
            ->assertJsonPath('warnings.0.code', self::CODE)
            ->assertJsonPath('warnings.0.field', 'configuration.forward_to');
    }

    public function test_patch_forward_with_a_rule_has_no_warnings_key(): void
    {
        $this->actAsOwner();
        $this->rule($this->org);
        $ext = $this->forward('1001');

        $this->patchJson("/api/v1/extensions/{$ext->id}", ['configuration' => ['forward_to' => '+12025550123']])
            ->assertOk()
            ->assertJsonMissingPath('warnings');
    }

    public function test_extensions_only_api_key_without_whitelist_read_gets_no_warning(): void
    {
        // The warning discloses rule coverage, so a key with no outbound-whitelist grant does not get it.
        [, $token] = app(ApiKeyService::class)->create(
            organizationId: $this->org->id, name: 'k', permissions: [['resource' => 'extensions', 'level' => 'write']], createdBy: null,
        );

        $this->withToken($token)->getJson('/api/v1/outbound-whitelist')->assertForbidden();

        $this->withToken($token)->postJson('/api/v1/extensions', [
            'extension_number' => '2001', 'type' => 'forward', 'status' => 'active',
            'configuration' => ['forward_to' => '+12025550123'],
        ])->assertCreated()->assertJsonMissingPath('warnings');
    }

    public function test_key_with_read_only_whitelist_grant_gets_the_warning(): void
    {
        [, $token] = app(ApiKeyService::class)->create(
            organizationId: $this->org->id, name: 'k',
            permissions: [['resource' => 'extensions', 'level' => 'write'], ['resource' => 'outbound-whitelist', 'level' => 'read']],
            createdBy: null,
        );

        $this->withToken($token)->getJson('/api/v1/outbound-whitelist')->assertOk();

        $this->withToken($token)->postJson('/api/v1/extensions', [
            'extension_number' => '2001', 'type' => 'forward', 'status' => 'active',
            'configuration' => ['forward_to' => '+12025550123'],
        ])->assertCreated()->assertJsonPath('warnings.0.code', self::CODE);
    }

    public function test_another_organizations_rule_does_not_suppress_a_campaign_warning(): void
    {
        $this->actAsOwner();
        $this->rule(Organization::factory()->create());
        $payload = ['name' => 'C', 'destination_type' => 'forward', 'destination_config' => ['forward_to' => '+12025550123']];

        $id = $this->postJson('/api/v1/call-tracking-campaigns', $payload)
            ->assertCreated()
            ->assertJsonPath('warnings.0.code', self::CODE)
            ->json('data.id');

        $this->putJson("/api/v1/call-tracking-campaigns/{$id}", ['destination_config' => ['forward_to' => '+12025550199']])
            ->assertOk()
            ->assertJsonPath('warnings.0.code', self::CODE);
    }

    public function test_campaign_save_without_whitelist_read_gets_no_warning_on_create_and_update(): void
    {
        // No real role has save without whitelist read (OutboundWhitelistPolicy::viewAny is true for all roles),
        // so the gate is forced off to prove the campaign controller honours it on both verbs.
        $this->actAsOwner();
        $payload = ['name' => 'C', 'destination_type' => 'forward', 'destination_config' => ['forward_to' => '+12025550123']];

        $control = $this->postJson('/api/v1/call-tracking-campaigns', $payload)
            ->assertCreated()
            ->assertJsonPath('warnings.0.code', self::CODE)
            ->json('data.id');

        Gate::before(fn ($user, string $ability, array $arguments) => $ability === 'viewAny' && ($arguments[0] ?? null) === OutboundWhitelist::class ? false : null);

        $this->postJson('/api/v1/call-tracking-campaigns', ['name' => 'C2'] + $payload)
            ->assertCreated()
            ->assertJsonMissingPath('warnings');
        $this->putJson("/api/v1/call-tracking-campaigns/{$control}", ['destination_config' => ['forward_to' => '+12025550199']])
            ->assertOk()
            ->assertJsonMissingPath('warnings');
    }

    public function test_extension_update_without_whitelist_read_gets_no_warning(): void
    {
        $this->actAsOwner();
        $ext = $this->forward('1001');
        Gate::before(fn ($user, string $ability, array $arguments) => $ability === 'viewAny' && ($arguments[0] ?? null) === OutboundWhitelist::class ? false : null);

        $this->putJson("/api/v1/extensions/{$ext->id}", ['configuration' => ['forward_to' => '+12025550123']])
            ->assertOk()
            ->assertJsonMissingPath('warnings');
    }

    public function test_target_without_plus_matches_a_plus_free_rule_prefix_so_no_warning(): void
    {
        $this->actAsOwner();
        $this->rule($this->org, 'active', '202');

        $this->postJson('/api/v1/extensions', [
            'extension_number' => '2001', 'type' => 'forward', 'status' => 'active',
            'configuration' => ['forward_to' => '12025550123'],
        ])->assertCreated()->assertJsonMissingPath('warnings');
    }

    public function test_target_without_plus_against_a_plus_prefixed_rule_warns_matching_the_dial_gate(): void
    {
        // Pins current matcher behaviour: a "+1202" rule prefix is compared with the raw target, so "12025550123" is
        // refused at dial time too. The warning is truthful (same isAllowed), not a false positive.
        $this->actAsOwner();
        $this->rule($this->org);

        $this->postJson('/api/v1/extensions', [
            'extension_number' => '2001', 'type' => 'forward', 'status' => 'active',
            'configuration' => ['forward_to' => '12025550123'],
        ])->assertCreated()->assertJsonPath('warnings.0.code', self::CODE);
    }

    public function test_target_without_plus_and_no_rule_warns(): void
    {
        $this->actAsOwner();

        $this->postJson('/api/v1/extensions', [
            'extension_number' => '2001', 'type' => 'forward', 'status' => 'active',
            'configuration' => ['forward_to' => '12025550123'],
        ])->assertCreated()->assertJsonPath('warnings.0.code', self::CODE);
    }

    public function test_inactive_rule_does_not_suppress_the_warning(): void
    {
        $this->actAsOwner();
        $this->rule($this->org, 'inactive');

        $this->postJson('/api/v1/extensions', [
            'extension_number' => '2001', 'type' => 'forward', 'status' => 'active',
            'configuration' => ['forward_to' => '+12025550123'],
        ])->assertCreated()->assertJsonPath('warnings.0.code', self::CODE);
    }

    public function test_another_organizations_rule_does_not_suppress_the_warning(): void
    {
        $this->actAsOwner();
        $this->rule(Organization::factory()->create());

        $this->postJson('/api/v1/extensions', [
            'extension_number' => '2001', 'type' => 'forward', 'status' => 'active',
            'configuration' => ['forward_to' => '+12025550123'],
        ])->assertCreated()->assertJsonPath('warnings.0.code', self::CODE);
    }

    public function test_rule_for_a_different_prefix_does_not_suppress_the_warning(): void
    {
        $this->actAsOwner();
        $this->rule($this->org, 'active', '+1212');

        $this->postJson('/api/v1/extensions', [
            'extension_number' => '2001', 'type' => 'forward', 'status' => 'active',
            'configuration' => ['forward_to' => '+12025550123'],
        ])->assertCreated()->assertJsonPath('warnings.0.code', self::CODE);
    }

    public function test_user_update_that_removes_forward_to_has_no_warning(): void
    {
        $this->actAsOwner();
        $ext = $this->user(['forward_to' => '+12025550123']);

        $this->putJson("/api/v1/extensions/{$ext->id}", ['configuration' => ['forward_to' => null]])
            ->assertOk()
            ->assertJsonMissingPath('warnings');

    }

    public function test_user_update_with_an_empty_configuration_keeps_the_stored_forward_and_its_warning(): void
    {
        // Pins current merge semantics: configuration [] does not clear forward_to; the warning reflects the stored value.
        $this->actAsOwner();
        $ext = $this->user(['forward_to' => '+12025550123']);

        $this->putJson("/api/v1/extensions/{$ext->id}", ['configuration' => []])
            ->assertOk()
            ->assertJsonPath('data.configuration.forward_to', '+12025550123')
            ->assertJsonPath('warnings.0.code', self::CODE);
    }

    public function test_user_update_of_an_unrelated_field_keeps_warning_for_a_stored_unwhitelisted_forward(): void
    {
        // Pins behaviour: the warning reflects the stored forward_to, not only the one in the request body.
        $this->actAsOwner();
        $ext = $this->user(['forward_to' => '+12025550123']);

        $this->putJson("/api/v1/extensions/{$ext->id}", ['status' => 'inactive'])
            ->assertOk()
            ->assertJsonPath('warnings.0.code', self::CODE);
    }

    public function test_forward_extension_changed_to_user_keeps_forward_to_and_warns(): void
    {
        $this->actAsOwner();
        $ext = $this->forward('+12025550123');

        $this->putJson("/api/v1/extensions/{$ext->id}", ['type' => 'user', 'configuration' => []])
            ->assertOk()
            ->assertJsonPath('data.type', 'user')
            ->assertJsonPath('warnings.0.code', self::CODE);
    }

    public function test_forward_extension_changed_to_user_with_forward_to_cleared_has_no_warning(): void
    {
        $this->actAsOwner();
        $ext = $this->forward('+12025550123');

        $this->putJson("/api/v1/extensions/{$ext->id}", ['type' => 'user', 'configuration' => ['forward_to' => null]])
            ->assertOk()
            ->assertJsonPath('data.type', 'user')
            ->assertJsonMissingPath('warnings');
    }
}
