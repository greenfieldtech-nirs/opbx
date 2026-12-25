<?php

declare(strict_types=1);

use App\Services\VoiceRouting\VoiceRoutingCacheService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Removes the "custom logic" extension type, which was never built. Leftover rows become inactive
 * user extensions (number and configuration kept), because a type the enum lacks cannot be read.
 */
return new class extends Migration
{
    public function up(): void
    {
        $leftovers = DB::table('extensions')->where('type', 'custom_logic')->get(['id', 'organization_id', 'extension_number']);

        DB::table('extensions')->whereIn('id', $leftovers->pluck('id'))->where('type', 'custom_logic')
            ->update(['type' => 'user', 'status' => 'inactive', 'updated_at' => now()]);

        // The query builder fires no observers, and a cached copy of the old type cannot be read either.
        foreach ($leftovers as $extension) {
            app(VoiceRoutingCacheService::class)->invalidateExtension((int) $extension->organization_id, $extension->extension_number);
        }

        Log::info('Removed the custom logic extension type', ['extensions_set_to_inactive_user' => $leftovers->count()]);

        $this->alter("'user','virtual','conference','ring_group','ivr','ai_assistant','forward','queue','ai_load_balancer'");
    }

    /** Restores the enum value only: the converted rows stay inactive user extensions. */
    public function down(): void
    {
        $this->alter("'user','virtual','conference','ring_group','ivr','ai_assistant','custom_logic','forward','queue','ai_load_balancer'");
    }

    private function alter(string $types): void
    {
        DB::statement("ALTER TABLE extensions MODIFY COLUMN type ENUM({$types}) NOT NULL DEFAULT 'user'");
    }
};
