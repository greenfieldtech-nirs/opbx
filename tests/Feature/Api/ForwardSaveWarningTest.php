<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\ExtensionType;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\CallTrackingCampaign;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Models\User;
use App\Services\ApiKeyService;
use App\Services\CloudonixClient\CloudonixSubscriberService;
use App\Services\VoiceRouting\OutboundRoutingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Saving a forward target no outbound whitelist rule covers succeeds and returns a `warnings` entry (owner D-2). */
final class ForwardSaveWarningTest extends TestCase
{
    use RefreshDatabase;

    private const CODE = 'forward_target_not_whitelisted';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::factory()->create();
        Sanctum::actingAs(User::factory()->create(['organization_id' => $this->org->id, 'role' => UserRole::OWNER]));
        $this->mock(CloudonixSubscriberService::class)->shouldIgnoreMissing(['success' => true]);
    }

    private function whitelist(string $prefix = '+1202'): void
    {
        OutboundWhitelist::factory()->create([
            'organization_id' => $this->org->id,
            'destination_country' => 'US',
            'destination_prefix' => $prefix,
            'status' => 'active',
        ]);
    }

    private function forwardExtension(string $target): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->org->id,
            'type' => ExtensionType::FORWARD,
            'configuration' => ['forward_to' => $target],
        ]);
    }

    /** @return array<string, mixed> */
    private function forwardPayload(string $number, string $target): array
    {
        return ['extension_number' => $number, 'type' => 'forward', 'status' => 'active', 'configuration' => ['forward_to' => $target]];
    }

    public function test_post_forward_without_a_rule_saves_and_warns(): void
    {
        $response = $this->postJson('/api/v1/extensions', $this->forwardPayload('2001', '+12025550123'))
            ->assertCreated()
            ->assertJsonPath('warnings.0.code', self::CODE)
            ->assertJsonPath('warnings.0.field', 'configuration.forward_to');

        $this->assertDatabaseHas('extensions', ['id' => $response->json('data.id')]);
    }

    public function test_post_forward_with_a_matching_rule_has_no_warnings_key(): void
    {
        $this->whitelist();

        $this->postJson('/api/v1/extensions', $this->forwardPayload('2001', '+12025550123'))
            ->assertCreated()
            ->assertJsonMissingPath('warnings');
    }

    public function test_post_forward_to_an_internal_extension_has_no_warnings_key(): void
    {
        $this->postJson('/api/v1/extensions', $this->forwardPayload('2001', '1001'))
            ->assertCreated()
            ->assertJsonMissingPath('warnings');
    }

    public function test_put_forward_without_a_rule_warns(): void
    {
        $ext = $this->forwardExtension('1001');

        $this->putJson("/api/v1/extensions/{$ext->id}", ['configuration' => ['forward_to' => '+12025550123']])
            ->assertOk()
            ->assertJsonPath('warnings.0.code', self::CODE)
            ->assertJsonPath('warnings.0.field', 'configuration.forward_to');
    }

    public function test_put_user_with_forward_to_and_no_rule_warns(): void
    {
        $ext = Extension::factory()->create(['organization_id' => $this->org->id, 'type' => ExtensionType::USER, 'status' => UserStatus::ACTIVE, 'configuration' => []]);

        $this->putJson("/api/v1/extensions/{$ext->id}", ['configuration' => ['forward_to' => '+12025550123']])
            ->assertOk()
            ->assertJsonPath('warnings.0.code', self::CODE);
    }

    public function test_put_user_with_an_internal_forward_to_has_no_warnings_key(): void
    {
        $ext = Extension::factory()->create(['organization_id' => $this->org->id, 'type' => ExtensionType::USER, 'status' => UserStatus::ACTIVE, 'configuration' => []]);

        $this->putJson("/api/v1/extensions/{$ext->id}", ['configuration' => ['forward_to' => '1001']])
            ->assertOk()
            ->assertJsonMissingPath('warnings');
    }

    public function test_campaign_post_and_put_forward_without_a_rule_warn_on_forward_to(): void
    {
        $id = $this->postJson('/api/v1/call-tracking-campaigns', [
            'name' => 'C', 'destination_type' => 'forward', 'destination_config' => ['forward_to' => '+12025550123'],
        ])->assertCreated()
            ->assertJsonPath('warnings.0.code', self::CODE)
            ->assertJsonPath('warnings.0.field', 'forward_to')
            ->json('data.id');

        $this->putJson("/api/v1/call-tracking-campaigns/{$id}", ['destination_config' => ['forward_to' => '+12025550199']])
            ->assertOk()
            ->assertJsonPath('warnings.0.field', 'forward_to');
    }

    public function test_campaign_with_a_matching_rule_has_no_warnings_key(): void
    {
        $this->whitelist();

        $this->postJson('/api/v1/call-tracking-campaigns', [
            'name' => 'C', 'destination_type' => 'forward', 'destination_config' => ['forward_to' => '+12025550123'],
        ])->assertCreated()->assertJsonMissingPath('warnings');
    }

    public function test_campaign_update_that_does_not_forward_has_no_warnings_key(): void
    {
        $extension = Extension::factory()->create(['organization_id' => $this->org->id]);
        $campaign = CallTrackingCampaign::factory()->toExtension($extension->id)->create(['organization_id' => $this->org->id]);

        $this->putJson("/api/v1/call-tracking-campaigns/{$campaign->id}", ['name' => 'Renamed'])
            ->assertOk()
            ->assertJsonMissingPath('warnings');
    }

    public function test_ring_group_post_has_no_warnings_key(): void
    {
        $member = Extension::factory()->create(['organization_id' => $this->org->id]);

        $this->postJson('/api/v1/ring-groups', [
            'name' => 'RG', 'strategy' => 'simultaneous', 'timeout' => 30, 'ring_turns' => 1, 'status' => 'active',
            'fallback_action' => 'hangup',
            'members' => [['extension_id' => $member->id, 'priority' => 1]],
        ])->assertCreated()->assertJsonMissingPath('warnings');
    }

    public function test_the_save_path_writes_no_skip_log_line(): void
    {
        Log::spy();

        $this->postJson('/api/v1/extensions', $this->forwardPayload('2001', '+12025550123'))->assertCreated();

        Log::shouldNotHaveReceived('warning', fn (string $message): bool => str_contains($message, 'Forward skipped'));
    }

    /** @param  list<string>  $resources */
    private function actAsKeyWith(array $resources): void
    {
        // Drop the owner set in setUp so the request authenticates by the key's token.
        $this->app['auth']->forgetGuards();
        $this->app['auth']->setDefaultDriver(config('auth.defaults.guard'));

        [, $token] = app(ApiKeyService::class)->create(
            organizationId: $this->org->id,
            name: 'k',
            permissions: array_map(fn (string $resource): array => ['resource' => $resource, 'level' => 'write'], $resources),
            createdBy: null,
        );
        $this->withToken($token);
    }

    private function campaignPayload(): array
    {
        return ['name' => 'C', 'destination_type' => 'forward', 'destination_config' => ['forward_to' => '+12025550123']];
    }

    public function test_key_without_whitelist_read_saves_an_extension_with_no_warning(): void
    {
        $this->actAsKeyWith(['extensions']);

        $id = $this->postJson('/api/v1/extensions', $this->forwardPayload('2001', '+12025550123'))
            ->assertCreated()
            ->assertJsonMissingPath('warnings')
            ->json('data.id');

        $this->putJson("/api/v1/extensions/{$id}", ['configuration' => ['forward_to' => '+12025550199']])
            ->assertOk()
            ->assertJsonMissingPath('warnings');
    }

    public function test_key_with_whitelist_read_gets_the_extension_warning(): void
    {
        $this->actAsKeyWith(['extensions', 'outbound-whitelist']);

        $this->postJson('/api/v1/extensions', $this->forwardPayload('2001', '+12025550123'))
            ->assertCreated()
            ->assertJsonPath('warnings.0.code', self::CODE);
    }

    public function test_user_who_may_not_view_the_whitelist_saves_with_no_warning(): void
    {
        Gate::before(fn ($user, string $ability, array $arguments) => $ability === 'viewAny' && ($arguments[0] ?? null) === OutboundWhitelist::class ? false : null);

        $this->postJson('/api/v1/extensions', $this->forwardPayload('2001', '+12025550123'))
            ->assertCreated()
            ->assertJsonMissingPath('warnings');
        $this->postJson('/api/v1/call-tracking-campaigns', $this->campaignPayload())
            ->assertCreated()
            ->assertJsonMissingPath('warnings');
    }

    public function test_a_failing_whitelist_lookup_keeps_the_save_and_logs_one_masked_line(): void
    {
        $this->mock(OutboundRoutingService::class)
            ->shouldReceive('findOutboundWhitelistEntry')
            ->andThrow(new \RuntimeException('db down'));
        Log::spy();

        $this->postJson('/api/v1/extensions', $this->forwardPayload('2001', '+12025550123'))
            ->assertCreated()
            ->assertJsonMissingPath('warnings');

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'lookup failed')
                && ! str_contains(json_encode($context), '12025550123'))
            ->once();
    }
}
