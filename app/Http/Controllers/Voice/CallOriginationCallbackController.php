<?php

declare(strict_types=1);

namespace App\Http\Controllers\Voice;

use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationPartyType;
use App\Enums\CallOriginationStatus;
use App\Http\Controllers\Controller;
use App\Models\CallOrigination;
use App\Models\OutboundWhitelist;
use App\Scopes\OrganizationScope;
use App\Services\CallOrigination\CallOriginationTransitions;
use App\Services\CallOrigination\OriginationUrlSigner;
use App\Services\CallOrigination\OutsideLegDecision;
use App\Services\CallOrigination\OutsideLegPolicy;
use App\Services\CallQueue\ExtensionPresenceTracker;
use App\Services\CxmlBuilder\CxmlBuilder;
use App\Services\VoiceRouting\OutboundRoutingService;
use App\Services\VoiceRouting\VoiceRoutingManager;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Throwable;

/**
 * Signed provider callbacks for API-originated calls (ADR-0001 decisions 2 and 4, ADR-0003 decision 6).
 * Authenticated only by the purpose-bound HMAC URL: no voice bearer token.
 */
class CallOriginationCallbackController extends Controller
{
    // Non-terminal and outcome-specific provider statuses; "is the session over" is decided by
    // ExtensionPresenceTracker::endsSession, the one terminal-status list.
    private const RINGING_STATUSES = ['ringing', 'ring', 'progress'];

    private const BUSY_STATUSES = ['busy'];

    private const FAILED_STATUSES = ['failed', 'fail', 'error', 'congestion', 'congested'];

    public function __construct(
        private readonly OriginationUrlSigner $signer,
        private readonly CallOriginationTransitions $transitions,
        private readonly VoiceRoutingManager $routing,
        private readonly OutsideLegPolicy $policy,
        private readonly OutboundRoutingService $outboundRouting,
    ) {}

    /** The origin answered: serve the destination's CXML, once. Errors are CXML with HTTP 200. */
    public function connect(Request $request): SymfonyResponse
    {
        $call = $this->authorizedCall($request, OriginationUrlSigner::PURPOSE_CONNECT);

        if ($call === null) {
            return $this->cxml(CxmlBuilder::unavailable());
        }

        // A voice fetch carries the session token as `Session`.
        $token = $request->input('Session');

        if (! $this->sessionTokenMatches($call, $token)) {
            return $this->cxml(CxmlBuilder::unavailable());
        }

        if (! $this->transitions->connect($call->id)) {
            Log::info('Call origination connect ignored: call not awaiting the origin answer', ['call_origination_id' => $call->id]);

            return $this->cxml(CxmlBuilder::simpleHangup());
        }

        $answer = $this->outsideDestinationAnswer($call, $this->connectDecision($call));

        if ($answer !== null) {
            return $answer;
        }

        // The row decides who calls whom and for which tenant; the verified token is the only
        // request value routing sees (as Session and CallSid). Everything else in the body or query is dropped.
        $request->query->replace([]);
        $request->replace(array_filter([
            'Direction' => 'subscriber',
            'From' => $call->origin,
            'To' => $call->destination,
            '_organization_id' => $call->organization_id,
            'Session' => $token,
            'CallSid' => $token,
        ], fn ($value) => $value !== null && $value !== ''));

        // An outside origin routed inbound (M3, own DID) is recorded under the outbound mode (D-3).
        if ($call->origin_type !== CallOriginationPartyType::EXTENSION) {
            $request->attributes->set('origination_category', 'outbound');
        }

        return OrganizationScope::bypass(fn () => $this->routing->handleInbound($request));
    }

    /** A provider session update for the origin leg. Always 204 except a refused call. */
    public function status(Request $request): SymfonyResponse
    {
        $call = $this->authorizedCall($request, OriginationUrlSigner::PURPOSE_STATUS);

        // A session update carries the session token as `token` (as CloudonixWebhookController::sessionUpdate reads it).
        if ($call === null || ! $this->sessionTokenMatches($call, $request->input('token'))) {
            return response('', 403);
        }

        $status = strtolower((string) $request->input('status'));
        $action = $request->input('action');
        $action = is_string($action) ? $action : null;
        $outcome = $this->endingOutcome($call, $status, $action);

        if (in_array($status, self::RINGING_STATUSES, true)) {
            $this->transitions->markOriginRinging($call->id);
        } elseif ($outcome !== null) {
            $this->transitions->end($call->id, $outcome);
        }

        return response('', 204);
    }

    /**
     * The authority, then the destination, as they are now. Null: the destination is inside (an extension or an active own DID, D-1) and routes inbound.
     * Otherwise the decision for the outside number: a refusal, or the rule to dial on (the dial uses this decision's rule, never another lookup).
     * A fault in the check refuses too: the connect fails closed (the log holds the class and id only, never a number).
     */
    private function connectDecision(CallOrigination $call): ?OutsideLegDecision
    {
        try {
            return OrganizationScope::bypass(function () use ($call): ?OutsideLegDecision {
                $refusal = $this->policy->recheck($call);

                return $refusal === null ? $this->policy->destinationDecision($call) : OutsideLegDecision::refused($refusal);
            });
        } catch (Throwable $e) {
            Log::warning('Call origination connect re-check failed', ['call_origination_id' => $call->id, 'exception' => $e::class]);

            return OutsideLegDecision::refused(CallOriginationOutcome::INTERNAL_ERROR);
        }
    }

    /**
     * The answer when the connect ends here, or null when the call routes inbound as before.
     * A refusal ends the row. An allowed external origin (M4) dials on the decision's rule; with no rule it refuses (F-7).
     * An allowed extension origin (M2) is dialed by normal outbound routing, which finds its own rule and the extension's caller ID.
     */
    private function outsideDestinationAnswer(CallOrigination $call, ?OutsideLegDecision $decision): ?SymfonyResponse
    {
        if ($decision === null) {
            return null;
        }

        $isM4 = $decision->isAllowed() && $call->origin_type === CallOriginationPartyType::EXTERNAL;

        $dial = $isM4 && $decision->rule !== null ? $this->m4Dial($call, $decision->rule) : null;

        if ($dial !== null) {
            return $this->cxml($dial);
        }

        $refusal = $decision->refusal ?? ($isM4 ? CallOriginationOutcome::INTERNAL_ERROR : null);

        if ($refusal === null) {
            return null;
        }

        $this->recordRefusal($call, $refusal);

        return $this->cxml(CxmlBuilder::unavailable(OutsideLegPolicy::refusalPrompt($refusal)));
    }

    /** The M4 Dial, capped at the call's own time limit like the origin leg. A fault builds no Dial: the caller refuses and ends the row (fail closed). */
    private function m4Dial(CallOrigination $call, OutboundWhitelist $rule): ?string
    {
        try {
            return OrganizationScope::bypass(fn (): string => $this->outboundRouting->dialViaRule($call->organization_id, $call->destination, $rule, null, $call->call_cap_seconds));
        } catch (Throwable $e) {
            Log::error('Call origination connect dial could not be built', ['call_origination_id' => $call->id, 'exception' => $e::class]);

            return null;
        }
    }

    /**
     * Ends the connected row with the refusal. A fault in the write is logged (class and id only). A fault in the
     * info log line goes to report(), which records the exception itself (message and trace). Either way the answer
     * stays unavailable with no Dial (T-050 N-4).
     */
    private function recordRefusal(CallOrigination $call, CallOriginationOutcome $refusal): void
    {
        try {
            $recorded = $this->transitions->refuseDestination($call->id, $refusal);
        } catch (Throwable $e) {
            Log::error('Call origination connect refusal could not be recorded', ['call_origination_id' => $call->id, 'exception' => $e::class]);

            return;
        }

        if (! $recorded) {
            return;
        }

        // Outside the write's try: a logging fault must not read as a failed write, and must not change the answer.
        try {
            Log::info('call_origination.connect', [
                'organization_id' => $call->organization_id,
                'call_origination_id' => $call->id,
                'matrix_row' => $call->matrixRow(),
                'outcome' => $refusal->value,
            ]);
        } catch (Throwable $e) {
            // The log channel just failed, so it is not used again; report() goes to the exception handler's own sinks.
            report($e);
        }
    }

    private function endingOutcome(CallOrigination $call, string $status, ?string $action): ?CallOriginationOutcome
    {
        // After the answer, a failure is about one dialed phone (a ring group member), not the call: only these or the deletion end it.
        $phoneFailed = $call->status === CallOriginationStatus::CONNECTED
            && $action !== 'deleted'
            && ! in_array($status, ['completed', 'hangup', 'bye'], true);

        return match (true) {
            $phoneFailed, ! ExtensionPresenceTracker::endsSession($status, $action) => null,
            in_array($status, self::BUSY_STATUSES, true) => CallOriginationOutcome::BUSY,
            in_array($status, self::FAILED_STATUSES, true) => CallOriginationOutcome::FAILED,
            default => CallOriginationOutcome::NO_ANSWER,
        };
    }

    /** The row the signed URL names, in the signed organization; null (and a warning) when anything is off. */
    private function authorizedCall(Request $request, string $purpose): ?CallOrigination
    {
        $claims = $this->signer->verify($purpose, $request->query('sd'), $request->query('sig'));

        $call = $claims === null ? null : OrganizationScope::bypass(
            fn () => CallOrigination::query()
                ->whereKey($claims['call_origination_id'])
                ->where('organization_id', $claims['organization_id'])
                ->first()
        );

        if ($call === null) {
            Log::warning('Call origination callback refused: invalid, expired or unknown signed URL', ['purpose' => $purpose]);
        }

        return $call;
    }

    private function sessionTokenMatches(CallOrigination $call, mixed $token): bool
    {
        if ($this->transitions->acceptsSessionToken($call, $token)) {
            return true;
        }

        Log::warning('Call origination callback refused: session token differs from the stored one', ['call_origination_id' => $call->id]);

        return false;
    }

    private function cxml(string $xml): Response
    {
        return response($xml, 200, ['Content-Type' => 'application/xml']);
    }
}
