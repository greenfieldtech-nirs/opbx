<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Models\CallOrigination;
use App\Models\QueueCall;
use App\Scopes\OrganizationScope;

/** Finds the recording category of an API-originated call from its session token (D-3, SR-16). */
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

    /** Null when no origination row of this organization carries the token: an ordinary call. */
    public function forSession(int $organizationId, string $sessionToken): ?string
    {
        // Webhook requests have no signed-in user, so the scope is lifted and the organization is matched here.
        return CallOrigination::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organizationId)
            // BINARY: the column collation ignores case and trailing spaces, a token match must not (as in CallOriginationTransitions).
            ->whereRaw('session_token = BINARY ?', [$sessionToken])
            ->first()
            ?->recordingCategory();
    }
}
