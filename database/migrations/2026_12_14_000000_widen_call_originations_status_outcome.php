<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * ADR-0005: room for the `queued` status and the longer outcome values, and an index
     * for the sweep that expires stale queued rows.
     */
    public function up(): void
    {
        Schema::table('call_originations', function (Blueprint $table) {
            $table->string('outcome', 40)->nullable()->change();
            $table->string('status', 32)->default('placing')->change();
            $table->index(['status', 'created_at']);
        });
    }

    /** Narrowing fails on values that no longer fit; nothing is truncated. */
    public function down(): void
    {
        Schema::table('call_originations', function (Blueprint $table) {
            // Narrow first: a long stored value makes this throw, and the index must survive that.
            $table->string('outcome', 20)->nullable()->change();
            $table->string('status', 20)->default('placing')->change();
            $table->dropIndex(['status', 'created_at']);
        });
    }
};
