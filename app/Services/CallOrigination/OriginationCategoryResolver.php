<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Models\CallOrigination;
use App\Models\QueueCall;
use App\Scopes\OrganizationScope;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Finds the recording category of a call from its session token: its origination row, then the category stored by its first leg (D-3, SR-16). */
class OriginationCategoryResolver
{
    /** The category of a call with no origination row of its own (D-3). */
    public const ORDINARY_CATEGORY = 'inbound';

    /** For the legs of a queue call, which the ACD worker drives (they do not pass the middleware): its call id is the session token. */
    public function forQueueCall(QueueCall $queueCall): string
    {
        return $this->forSessionOrOrdinary((int) $queueCall->organization_id, (string) $queueCall->call_id);
    }

    public function forSessionOrOrdinary(int $organizationId, string $sessionToken): string
    {
        return $this->forSession($organizationId, $sessionToken) ?? self::ORDINARY_CATEGORY;
    }

    /** Four hours: longer than a held queue call lasts. */
    private const STORED_CATEGORY_TTL_SECONDS = 14400;

    /** The categories worth storing: inbound is the default, so it is never written. */
    private const STORABLE_CATEGORIES = ['internal', 'outbound'];

    /**
     * Keeps the category the first leg of an internal or outside-origin call was routed under, for its follow-on
     * legs. Callers pass the verified organization and a category the routing itself set, never request input.
     * A cache failure is logged and swallowed: the call must not fail over a recording-mode lookup.
     */
    public function remember(int $organizationId, string $sessionToken, string $category): void
    {
        if (! in_array($category, self::STORABLE_CATEGORIES, true)) {
            return;
        }

        try {
            Cache::put(self::storedKey($organizationId, $sessionToken), $category, self::STORED_CATEGORY_TTL_SECONDS);
        } catch (Throwable $e) {
            Log::warning('OriginationCategoryResolver: could not store the call category', [
                'organization_id' => $organizationId,
                'exception' => $e::class,
            ]);
        }
    }

    /** Row of this organization first (click-to-call), then the stored category; null for an ordinary call. */
    public function forSession(int $organizationId, string $sessionToken): ?string
    {
        // Webhook requests have no signed-in user, so the scope is lifted and the organization is matched here.
        $fromRow = CallOrigination::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organizationId)
            // BINARY: the column collation ignores case and trailing spaces, a token match must not (as in CallOriginationTransitions).
            ->whereRaw('session_token = BINARY ?', [$sessionToken])
            ->first()
            ?->recordingCategory();

        return $fromRow ?? Cache::get(self::storedKey($organizationId, $sessionToken));
    }

    private static function storedKey(int $organizationId, string $sessionToken): string
    {
        return "callcategory:{$organizationId}:{$sessionToken}";
    }
}
