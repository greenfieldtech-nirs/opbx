<?php

declare(strict_types=1);

namespace Tests\Unit\CallOrigination;

use App\Enums\CallOriginationPartyType;
use App\Enums\ExtensionType;
use App\Models\ApiKey;
use App\Models\ApiKeyPermission;
use App\Models\CallOrigination;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use App\Services\ApiKeyService;
use App\Services\CallOrigination\OriginationAuthorization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\CallOrigination\Support\BuildsOriginationCallbacks;
use Tests\TestCase;

/** Built from models only: no HTTP request, no middleware (ADR-0005 decision 3). */
final class OriginationAuthorizationTest extends TestCase
{
    use BuildsOriginationCallbacks;
    use RefreshDatabase;

    private OriginationAuthorization $authorization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->authorization = new OriginationAuthorization;
        $this->org = $this->createOrganizationWithExtensions();
    }

    /** @param  list<array{resource: string, level: string}>  $permissions */
    private function key(array $permissions): ApiKey
    {
        [$key] = app(ApiKeyService::class)->create(organizationId: $this->org->id, name: 'crm', permissions: $permissions, createdBy: null);

        return $key->load('permissions');
    }

    private function fullKey(): ApiKey
    {
        return $this->key([
            ['resource' => 'call-originations', 'level' => 'write'],
            ['resource' => 'call-originations-external', 'level' => 'write'],
        ]);
    }

    private function row(ApiKey $key, array $attributes = []): CallOrigination
    {
        return CallOrigination::factory()->create($attributes + [
            'organization_id' => $this->org->id,
            'api_key_id' => $key->id,
            'origin' => '101',
            'destination' => '102',
        ]);
    }

    private function extension(string $number): Extension
    {
        return Extension::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('extension_number', $number)->firstOrFail();
    }

    // --- one case per fact ---

    public function test_a_live_key_passes_and_a_revoked_or_missing_key_fails(): void
    {
        $key = $this->fullKey();

        $this->assertTrue($this->authorization->keyIsLive($key));
        $this->assertFalse($this->authorization->keyIsLive(null));
        $key->revoked_at = now();
        $this->assertFalse($this->authorization->keyIsLive($key));
    }

    public function test_only_a_write_grant_on_call_originations_passes(): void
    {
        $this->assertTrue($this->authorization->hasOriginationGrant($this->key([['resource' => 'call-originations', 'level' => 'write']])));
        $this->assertFalse($this->authorization->hasOriginationGrant($this->key([['resource' => 'call-originations', 'level' => 'read']])));
        $this->assertFalse($this->authorization->hasOriginationGrant($this->key([['resource' => 'call-originations-external', 'level' => 'write']])));
    }

    public function test_only_a_write_grant_on_the_external_resource_passes(): void
    {
        $this->assertTrue($this->authorization->hasExternalGrant($this->key([['resource' => 'call-originations-external', 'level' => 'write']])));
        $this->assertFalse($this->authorization->hasExternalGrant($this->key([['resource' => 'call-originations-external', 'level' => 'read']])));
        $this->assertFalse($this->authorization->hasExternalGrant($this->key([['resource' => 'call-originations', 'level' => 'write']])));
    }

    public function test_forward_and_custom_logic_destinations_dial_outward_and_a_user_does_not(): void
    {
        $this->assertTrue($this->authorization->destinationDialsOutward(new Extension(['type' => ExtensionType::FORWARD])));
        $this->assertTrue($this->authorization->destinationDialsOutward(new Extension(['type' => ExtensionType::CUSTOM_LOGIC])));
        $this->assertFalse($this->authorization->destinationDialsOutward(new Extension(['type' => ExtensionType::USER])));
    }

    public function test_only_an_active_organization_passes(): void
    {
        $this->assertTrue($this->authorization->organizationIsActive($this->org));
        $this->assertFalse($this->authorization->organizationIsActive(new Organization(['status' => 'suspended'])));
        $this->assertFalse($this->authorization->organizationIsActive(null));
    }

    public function test_only_an_active_origin_extension_passes(): void
    {
        $this->assertTrue($this->authorization->originExtensionIsActive($this->extension('101')));
        $this->assertFalse($this->authorization->originExtensionIsActive(new Extension(['status' => 'inactive'])));
    }

    public function test_only_a_user_origin_extension_can_call_out(): void
    {
        $this->assertTrue($this->authorization->originExtensionTypeCanCall(new Extension(['type' => ExtensionType::USER])));
        $this->assertFalse($this->authorization->originExtensionTypeCanCall(new Extension(['type' => ExtensionType::IVR])));
    }

    public function test_only_configured_voice_settings_pass(): void
    {
        $this->assertTrue($this->authorization->voiceIsConfigured(CloudonixSettings::forOrganization($this->org->id)));
        $this->assertFalse($this->authorization->voiceIsConfigured(new CloudonixSettings(['domain_uuid' => 'x'])));
        $this->assertFalse($this->authorization->voiceIsConfigured(null));
    }

    // --- allows(): every fact, for a stored row ---

    public function test_a_row_is_allowed_when_every_fact_holds(): void
    {
        $this->assertTrue($this->authorization->allows($this->row($this->key([['resource' => 'call-originations', 'level' => 'write']]))));
    }

    public function test_a_revoked_key_refuses_the_row(): void
    {
        $key = $this->fullKey();
        $row = $this->row($key);
        $key->forceFill(['revoked_at' => now()])->save();

        $this->assertFalse($this->authorization->allows($row->refresh()));
    }

    public function test_a_deleted_key_refuses_the_row(): void
    {
        $this->assertFalse($this->authorization->allows($this->row($this->fullKey(), ['api_key_id' => null])));
    }

    public function test_a_removed_origination_grant_refuses_the_row(): void
    {
        $key = $this->fullKey();
        $row = $this->row($key);
        ApiKeyPermission::where('api_key_id', $key->id)->where('resource', 'call-originations')->delete();

        $this->assertFalse($this->authorization->allows($row->refresh()));
    }

    public function test_a_suspended_organization_refuses_the_row(): void
    {
        $row = $this->row($this->fullKey());
        Organization::whereKey($this->org->id)->update(['status' => 'suspended']);

        $this->assertFalse($this->authorization->allows($row->refresh()));
    }

    public function test_an_inactive_origin_extension_refuses_the_row(): void
    {
        $row = $this->row($this->fullKey());
        $this->extension('101')->forceFill(['status' => 'inactive'])->save();

        $this->assertFalse($this->authorization->allows($row));
    }

    public function test_an_origin_extension_that_cannot_call_out_refuses_the_row(): void
    {
        $row = $this->row($this->fullKey());
        $this->extension('101')->forceFill(['type' => ExtensionType::IVR])->save();

        $this->assertFalse($this->authorization->allows($row));
    }

    public function test_a_missing_origin_extension_refuses_the_row(): void
    {
        $this->assertFalse($this->authorization->allows($this->row($this->fullKey(), ['origin' => '999'])));
    }

    public function test_cleared_voice_settings_refuse_the_row(): void
    {
        $row = $this->row($this->fullKey());
        CloudonixSettings::forOrganization($this->org->id)->forceFill(['domain_api_key' => null])->save();

        $this->assertFalse($this->authorization->allows($row));
    }

    #[DataProvider('outwardTypes')]
    public function test_an_outward_destination_needs_the_external_grant(ExtensionType $type): void
    {
        $this->extension('102')->forceFill(['type' => $type])->save();
        $withoutGrant = $this->row($this->key([['resource' => 'call-originations', 'level' => 'write']]));
        $withGrant = $this->row($this->fullKey());

        $this->assertFalse($this->authorization->allows($withoutGrant));
        $this->assertTrue($this->authorization->allows($withGrant));
    }

    /** @return array<string, array{ExtensionType}> */
    public static function outwardTypes(): array
    {
        return ['forward' => [ExtensionType::FORWARD], 'custom logic' => [ExtensionType::CUSTOM_LOGIC]];
    }

    public function test_a_user_destination_needs_no_external_grant(): void
    {
        $this->assertTrue($this->authorization->allows($this->row($this->key([['resource' => 'call-originations', 'level' => 'write']]))));
    }

    public function test_a_missing_destination_extension_refuses_the_row(): void
    {
        $this->assertFalse($this->authorization->allows($this->row($this->fullKey(), ['destination' => '999'])));
    }

    public function test_an_inactive_destination_extension_refuses_the_row(): void
    {
        $this->extension('102')->forceFill(['status' => 'inactive'])->save();

        $this->assertFalse($this->authorization->allows($this->row($this->fullKey())));
    }

    public function test_an_external_destination_needs_no_extension(): void
    {
        $row = $this->row($this->key([['resource' => 'call-originations', 'level' => 'write']]), [
            'destination_type' => CallOriginationPartyType::EXTERNAL,
            'destination' => '+12025550123',
        ]);

        $this->assertTrue($this->authorization->allows($row));
    }

    public function test_the_grants_are_read_fresh_not_from_a_loaded_relation(): void
    {
        $key = $this->fullKey();
        $row = $this->row($key);
        $row->load('apiKey.permissions');
        ApiKeyPermission::where('api_key_id', $key->id)->where('resource', 'call-originations')->delete();

        $this->assertFalse($this->authorization->allows($row));
    }

    public function test_a_key_of_another_organization_refuses_the_row(): void
    {
        $other = Organization::factory()->create();
        [$foreignKey] = app(ApiKeyService::class)->create(
            organizationId: $other->id, name: 'crm', permissions: [['resource' => 'call-originations', 'level' => 'write']], createdBy: null,
        );

        $this->assertFalse($this->authorization->allows($this->row($foreignKey)));
    }

    public function test_an_origin_extension_of_another_organization_does_not_count(): void
    {
        Extension::factory()->withUser()->create(['organization_id' => Organization::factory()->create()->id, 'extension_number' => '555']);

        $this->assertFalse($this->authorization->allows($this->row($this->fullKey(), ['origin' => '555'])));
    }

    public function test_a_destination_extension_of_another_organization_does_not_count(): void
    {
        Extension::factory()->withUser()->create(['organization_id' => Organization::factory()->create()->id, 'extension_number' => '556']);

        $this->assertFalse($this->authorization->allows($this->row($this->fullKey(), ['destination' => '556'])));
    }

    public function test_an_external_origin_needs_the_external_grant(): void
    {
        $attributes = ['origin_type' => CallOriginationPartyType::EXTERNAL, 'origin' => '+12025550123'];

        $this->assertFalse($this->authorization->allows($this->row($this->key([['resource' => 'call-originations', 'level' => 'write']]), $attributes)));
        $this->assertTrue($this->authorization->allows($this->row($this->fullKey(), $attributes)));
    }
}
