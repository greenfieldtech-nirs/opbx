<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the call was sent to voicemail. Set at ingest; existing rows stay false.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('call_detail_records', function (Blueprint $table): void {
            $table->boolean('went_to_voicemail')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('call_detail_records', function (Blueprint $table): void {
            $table->dropColumn('went_to_voicemail');
        });
    }
};
