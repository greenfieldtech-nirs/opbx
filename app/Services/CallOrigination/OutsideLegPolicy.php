<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationPartyType;
use App\Enums\OriginationValueKind;
use App\Models\CallOrigination;
use App\Services\InboundBlacklist\InboundBlacklistService;
use App\Services\VoiceRouting\OutboundRoutingService;

/**
 * Decides whether an external number may be called: an active whitelist rule with a trunk, and no active blacklist entry (SR-06).
 * Also the one re-check of a stored row, shared by the job (before placing) and the connect step (at answer time).
 */
class OutsideLegPolicy
{
    // The words normal outbound routing speaks (OutboundRoutingService), kept here for the connect step's refusal.
    private const PROMPT_NOT_ALLOWED = 'Outbound calls to this destination are not allowed';

    private const PROMPT_ROUTE_ERROR = 'Outbound route configuration error';

    public function __construct(
        private readonly OutboundRoutingService $outboundRouting,
        private readonly InboundBlacklistService $blacklist,
        private readonly OriginationAuthorization $authorization,
        private readonly OriginationClassifier $classifier,
    ) {}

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

    /** The authority, then the destination, as they are now (ADR-0005 decisions 5-6). Null means the call may go on. Runs under the caller's tenant bypass. */
    public function recheck(CallOrigination $call): ?CallOriginationOutcome
    {
        return $this->authorityRefusal($call) ?? $this->destinationRefusal($call);
    }

    public function authorityRefusal(CallOrigination $call): ?CallOriginationOutcome
    {
        return $this->authorization->allows($call) ? null : CallOriginationOutcome::CANCELLED;
    }

    /** An own DID needs no rule, unless it was removed or deactivated since the POST (F-5): the POST's classifier decides. */
    public function destinationRefusal(CallOrigination $call): ?CallOriginationOutcome
    {
        return $this->destinationIsOutside($call)
            ? $this->evaluateDestination($call->organization_id, $call->destination)->refusal
            : null;
    }

    /** What the origin hears when the connect step refuses the call. */
    public static function refusalPrompt(CallOriginationOutcome $refusal): string
    {
        return $refusal === CallOriginationOutcome::OUTBOUND_ROUTE_MISCONFIGURED ? self::PROMPT_ROUTE_ERROR : self::PROMPT_NOT_ALLOWED;
    }

    private function destinationIsOutside(CallOrigination $call): bool
    {
        return match ($call->destination_type) {
            CallOriginationPartyType::EXTERNAL => true,
            CallOriginationPartyType::OWN_DID => $this->classifier->classify($call->destination, $call->organization_id)->kind !== OriginationValueKind::OWN_DID,
            CallOriginationPartyType::EXTENSION => false,
        };
    }
}
