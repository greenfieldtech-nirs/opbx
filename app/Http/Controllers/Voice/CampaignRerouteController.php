<?php

declare(strict_types=1);

namespace App\Http\Controllers\Voice;

use App\Enums\AiCallAttemptSource;
use App\Http\Controllers\Controller;
use App\Models\AutoDialerCallSession;
use App\Models\AutoDialerCampaign;
use App\Models\AutoDialerDestination;
use App\Scopes\OrganizationScope;
use App\Services\AiMonitor\AiCallRecorder;
use App\Services\AutoDialer\AutoDialerCloudonixService;
use App\Services\CloudonixSettingsResolver;
use App\Services\CxmlBuilder\CxmlBuilder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

/**
 * An auto-dialer call sent to its campaign destination again after a voicemail beep.
 *
 * The answer is the campaign's destination CXML without the answering machine detection stream,
 * so detection does not run twice. The signed URL carries the call session id only; organization,
 * campaign and contact all come from that session.
 */
class CampaignRerouteController extends Controller
{
    // Cloudonix fetches the URL as soon as the call is switched to it.
    private const URL_VALID_MINUTES = 5;

    public static function signedUrl(int $organizationId, int $sessionId): string
    {
        return app(CloudonixSettingsResolver::class)->webhookBaseUrl($organizationId)
            .URL::temporarySignedRoute('voice.campaign-reroute', now()->addMinutes(self::URL_VALID_MINUTES), [
                'session' => $sessionId,
            ], absolute: false);
    }

    // shortcut: a re-picked load balancer member adds a second AI Monitor row until the CDR excludes both (voicemail).
    public function __invoke(Request $request, AutoDialerCloudonixService $dialer, AiCallRecorder $recorder): Response
    {
        if (! $request->hasValidRelativeSignature()) {
            Log::warning('CampaignRerouteController: invalid or expired signature');

            return $this->xml(CxmlBuilder::simpleHangup());
        }

        $sessionId = (int) $request->query('session');

        $callSid = (string) $request->input('CallSid');

        return OrganizationScope::bypass(function () use ($sessionId, $callSid, $dialer, $recorder): Response {
            $session = AutoDialerCallSession::find($sessionId);
            // The link belongs to one call: another call must not be able to reuse it.
            if ($session && ! hash_equals((string) $session->session_token, $callSid)) {
                Log::warning('CampaignRerouteController: link used by another call', ['session_id' => $sessionId]);

                return $this->xml(CxmlBuilder::simpleHangup());
            }

            $campaign = $session ? AutoDialerCampaign::where('organization_id', $session->organization_id)->find($session->campaign_id) : null;
            $destination = $campaign ? AutoDialerDestination::where('organization_id', $campaign->organization_id)->find($session->destination_id) : null;

            if (! $campaign || ! $destination) {
                Log::warning('CampaignRerouteController: call session, campaign or destination not found', [
                    'session_id' => $sessionId,
                ]);

                return $this->xml(CxmlBuilder::simpleHangup());
            }

            // Built now, not at origination: the ring group / queue link inside is short lived too.
            $cxml = $dialer->destinationCxml($campaign, $destination, reroutedCallSid: $session->session_token);

            // A load balancer may pick another assistant this time; a plain assistant is already recorded.
            $aiTarget = $dialer->aiTarget();
            if (isset($aiTarget['ai_load_balancer_id'])) {
                $recorder->started(
                    $campaign->organization_id,
                    $aiTarget['ai_assistant_id'],
                    $aiTarget['ai_load_balancer_id'],
                    $session->session_token,
                    AiCallAttemptSource::AUTO_DIALER,
                );
            }

            Log::info('CampaignRerouteController: sending the call to its destination again', [
                'organization_id' => $campaign->organization_id,
                'campaign_id' => $campaign->id,
                'session_id' => $session->id,
            ]);

            return $this->xml($cxml);
        });
    }

    private function xml(string $cxml): Response
    {
        return response($cxml, 200, ['Content-Type' => 'application/xml']);
    }
}
