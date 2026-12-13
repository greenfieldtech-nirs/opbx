<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Enums\CallOriginationOutcome;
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
        $refusal = $this->evaluateDestination($organizationId, $e164Number)->refusal;

        if ($refusal !== null) {
            throw match ($refusal) {
                CallOriginationOutcome::DESTINATION_NOT_ALLOWED => CallOriginationException::destinationNotAllowed(),
                CallOriginationOutcome::OUTBOUND_ROUTE_MISCONFIGURED => CallOriginationException::outboundRouteMisconfigured(),
                CallOriginationOutcome::DESTINATION_BLOCKED => CallOriginationException::destinationBlocked(),
            };
        }
    }

    public function evaluateDestination(int $organizationId, string $e164Number): OutsideLegDecision
    {
        $rule = $this->outboundRouting->findOutboundWhitelistEntry($organizationId, $e164Number);

        if ($rule === null) {
            return OutsideLegDecision::refused(CallOriginationOutcome::DESTINATION_NOT_ALLOWED);
        }

        // Not empty(): a trunk named "0" is valid.
        if ($rule->outbound_trunk_name === null || $rule->outbound_trunk_name === '') {
            return OutsideLegDecision::refused(CallOriginationOutcome::OUTBOUND_ROUTE_MISCONFIGURED);
        }

        if ($this->blacklist->findAnyActiveMatch($e164Number, $organizationId) !== null) {
            return OutsideLegDecision::refused(CallOriginationOutcome::DESTINATION_BLOCKED);
        }

        return OutsideLegDecision::allowed($rule);
    }
}
