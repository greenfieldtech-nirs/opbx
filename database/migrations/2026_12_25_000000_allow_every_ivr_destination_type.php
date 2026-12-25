<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lets a menu key hang up (no destination id) and the failover use business hours.
 * New ENUM values are appended, so existing rows are not rewritten.
 */
return new class extends Migration
{
    private const OPTION_TYPES = "'extension','ring_group','conference_room','ivr_menu','business_hours','ai_assistant','ai_load_balancer','call_queue','unavailable'";

    private const FAILOVER_TYPES = "'extension','ring_group','conference_room','ivr_menu','ai_assistant','ai_load_balancer','hangup','call_queue','unavailable'";

    public function up(): void
    {
        $this->alter(self::OPTION_TYPES.",'hangup'", 'NULL', self::FAILOVER_TYPES.",'business_hours'");
    }

    /** Refuses while a row uses what the old schema cannot hold: MySQL would drop or rewrite it. */
    public function down(): void
    {
        $inUse = DB::table('ivr_menu_options')->where('destination_type', 'hangup')->orWhereNull('destination_id')->exists()
            || DB::table('ivr_menus')->where('failover_destination_type', 'business_hours')->exists();

        if ($inUse) {
            throw new RuntimeException('Cannot roll back: IVR menus still use hang up on a key or business hours as failover. Re-point those routes first.');
        }

        $this->alter(self::OPTION_TYPES, 'NOT NULL', self::FAILOVER_TYPES);
    }

    private function alter(string $optionTypes, string $destinationIdNull, string $failoverTypes): void
    {
        DB::statement("ALTER TABLE ivr_menu_options MODIFY destination_type ENUM({$optionTypes}) NOT NULL, MODIFY destination_id BIGINT UNSIGNED {$destinationIdNull}");
        DB::statement("ALTER TABLE ivr_menus MODIFY failover_destination_type ENUM({$failoverTypes}) NOT NULL DEFAULT 'hangup'");
    }
};
