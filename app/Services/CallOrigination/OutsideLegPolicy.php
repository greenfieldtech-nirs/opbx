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
 * Also the one re-check of a stored row (authority and destination), shared by the job (before placing) and the connect step (at answer time).
 * The origin is checked in the job only (ADR-0005, ATP-9).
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
        return $this->evaluate($organizationId, $e164Number, CallOriginationOutcome::DESTINATION_NOT_ALLOWED, CallOriginationOutcome::DESTINATION_BLOCKED);
    }

    /** The same rule, trunk and blacklist test for an external origin; the decision's rule is the one the origin leg dials on (F-7). */
    public function evaluateOrigin(int $organizationId, string $e164Number): OutsideLegDecision
    {
        return $this->evaluate($organizationId, $e164Number, CallOriginationOutcome::ORIGIN_NOT_ALLOWED, CallOriginationOutcome::ORIGIN_BLOCKED);
    }

    /**
     * The origin of a stored row, for the job only: the connect does not re-check it, because its leg is already placed and answered (ADR-0005, ATP-9).
     * Null for an extension origin, which needs no number policy. An own-DID origin is not placeable, so it refuses.
     */
    public function originDecision(CallOrigination $call): ?OutsideLegDecision
    {
        return match ($call->origin_type) {
            CallOriginationPartyType::EXTENSION => null,
            CallOriginationPartyType::EXTERNAL => $this->evaluateOrigin($call->organization_id, $call->origin),
            // Unreachable today (the POST never stores it); fails closed if a row ever carries it.
            CallOriginationPartyType::OWN_DID => OutsideLegDecision::refused(CallOriginationOutcome::ORIGIN_NOT_ALLOWED),
        };
    }

    private function evaluate(int $organizationId, string $e164Number, CallOriginationOutcome $notAllowed, CallOriginationOutcome $blocked): OutsideLegDecision
    {
        $rule = $this->outboundRouting->findOutboundWhitelistEntry($organizationId, $e164Number);

        if ($rule === null) {
            return OutsideLegDecision::refused($notAllowed);
        }

        // Not empty(): a trunk named "0" is valid.
        if ($rule->outbound_trunk_name === null || $rule->outbound_trunk_name === '') {
            return OutsideLegDecision::refused(CallOriginationOutcome::OUTBOUND_ROUTE_MISCONFIGURED);
        }

        if ($this->blacklist->findAnyActiveMatch($e164Number, $organizationId) !== null) {
            return OutsideLegDecision::refused($blocked);
        }

        return OutsideLegDecision::allowed($rule);
    }

    /** The authority, then the destination, as they are now (ADR-0005 decisions 5-6). Null means the call may go on. Runs under the caller's tenant bypass. The job adds originDecision() after it. */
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
        return $this->destinationDecision($call)?->refusal;
    }

    /**
     * The destination of a stored row as it is now. Null when it is inside (an extension or an active own DID): the connect routes it inbound.
     * An allowed decision carries the rule the connect dials on, so the connect needs no second lookup.
     */
    public function destinationDecision(CallOrigination $call): ?OutsideLegDecision
    {
        return $this->destinationIsOutside($call)
            ? $this->evaluateDestination($call->organization_id, $call->destination)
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
