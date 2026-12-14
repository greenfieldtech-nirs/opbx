<?php

declare(strict_types=1);

namespace App\Http\Controllers\Voice;

use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationPartyType;
use App\Enums\OriginationValueKind;
use App\Http\Controllers\Controller;
use App\Models\CallOrigination;
use App\Scopes\OrganizationScope;
use App\Services\CallOrigination\CallOriginationTransitions;
use App\Services\CallOrigination\OriginationAuthorization;
use App\Services\CallOrigination\OriginationClassifier;
use App\Services\CallOrigination\OriginationUrlSigner;
use App\Services\CallOrigination\OutsideLegPolicy;
use App\Services\CallQueue\ExtensionPresenceTracker;
use App\Services\CxmlBuilder\CxmlBuilder;
use App\Services\VoiceRouting\VoiceRoutingManager;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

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
        private readonly OriginationAuthorization $authorization,
        private readonly OriginationClassifier $classifier,
        private readonly OutsideLegPolicy $policy,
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

        $refusal = $this->connectRefusal($call);

        if ($refusal !== null) {
            $this->transitions->refuseDestination($call->id, $refusal);
            Log::info('Call origination connect refused: destination no longer allowed', ['call_origination_id' => $call->id, 'outcome' => $refusal->value]);

            return $this->cxml(CxmlBuilder::unavailable(
                $refusal === CallOriginationOutcome::OUTBOUND_ROUTE_MISCONFIGURED
                    ? 'Outbound route configuration error'
                    : 'Outbound calls to this destination are not allowed'
            ));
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
        $outcome = $this->endingOutcome($status, $action);

        if (in_array($status, self::RINGING_STATUSES, true)) {
            $this->transitions->markOriginRinging($call->id);
        } elseif ($outcome !== null) {
            $this->transitions->end($call->id, $outcome);
        }

        return response('', 204);
    }

    /**
     * The authority and the outside destination as they are now, not as the job saw them (ADR-0005 decisions 5-6).
     * An own DID removed or deactivated since the POST is checked as external (F-5), as the job does.
     */
    private function connectRefusal(CallOrigination $call): ?CallOriginationOutcome
    {
        return OrganizationScope::bypass(function () use ($call): ?CallOriginationOutcome {
            if (! $this->authorization->allows($call)) {
                return CallOriginationOutcome::CANCELLED;
            }

            return $this->destinationIsOutside($call)
                ? $this->policy->evaluateDestination($call->organization_id, $call->destination)->refusal
                : null;
        });
    }

    private function destinationIsOutside(CallOrigination $call): bool
    {
        return match ($call->destination_type) {
            CallOriginationPartyType::EXTERNAL => true,
            CallOriginationPartyType::OWN_DID => $this->classifier->classify($call->destination, $call->organization_id)->kind !== OriginationValueKind::OWN_DID,
            CallOriginationPartyType::EXTENSION => false,
        };
    }

    private function endingOutcome(string $status, ?string $action): ?CallOriginationOutcome
    {
        return match (true) {
            ! ExtensionPresenceTracker::endsSession($status, $action) => null,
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
