<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationStatus;
use App\Models\CallOrigination;
use App\Models\Organization;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CallOriginationStorageTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_14_000000_widen_call_originations_status_outcome.php';

    /** @return array<string, array{CallOriginationStatus}> */
    public static function statuses(): array
    {
        return array_combine(
            array_map(fn ($case) => $case->value, CallOriginationStatus::cases()),
            array_map(fn ($case) => [$case], CallOriginationStatus::cases()),
        );
    }

    /** @return array<string, array{CallOriginationOutcome}> */
    public static function outcomes(): array
    {
        return array_combine(
            array_map(fn ($case) => $case->value, CallOriginationOutcome::cases()),
            array_map(fn ($case) => [$case], CallOriginationOutcome::cases()),
        );
    }

    #[DataProvider('statuses')]
    public function test_every_status_is_stored_and_read_back_whole(CallOriginationStatus $status): void
    {
        $row = CallOrigination::factory()->create(['status' => $status]);

        $this->assertSame($status, $row->fresh()->status);
    }

    #[DataProvider('outcomes')]
    public function test_every_outcome_is_stored_and_read_back_whole(CallOriginationOutcome $outcome): void
    {
        $row = CallOrigination::factory()->create(['outcome' => $outcome]);

        $this->assertSame($outcome, $row->fresh()->outcome);
    }

    public function test_the_widened_columns_and_the_sweep_index_exist(): void
    {
        $columns = collect(Schema::getColumns('call_originations'))->keyBy('name');

        $this->assertStringContainsString('(32)', $columns['status']['type']);
        $this->assertStringContainsString('(40)', $columns['outcome']['type']);
        $this->assertContains(['status', 'created_at'], array_column(Schema::getIndexes('call_originations'), 'columns'));
    }

    // Never create rows before the DDL in the rollback tests: MySQL commits DDL implicitly, so
    // anything written first leaks out of RefreshDatabase's transaction. A test that must write
    // a row (below) deletes it in `finally`, before re-migrating.
    public function test_the_rollback_with_a_long_stored_outcome_throws_and_changes_nothing(): void
    {
        $call = CallOrigination::factory()->create(['outcome' => CallOriginationOutcome::OUTBOUND_ROUTE_MISCONFIGURED]);
        $organizationId = $call->organization_id;
        $options = ['--path' => self::MIGRATION, '--force' => true];

        try {
            $this->expectException(QueryException::class);
            Artisan::call('migrate:rollback', $options);
        } finally {
            $columns = collect(Schema::getColumns('call_originations'))->keyBy('name');
            $indexed = array_column(Schema::getIndexes('call_originations'), 'columns');
            $outcome = DB::table('call_originations')->where('id', $call->id)->value('outcome');
            DB::table('call_originations')->where('id', $call->id)->delete();
            Organization::withoutGlobalScopes()->whereKey($organizationId)->delete();
            Artisan::call('migrate', $options);

            $this->assertStringContainsString('(40)', $columns['outcome']['type']);
            $this->assertStringContainsString('(32)', $columns['status']['type']);
            $this->assertContains(['status', 'created_at'], $indexed);
            $this->assertSame('outbound_route_misconfigured', $outcome);
        }
    }

    public function test_the_migration_runs_down_and_up_on_an_empty_table(): void
    {
        CallOrigination::query()->delete();
        $options = ['--path' => self::MIGRATION, '--force' => true];

        try {
            Artisan::call('migrate:rollback', $options);
            $this->assertStringContainsString('(20)', collect(Schema::getColumns('call_originations'))->keyBy('name')['status']['type']);
        } finally {
            Artisan::call('migrate', $options);
        }

        $this->assertStringContainsString('(32)', collect(Schema::getColumns('call_originations'))->keyBy('name')['status']['type']);
    }

    public function test_the_default_status_is_still_placing(): void
    {
        $organization = Organization::factory()->create();

        $id = DB::table('call_originations')->insertGetId([
            'uuid' => (string) Str::uuid(), 'organization_id' => $organization->id,
            'origin_type' => 'extension', 'destination_type' => 'extension',
            'origin' => '101', 'destination' => '102', 'call_cap_seconds' => 60,
        ]);

        $this->assertSame('placing', DB::table('call_originations')->where('id', $id)->value('status'));
    }
}
