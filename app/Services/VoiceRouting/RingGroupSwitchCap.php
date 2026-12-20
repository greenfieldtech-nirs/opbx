<?php

declare(strict_types=1);

namespace App\Services\VoiceRouting;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Counts how often one call is handed to a ring group or a call queue from a ring group, across webhooks.
 * The per-request loop guards reset on every provider callback; this ends a loop that survives them.
 */
class RingGroupSwitchCap
{
    public const MAX_SWITCHES = 5;

    private const TTL_SECONDS = 3600;

    /** Counts one switch for this call; false once the call has used up its switches, or has no call id to count on. */
    public function allows(int $organizationId, Request $request): bool
    {
        // CallSid first: the voice, ring group callback and queue callback requests all require it, Session is optional on each,
        // and the queue stores the call under it; keying on Session would split one call's count when a webhook lacks it.
        $callId = (string) ($request->input('CallSid') ?: $request->input('Session'));
        if ($callId === '') {
            Log::warning('RingGroupSwitchCap: switch without a call id refused, ending the call', [
                'organization_id' => $organizationId,
                'reason' => 'no_call_id',
            ]);

            return false;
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
