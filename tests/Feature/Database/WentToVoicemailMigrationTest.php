<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** T-114: both went_to_voicemail migrations reverse and reapply on MySQL. */
class WentToVoicemailMigrationTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, string|null, string}> */
    public static function migrations(): array
    {
        return [
            'live' => ['2026_12_27_000000_add_went_to_voicemail_to_call_detail_records.php', null, 'call_detail_records'],
            'archive' => ['2026_12_27_000100_add_went_to_voicemail_to_archived_call_detail_records.php', 'cdr_archive', 'archived_call_detail_records'],
        ];
    }

    #[DataProvider('migrations')]
    public function test_migration_goes_down_and_up(string $file, ?string $connection, string $table): void
    {
        $migration = require database_path("migrations/{$file}");
        $hasColumn = fn (): bool => Schema::connection($connection)->hasColumn($table, 'went_to_voicemail');

        try {
            $migration->down();
            $this->assertFalse($hasColumn());
        } finally {
            // DDL commits RefreshDatabase's transaction, so the column is restored by hand. No rows are written.
            $migration->up();
        }

        $this->assertTrue($hasColumn());
    }
}
