<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\ExtensionType;
use App\Enums\UserRole;
use App\Models\CallTrackingCampaign;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Owner rule (2026-12-15): a forward goes to a number, never to a SIP address. Saving one is a 422.
 */
class SipForwardSaveRejectedTest extends TestCase
{
    use RefreshDatabase;

    private const MESSAGE = 'Forward targets must be an extension number or an outside number; SIP addresses are not allowed.';

    private Organization $organization;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
        $this->owner = User::factory()->create([
            'organization_id' => $this->organization->id,
            'role' => UserRole::OWNER,
        ]);
        Sanctum::actingAs($this->owner);
    }

    /** @return array<string, array{string}> */
    public static function sipTargets(): array
    {
        return [
            'sip lower' => ['sip:100@example.com'],
            'sips upper' => ['SIPS:100@example.com'],
            'leading space' => [' sip:100@example.com'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function numericTargets(): array
    {
        return [
            'extension number' => ['1001'],
            'e164' => ['+15551234567'],
        ];
    }

    #[DataProvider('sipTargets')]
    public function test_storing_a_forward_extension_to_a_sip_address_is_rejected(string $target): void
    {
        $this->postJson('/api/v1/extensions', $this->extensionPayload($target))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['configuration.forward_to'])
            ->assertJsonPath('errors.configuration\.forward_to.0', self::MESSAGE);
    }

    #[DataProvider('numericTargets')]
    public function test_storing_a_forward_extension_to_a_number_is_accepted(string $target): void
    {
        $this->postJson('/api/v1/extensions', $this->extensionPayload($target))
            ->assertStatus(201);
    }

    #[DataProvider('sipTargets')]
    public function test_updating_a_forward_extension_to_a_sip_address_is_rejected(string $target): void
    {
        $extension = $this->forwardExtension();

        $this->putJson("/api/v1/extensions/{$extension->id}", ['configuration' => ['forward_to' => $target]])
            ->assertStatus(422)
            ->assertJsonPath('errors.configuration\.forward_to.0', self::MESSAGE);
    }

    #[DataProvider('numericTargets')]
    public function test_updating_a_forward_extension_to_a_number_is_accepted(string $target): void
    {
        $extension = $this->forwardExtension();

        $this->putJson("/api/v1/extensions/{$extension->id}", ['configuration' => ['forward_to' => $target]])
            ->assertStatus(200);
    }

    #[DataProvider('sipTargets')]
    public function test_updating_a_user_extension_call_forward_to_a_sip_address_is_rejected(string $target): void
    {
        $extension = Extension::factory()->create([
            'organization_id' => $this->organization->id,
            'type' => ExtensionType::USER,
        ]);

        $this->putJson("/api/v1/extensions/{$extension->id}", ['configuration' => ['forward_to' => $target]])
            ->assertStatus(422)
            ->assertJsonPath('errors.configuration\.forward_to.0', self::MESSAGE);
    }

    public function test_updating_another_field_of_an_extension_with_a_legacy_sip_target_still_saves(): void
    {
        $extension = $this->forwardExtension();
        $extension->update(['configuration' => ['forward_to' => 'sip:legacy@example.com']]);

        $this->putJson("/api/v1/extensions/{$extension->id}", ['voicemail_enabled' => true])
            ->assertStatus(200);
    }

    #[DataProvider('sipTargets')]
    public function test_storing_a_forward_campaign_to_a_sip_address_is_rejected(string $target): void
    {
        $this->postJson('/api/v1/call-tracking-campaigns', $this->campaignPayload($target))
            ->assertStatus(422)
            ->assertJsonPath('errors.destination_config\.forward_to.0', self::MESSAGE);
    }

    #[DataProvider('numericTargets')]
    public function test_storing_a_forward_campaign_to_a_number_is_accepted(string $target): void
    {
        $this->postJson('/api/v1/call-tracking-campaigns', $this->campaignPayload($target))
            ->assertStatus(201);
    }

    #[DataProvider('sipTargets')]
    public function test_updating_a_forward_campaign_to_a_sip_address_is_rejected(string $target): void
    {
        $campaign = $this->forwardCampaign();

        $this->putJson("/api/v1/call-tracking-campaigns/{$campaign->id}", [
            'destination_type' => 'forward',
            'destination_config' => ['forward_to' => $target],
        ])
            ->assertStatus(422)
            ->assertJsonPath('errors.destination_config\.forward_to.0', self::MESSAGE);
    }

    #[DataProvider('numericTargets')]
    public function test_updating_a_forward_campaign_to_a_number_is_accepted(string $target): void
    {
        $campaign = $this->forwardCampaign();

        $this->putJson("/api/v1/call-tracking-campaigns/{$campaign->id}", [
            'destination_type' => 'forward',
            'destination_config' => ['forward_to' => $target],
        ])
            ->assertStatus(200);
    }

    /** @return array<string, mixed> */
    private function extensionPayload(string $target): array
    {
        return [
            'extension_number' => '3001',
            'user_id' => null,
            'type' => 'forward',
            'status' => 'active',
            'voicemail_enabled' => false,
            'configuration' => ['forward_to' => $target],
        ];
    }

    private function forwardExtension(): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->organization->id,
            'type' => ExtensionType::FORWARD,
            'configuration' => ['forward_to' => '1001'],
        ]);
    }

    /** @return array<string, mixed> */
    private function campaignPayload(string $target): array
    {
        return [
            'name' => 'Forward campaign',
            'destination_type' => 'forward',
            'destination_config' => ['forward_to' => $target],
        ];
    }

    private function forwardCampaign(): CallTrackingCampaign
    {
        return CallTrackingCampaign::factory()->create([
            'organization_id' => $this->organization->id,
            'destination_type' => 'forward',
            'destination_config' => ['forward_to' => '+15551230000'],
        ]);
    }
}
