<?php

declare(strict_types=1);

namespace App\Http\Controllers\Voice;

use App\Enums\CallOriginationOutcome;
use App\Http\Controllers\Controller;
use App\Models\CallOrigination;
use App\Scopes\OrganizationScope;
use App\Services\CallOrigination\CallOriginationTransitions;
use App\Services\CallOrigination\OriginationUrlSigner;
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
    // Provider session statuses, as recognized by CloudonixWebhookController::sessionUpdate and
    // ExtensionPresenceTracker::TERMINAL_STATUSES.
    private const RINGING_STATUSES = ['ringing', 'ring', 'progress'];

    private const BUSY_STATUSES = ['busy'];

    private const FAILED_STATUSES = ['failed', 'fail', 'error', 'congestion', 'congested'];

    private const UNANSWERED_STATUSES = ['cancel', 'cancelled', 'canceled', 'completed', 'hangup', 'bye'];

    public function __construct(
        private readonly OriginationUrlSigner $signer,
        private readonly CallOriginationTransitions $transitions,
        private readonly VoiceRoutingManager $routing,
    ) {}

    /** The origin answered: serve the destination's CXML, once. Errors are CXML with HTTP 200. */
    public function connect(Request $request): SymfonyResponse
    {
        $call = $this->authorizedCall($request, OriginationUrlSigner::PURPOSE_CONNECT);

        if ($call === null) {
            return $this->cxml(CxmlBuilder::unavailable());
        }

        if (! $this->sessionTokenMatches($call, $request)) {
            return $this->cxml(CxmlBuilder::unavailable());
        }

        if (! $this->transitions->connect($call->id)) {
            Log::info('Call origination connect ignored: call not awaiting the origin answer', ['call_origination_id' => $call->id]);

            return $this->cxml(CxmlBuilder::simpleHangup());
        }

        // The row, not the request body, decides who calls whom and for which tenant.
        $request->merge([
            'Direction' => 'subscriber',
            'From' => $call->origin,
            'To' => $call->destination,
            '_organization_id' => $call->organization_id,
        ]);

        return OrganizationScope::bypass(fn () => $this->routing->handleInbound($request));
    }

    /** A provider session update for the origin leg. Always 204 except a refused call. */
    public function status(Request $request): SymfonyResponse
    {
        $call = $this->authorizedCall($request, OriginationUrlSigner::PURPOSE_STATUS);

        if ($call === null || ! $this->sessionTokenMatches($call, $request)) {
            return response('', 403);
        }

        $status = strtolower((string) $request->input('status'));

        if (in_array($status, self::RINGING_STATUSES, true)) {
            $this->transitions->markOriginRinging($call->id);
        } elseif ($outcome = $this->endingOutcome($status, $request->input('action'))) {
            $this->transitions->end($call->id, $outcome);
        }

        return response('', 204);
    }

    private function endingOutcome(string $status, mixed $action): ?CallOriginationOutcome
    {
        return match (true) {
            in_array($status, self::BUSY_STATUSES, true) => CallOriginationOutcome::BUSY,
            in_array($status, self::FAILED_STATUSES, true) => CallOriginationOutcome::FAILED,
            in_array($status, self::UNANSWERED_STATUSES, true), $action === 'deleted' => CallOriginationOutcome::NO_ANSWER,
            default => null,
        };
    }

    /** The row the signed URL names, in the signed organization; null (and a warning) when anything is off. */
    private function authorizedCall(Request $request, string $purpose): ?CallOrigination
    {
        $claims = $this->signer->verify($purpose, (string) $request->query('sd', ''), (string) $request->query('sig', ''));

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

    private function sessionTokenMatches(CallOrigination $call, Request $request): bool
    {
        $token = $request->input('token') ?? $request->input('Session');

        // ADR-0003 decision 6: only a row with no stored token may accept a callback without one.
        // Once a token is stored, a missing, empty or non-string token is a mismatch.
        $matches = ($token === null || $token === '')
            ? $call->session_token === null
            : is_string($token) && $this->transitions->claimSessionToken($call, $token);

        if ($matches) {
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
