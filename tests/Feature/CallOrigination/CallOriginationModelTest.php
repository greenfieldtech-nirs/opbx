<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationStatus;
use App\Enums\UserRole;
use App\Models\CallOrigination;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class CallOriginationModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_row_gets_a_uuid_and_the_placing_status_by_default(): void
    {
        $call = CallOrigination::factory()->create();

        $this->assertTrue(Str::isUuid($call->uuid));
        $this->assertSame(CallOriginationStatus::PLACING, $call->fresh()->status);
    }

    public function test_the_database_default_status_is_placing(): void
    {
        $org = Organization::factory()->create();
        $call = CallOrigination::create([
            'organization_id' => $org->id,
            'origin_type' => 'extension',
            'destination_type' => 'extension',
            'origin' => '101',
            'destination' => '102',
            'call_cap_seconds' => 14400,
        ]);

        $this->assertSame(CallOriginationStatus::PLACING, $call->fresh()->status);
    }

    public function test_each_factory_state_sets_its_status(): void
    {
        $this->assertSame(CallOriginationStatus::PLACING, CallOrigination::factory()->placing()->create()->status);
        $this->assertSame(CallOriginationStatus::ORIGIN_RINGING, CallOrigination::factory()->originRinging()->create()->status);
        $this->assertSame(CallOriginationStatus::CONNECTED, CallOrigination::factory()->connected()->create()->status);
        $this->assertSame(CallOriginationStatus::ENDED, CallOrigination::factory()->ended()->create()->status);
        $this->assertSame(CallOriginationStatus::FAILED, CallOrigination::factory()->failed()->create()->status);
    }

    public function test_ended_and_failed_states_carry_an_outcome(): void
    {
        $this->assertSame(CallOriginationOutcome::ANSWERED, CallOrigination::factory()->ended()->create()->outcome);
        $this->assertSame(CallOriginationOutcome::FAILED, CallOrigination::factory()->failed()->create()->outcome);
    }

    public function test_a_call_of_organization_a_is_not_visible_from_organization_b(): void
    {
        $orgA = Organization::factory()->create();
        $orgB = Organization::factory()->create();
        $call = CallOrigination::factory()->for($orgA)->create();
        $userB = User::factory()->for($orgB)->create(['role' => UserRole::OWNER->value]);

        $this->actingAs($userB);

        $this->assertSame(0, CallOrigination::count());
        $this->assertNull(CallOrigination::where('uuid', $call->uuid)->first());
    }

    public function test_server_owned_fields_are_not_mass_assignable(): void
    {
        $call = new CallOrigination([
            'origin' => '101',
            'status' => CallOriginationStatus::CONNECTED->value,
            'outcome' => CallOriginationOutcome::ANSWERED->value,
            'session_token' => 'tok',
            'answered_at' => now(),
            'ended_at' => now(),
        ]);

        $this->assertSame('101', $call->origin);
        $this->assertNull($call->status);
        $this->assertNull($call->outcome);
        $this->assertNull($call->session_token);
        $this->assertNull($call->answered_at);
        $this->assertNull($call->ended_at);
    }

    public function test_session_token_is_hidden_from_serialization(): void
    {
        $call = CallOrigination::factory()->originRinging()->create();

        $this->assertNotNull($call->session_token);
        $this->assertArrayNotHasKey('session_token', $call->toArray());
    }

    public function test_the_migration_down_drops_the_table_and_up_restores_it(): void
    {
        $migration = require base_path('database/migrations/2026_12_10_000000_create_call_originations_table.php');

        $migration->down();
        $this->assertFalse(Schema::hasTable('call_originations'));

        $migration->up();
        $this->assertTrue(Schema::hasTable('call_originations'));
    }
}
