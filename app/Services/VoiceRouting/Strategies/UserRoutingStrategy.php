<?php

declare(strict_types=1);

namespace App\Services\VoiceRouting\Strategies;

use App\Enums\ExtensionType;
use App\Models\CallDetailRecord;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Services\CallRecording\CallRecordingDecisionService;
use App\Services\CxmlBuilder\CxmlBuilder;
use App\Services\Voicemail\VoicemailCallbackUrl;
use App\Services\VoiceRouting\ForwardTargetPolicy;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class UserRoutingStrategy implements RoutingStrategy
{
    public function __construct(
        private readonly ForwardRoutingStrategy $forwardStrategy,
        private readonly ForwardTargetPolicy $forwardPolicy,
        private readonly VoicemailCallbackUrl $voicemailUrls,
    ) {}

    public function canHandle(ExtensionType $type): bool
    {
        return $type === ExtensionType::USER;
    }

    public function route(Request $request, DidNumber $did, array $destination): Response
    {
        // $destination['extension'] should hold the Extension model
        /** @var Extension $extension */
        $extension = $destination['extension'] ?? null;

        if (! $extension) {
            return response(CxmlBuilder::unavailable('Extension not found'), 200, ['Content-Type' => 'application/xml']);
        }

        // Check if extension is active
        if (! $extension->isActive()) {
            return response(CxmlBuilder::unavailable('Extension is not available'), 200, ['Content-Type' => 'application/xml']);
        }

        // A single-target dial (DID, IVR option, business hours, fallbacks): this extension takes the call.
        $sessionToken = $request->input('Session') ?: $request->input('CallSid');

        CallDetailRecord::recordAnsweringExtension(
            (int) $request->input('_organization_id'),
            $sessionToken,
            (string) $extension->extension_number,
        );

        // Check if this user extension has forwarding configuration
        $config = $extension->configuration ?? [];
        $forwardTo = $config['forward_to'] ?? null;

        // A forward with no matching whitelist rule is skipped: the user's own phones ring instead.
        // The pre-check is needed here because ForwardRoutingStrategy would answer "unavailable", not fall through;
        // its own lookup repeats this one silently when the forward is allowed.
        if ($forwardTo && $this->forwardPolicy->allowsAtDial((int) $extension->organization_id, (string) $forwardTo, [
            'source' => 'user_forward',
            'extension_id' => $extension->id,
        ])) {
            return $this->forwardStrategy->route($request, $did, $destination);
        }

        // E.164 normalization for caller ID if needed, or use From
        $from = $request->input('From');

        // For internal extension dialing, use just the extension number
        // This creates <Number> tags instead of <Sip> tags for proper internal routing

        $recording = app(CallRecordingDecisionService::class)->resolve(
            (int) $request->input('_organization_id'),
            $request->input('_call_category', 'inbound')
        );

        // A missed call to a voicemail extension is answered by the dial's action.
        $voicemailAction = $extension->voicemail_enabled
            ? $this->voicemailUrls->dialResult($extension, is_string($sessionToken) ? $sessionToken : null)
            : null;

        return response(
            CxmlBuilder::dialExtension(
                $extension->extension_number,
                30,
                $recording->record,
                $recording->recordingStatusCallback,
                $voicemailAction,
            ),
            200,
            ['Content-Type' => 'application/xml']
        );
    }
}
