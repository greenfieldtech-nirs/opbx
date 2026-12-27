<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CreateVoicemailMessagesTableMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_rolls_back_and_runs_again_with_its_indexes(): void
    {
        $migration = require database_path('migrations/2026_12_26_000000_create_voicemail_messages_table.php');

        try {
            $migration->down();
            $this->assertFalse(Schema::hasTable('voicemail_messages'));
        } finally {
            // DDL commits RefreshDatabase's transaction, so the table is restored by hand. No rows are written.
            $migration->up();
        }

        $this->assertTrue(Schema::hasIndex('voicemail_messages', ['organization_id', 'session_token'], 'unique'));
        $this->assertTrue(Schema::hasIndex('voicemail_messages', ['extension_id', 'status', 'created_at']));
        $this->assertTrue(Schema::hasIndex('voicemail_messages', ['status', 'created_at']));
    }
}
