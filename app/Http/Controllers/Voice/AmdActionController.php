<?php

declare(strict_types=1);

namespace App\Http\Controllers\Voice;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Webhooks\CloudonixWebhookController;
use App\Models\AutoDialerCallSession;
use App\Models\AutoDialerCampaign;
use App\Scopes\OrganizationScope;
use App\Services\CloudonixClient\CloudonixClient;
use App\Support\PhoneNumberMask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Endpoints for the AMD (Answering Machine Detection) worker.
 *
 * - session(): the worker asks, on stream start, whether the stream's session
 *   token is a known active auto-dialer call session; unknown streams are closed.
 * - handle(): receives a detection result and executes the action configured on
 *   the session's campaign (HANGUP or CONTINUE; empty means HANGUP). The action is never taken from
 *   the request: anyone who could open a stream would otherwise control the call. A voicemail hangs
 *   up at once, or is sent to the campaign's destination again when the beep is heard.
 */
class AmdActionController extends Controller
{
    /**
     * Is this session token a known, active (non-terminated) auto-dialer call?
     */
    public function session(Request $request): JsonResponse
    {
        if ($unauthorized = $this->rejectUnauthorized($request)) {
            return $unauthorized;
        }

        $validated = $request->validate(['session' => ['required', 'string', 'max:255']]);

        $active = OrganizationScope::bypass(
            fn (): bool => AutoDialerCallSession::active()
                ->where('session_token', $validated['session'])
                ->exists()
        );

        if (! $active) {
            Log::warning('AMD session check: unknown or inactive session', [
                'session_token_prefix' => substr($validated['session'], 0, 8),
                'ip' => $request->ip(),
            ]);

            return response()->json(['active' => false], 404);
        }

        return response()->json(['active' => true]);
    }

    /**
     * Handle AMD detection result and execute the campaign's configured action.
     */
    public function handle(Request $request): JsonResponse
    {
        if ($unauthorized = $this->rejectUnauthorized($request)) {
            return $unauthorized;
        }

        $validated = $request->validate([
            'callSid' => ['required', 'string'],
            'streamSid' => ['required', 'string'],
            'session' => ['required', 'string'],
            'result' => ['required', 'string', 'in:voicemail,human,unknown'],
            // Absent from an older worker, which only reported beeps.
            'beep' => ['nullable', 'boolean'],
            'confidence' => ['nullable', 'numeric'],
            'detectionTimeMs' => ['nullable', 'integer'],
            'reason' => ['nullable', 'string'],
        ]);

        $callSid = $validated['callSid'];
        $sessionToken = $validated['session'];
        $result = $validated['result'];
        $beep = (bool) ($validated['beep'] ?? true);
        $confidence = $validated['confidence'] ?? null;
        $detectionTimeMs = $validated['detectionTimeMs'] ?? null;
        $reason = $validated['reason'] ?? null;

        // Worker callback: no authenticated user, so the tenant scope must be bypassed.
        [$session, $campaign] = OrganizationScope::bypass(function () use ($sessionToken): array {
            $session = AutoDialerCallSession::where('session_token', $sessionToken)->first();
            $campaign = $session
                ? AutoDialerCampaign::with('organization.cloudonixSettings')->find($session->campaign_id)
                : null;

            return [$session, $campaign];
        });

        $settings = $campaign?->organization?->cloudonixSettings;
        if (! $session || ! $settings) {
            Log::warning('AMD action: no session, campaign or Cloudonix settings for token', [
                'call_sid' => $callSid,
                'session_token' => $sessionToken,
                'session_found' => $session !== null,
                'campaign_id' => $session?->campaign_id,
            ]);

            return response()->json([
                'status' => 'error',
                'message' => 'No Cloudonix settings found for this session',
            ], 404);
        }

        // A person is never acted on. Otherwise an empty action is HANGUP (what the campaign form
        // shows for it); only an explicit CONTINUE keeps the call.
        $action = $result === 'human' ? 'CONTINUE' : ($campaign->{'action_'.$result} ?: 'HANGUP');

        Log::info('AMD action received', [
            'call_sid' => $callSid,
            'session_token' => $sessionToken,
            'organization_id' => $campaign->organization_id,
            'result' => $result,
            'beep' => $beep,
            'action' => $action,
            'confidence' => $confidence,
            'detection_time_ms' => $detectionTimeMs,
            'reason' => $reason,
        ]);

        try {
            // Update LOCAL session record first (source of truth for CDR processing)
            // This is critical because Cloudonix CDR may not include the profile
            // update due to race conditions when the call ends immediately.
            // A late retry of the no-beep callback must not overwrite what the beep callback stored.
            OrganizationScope::bypass(fn () => AutoDialerCallSession::whereKey($session->id)
                ->when(! $beep, fn ($query) => $query->whereNull('amd_result'))
                ->update(['amd_result' => $result, 'amd_confidence' => $confidence]));

            // An ended call gets no further updates; the result above still serves its CDR.
            if (Cache::has(CloudonixWebhookController::deletedSessionKey($campaign->organization_id, $sessionToken))) {
                Log::info('AMD action: call already ended, nothing sent', ['session_id' => $session->id]);

                return response()->json(['status' => 'ok']);
            }

            $client = new CloudonixClient($settings);

            $profile = [
                'amd' => [
                    'result' => $result,
                    'confidence' => $confidence,
                    'detectionTimeMs' => $detectionTimeMs,
                    'reason' => $reason,
                    'timestamp' => now()->toIso8601String(),
                ],
            ];

            // Switched before the profile update, so the person is not kept waiting.
            if ($result === 'voicemail' && $action !== 'HANGUP' && $beep) {
                return $this->reroute($client, $session, $campaign, $profile);
            }

            $profileUpdated = $this->updateProfile($client, $sessionToken, $profile);

            if ($action === 'HANGUP') {
                $success = $client->disconnectSession($sessionToken);
                Log::info('AMD action: HANGUP executed', [
                    'call_sid' => $callSid,
                    'session_token' => $sessionToken,
                    'success' => $success,
                ]);

                return response()->json([
                    'status' => $success ? 'ok' : 'error',
                    'action' => 'hangup',
                    'profile_updated' => $profileUpdated,
                ]);
            }

            Log::info('AMD action: CONTINUE — no action taken', [
                'call_sid' => $callSid,
                'session_token' => $sessionToken,
            ]);

            return response()->json([
                'status' => 'ok',
                'action' => 'continue',
                'profile_updated' => $profileUpdated,
            ]);
        } catch (\Exception $e) {
            Log::error('AMD action: Exception while executing action', [
                'call_sid' => $callSid,
                'session_token' => $sessionToken,
                'action' => $action,
                'exception' => $e->getMessage(),
            ]);

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Send the call to its destination again, once per call session: the worker retries its
     * callbacks and two may run at the same time. A failed switch releases the claim and answers
     * 502, which makes the worker retry.
     *
     * @param  array<string, mixed>  $profile
     */
    private function reroute(CloudonixClient $client, AutoDialerCallSession $session, AutoDialerCampaign $campaign, array $profile): JsonResponse
    {
        $claim = "amd:reroute:{$session->id}";
        if (! Cache::add($claim, true, now()->addDay())) {
            Log::info('AMD action: call was already re-routed', ['session_id' => $session->id]);

            return response()->json(['status' => 'ok', 'action' => 'reroute']);
        }

        try {
            $switched = $client->switchVoiceApplication(
                $session->session_token,
                CampaignRerouteController::signedUrl($campaign->organization_id, $session->id)
            );
        } catch (\Throwable $e) {
            // shortcut: a switch accepted by Cloudonix whose response is lost is sent again by the
            // retry; keep the claim on timeouts if the client ever reports them apart.
            Log::warning('AMD action: re-route request failed', [
                'session_id' => $session->id,
                'exception' => PhoneNumberMask::maskInText($e->getMessage()),
            ]);
            $switched = false;
        }

        if (! $switched) {
            Cache::forget($claim);

            return response()->json(['status' => 'error', 'action' => 'reroute'], 502);
        }

        Log::info('AMD action: call re-routed to its destination', ['session_id' => $session->id]);

        return response()->json([
            'status' => 'ok',
            'action' => 'reroute',
            'profile_updated' => $this->updateProfile($client, $session->session_token, $profile),
        ]);
    }

    /**
     * Copy the result to the Cloudonix session profile. Best effort (the local session record is
     * the source of truth), so it never stops the call action.
     *
     * @param  array<string, mixed>  $profile
     */
    private function updateProfile(CloudonixClient $client, string $sessionToken, array $profile): bool
    {
        try {
            $updated = $client->updateSessionProfile($sessionToken, $profile);
        } catch (\Throwable $e) {
            Log::warning('AMD action: Session profile update failed', [
                'session_token' => $sessionToken,
                'exception' => PhoneNumberMask::maskInText($e->getMessage()),
            ]);

            return false;
        }

        Log::info('AMD action: Session profile updated', [
            'session_token' => $sessionToken,
            'profile' => $profile,
            'success' => $updated,
        ]);

        return $updated;
    }

    /**
     * Validate the AMD worker's Bearer token; returns a 401 response on failure.
     */
    private function rejectUnauthorized(Request $request): ?JsonResponse
    {
        $authHeader = (string) $request->header('Authorization', '');
        $expectedToken = (string) config('services.amd_worker.api_token', '');

        if ($expectedToken === '') {
            Log::error('AMD worker: AMD_WORKER_API_TOKEN is not configured');

            return response()->json(['status' => 'error', 'message' => 'AMD worker authentication is not configured'], 503);
        }

        if (hash_equals('Bearer '.$expectedToken, $authHeader)) {
            return null;
        }

        Log::warning('AMD worker: Unauthorized request', [
            'path' => $request->path(),
            'ip' => $request->ip(),
            'auth_present' => $authHeader !== '',
        ]);

        return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
    }
}
