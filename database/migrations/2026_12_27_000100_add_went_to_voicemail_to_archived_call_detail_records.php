<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Warm CDR tier: mirrors call_detail_records.went_to_voicemail. Must run before the next cdr:tier,
 * which copies every hot column.
 */
return new class extends Migration
{
    protected $connection = 'cdr_archive';

    public function up(): void
    {
        Schema::connection($this->connection)->table('archived_call_detail_records', function (Blueprint $table): void {
            $table->boolean('went_to_voicemail')->default(false);
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('archived_call_detail_records', function (Blueprint $table): void {
            $table->dropColumn('went_to_voicemail');
        });
    }
};
