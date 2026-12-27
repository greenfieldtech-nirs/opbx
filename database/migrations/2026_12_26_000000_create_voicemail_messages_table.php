<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per Cloudonix session that reached voicemail.
     */
    public function up(): void
    {
        Schema::create('voicemail_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('extension_id')->nullable()->constrained()->nullOnDelete();
            // No foreign key: nulling it would hand a deleted user's messages to the next user (ADR-0007 decision 6).
            $table->unsignedBigInteger('left_for_user_id')->nullable();
            $table->string('caller_number', 32)->nullable();
            $table->string('session_token', 191);
            $table->string('status', 20);
            $table->text('source_url')->nullable();
            $table->string('storage_path')->nullable();
            $table->string('mime_type')->nullable();
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->unsignedTinyInteger('email_attempts')->default(0);
            $table->timestamp('heard_at')->nullable();
            $table->timestamp('email_settled_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['organization_id', 'session_token']);
            $table->index(['extension_id', 'status', 'created_at']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voicemail_messages');
    }
};
