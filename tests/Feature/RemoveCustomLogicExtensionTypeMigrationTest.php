<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ExtensionType;
use App\Enums\UserStatus;
use App\Models\Extension;
use App\Models\Organization;
use App\Scopes\OrganizationScope;
use App\Services\VoiceRouting\VoiceRoutingCacheService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class RemoveCustomLogicExtensionTypeMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_leftover_row_becomes_an_inactive_user_extension_and_rollback_restores_the_enum_value(): void
    {
        $migration = require database_path('migrations/2026_12_25_000001_remove_custom_logic_extension_type.php');
        $configuration = ['container_application_name' => 'app', 'container_block_name' => 'block'];

        try {
            $migration->down();
            $organization = Organization::factory()->create();
            $id = Extension::factory()->create(['organization_id' => $organization->id, 'extension_number' => '4321'])->id;
            DB::table('extensions')->where('id', $id)->update([
                'type' => 'custom_logic', 'status' => 'active', 'configuration' => json_encode($configuration),
            ]);
            $cache = app(VoiceRoutingCacheService::class);
            $cache->getExtension($organization->id, '4321'); // cached with the old type
            Log::spy();

            $migration->up();

            $extension = OrganizationScope::bypass(fn () => Extension::findOrFail($id));
            $this->assertSame(ExtensionType::USER, $extension->type);
            $this->assertSame(UserStatus::INACTIVE, $extension->status);
            $this->assertSame('4321', $extension->extension_number);
            $this->assertEquals($configuration, $extension->configuration);
            $this->assertSame(ExtensionType::USER, $cache->getExtension($organization->id, '4321')->type);
            Log::shouldHaveReceived('info')->with('Removed the custom logic extension type', ['extensions_set_to_inactive_user' => 1]);

            try {
                DB::table('extensions')->where('id', $id)->update(['type' => 'custom_logic']);
                $this->fail('The column must no longer accept custom_logic');
            } catch (QueryException) {
            }

            $migration->down();
            DB::table('extensions')->where('id', $id)->update(['type' => 'custom_logic']);
            $this->assertDatabaseHas('extensions', ['id' => $id, 'type' => 'custom_logic']);
        } finally {
            // DDL commits RefreshDatabase's transaction, so the rows are cleared and the schema restored by hand.
            Organization::query()->forceDelete(); // a plain delete only soft-deletes and would leak the rows
            $migration->up();
        }
    }
}
