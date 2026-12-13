<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Services\InboundBlacklist\InboundBlacklistService;
use App\Services\VoiceRouting\OutboundRoutingService;

/** Decides whether an external number may be called: an active whitelist rule with a trunk, and no active blacklist entry (SR-06). */
class OutsideLegPolicy
{
    public function __construct(
        private readonly OutboundRoutingService $outboundRouting,
        private readonly InboundBlacklistService $blacklist,
    ) {}

    /** @throws CallOriginationException */
    public function checkDestination(int $organizationId, string $e164Number): void
    {
        $rule = $this->outboundRouting->findOutboundWhitelistEntry($organizationId, $e164Number)
            ?? throw CallOriginationException::destinationNotAllowed();

        // Not empty(): a trunk named "0" is valid.
        if ($rule->outbound_trunk_name === null || $rule->outbound_trunk_name === '') {
            throw CallOriginationException::outboundRouteMisconfigured();
        }

        if ($this->blacklist->findAnyActiveMatch($e164Number, $organizationId) !== null) {
            throw CallOriginationException::destinationBlocked();
        }
    }
}
