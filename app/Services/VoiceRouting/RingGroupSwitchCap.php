<?php

declare(strict_types=1);

namespace App\Services\VoiceRouting;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Counts how often one call is handed to a ring group from another group or itself, across webhooks.
 * The per-request loop guards reset on every provider callback; this ends a loop that survives them.
 */
class RingGroupSwitchCap
{
    public const MAX_SWITCHES = 5;

    private const TTL_SECONDS = 3600;

    /** Counts one switch for this call; false once the call has used up its switches. */
    public function allows(int $organizationId, Request $request): bool
    {
        $callId = (string) ($request->input('Session') ?: $request->input('CallSid'));
        if ($callId === '') {
            return true; // shortcut: a call without an id cannot be tracked, so it is not capped
        }

        $key = "ringgroup:switches:{$organizationId}:{$callId}";
        Cache::add($key, 0, self::TTL_SECONDS);
        $switches = Cache::increment($key);

        if ($switches > self::MAX_SWITCHES) {
            Log::warning('RingGroupSwitchCap: ring group switch cap reached, ending the call', [
                'organization_id' => $organizationId,
                'switches' => $switches,
                'max' => self::MAX_SWITCHES,
            ]);

            return false;
        }

        return true;
    }
}
