<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per API-placed call (origin leg first, destination routed after the origin answers).
     */
    public function up(): void
    {
        Schema::create('call_originations', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('api_key_id')->nullable()->constrained('api_keys')->nullOnDelete();
            $table->string('origin_type', 20);
            $table->string('destination_type', 20);
            $table->string('origin', 32);
            $table->string('destination', 32);
            $table->string('status', 20)->default('placing');
            $table->string('outcome', 20)->nullable();
            $table->unsignedInteger('call_cap_seconds');
            $table->string('session_token')->nullable()->index();
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'created_at', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('call_originations');
    }
};
