<?php

declare(strict_types=1);

namespace App\Http\Controllers\Traits;

use App\Enums\GrantableResource;
use App\Models\ApiKey;
use App\Models\OutboundWhitelist;
use App\Services\VoiceRouting\ForwardTargetPolicy;

/**
 * The forward save warning tells whether an outbound whitelist rule covers a number, so only a caller
 * who may read the whitelist gets it (the same test as GET /outbound-whitelist).
 */
trait GatesForwardWarnings
{
    /** @return list<array{code: string, field: string, message: string}> */
    private function forwardWarningsForCaller(ForwardTargetPolicy $policy, int $organizationId, ?string $target, string $field): array
    {
        return $this->callerMayReadWhitelist() ? $policy->saveWarnings($organizationId, $target, $field) : [];
    }

    private function callerMayReadWhitelist(): bool
    {
        $caller = request()->user();

        if ($caller instanceof ApiKey) {
            return $caller->levelForResource(GrantableResource::OUTBOUND_WHITELIST) !== null;
        }

        return $caller?->can('viewAny', OutboundWhitelist::class) === true;
    }
}
