<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Models\CallOrigination;
use App\Scopes\OrganizationScope;

/** Finds the recording category of an API-originated call from its session token (D-3, SR-16). */
class OriginationCategoryResolver
{
    /** The category of a call with no origination row of its own (D-3). */
    public const ORDINARY_CATEGORY = 'inbound';

    /** For legs the ACD worker drives, which do not pass the middleware. */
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
            ->where('session_token', $sessionToken)
            ->first()
            ?->recordingCategory();
    }
}
