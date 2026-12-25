<?php

declare(strict_types=1);

namespace App\Services\VoiceRouting\Strategies;

use App\Enums\ExtensionType;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Services\CallRecording\CallRecordingDecisionService;
use App\Services\CxmlBuilder\CxmlBuilder;
use App\Services\VoiceRouting\ForwardTargetPolicy;
use App\Support\PhoneNumberMask;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class ForwardRoutingStrategy implements RoutingStrategy
{
    public function __construct(private readonly ForwardTargetPolicy $forwardPolicy) {}

    public function canHandle(ExtensionType $type): bool
    {
        return $type === ExtensionType::FORWARD;
    }

    public function route(Request $request, DidNumber $did, array $destination): Response
    {
        /** @var Extension $extension */
        $extension = $destination['extension'] ?? null;

        if (! $extension) {
            return response(CxmlBuilder::unavailable('Forward extension not found'), 200, ['Content-Type' => 'application/xml']);
        }

        $config = $extension->configuration ?? [];
        $forwardTo = $this->forwardPolicy->dialTarget((string) ($config['forward_to'] ?? ''));

        if (! $forwardTo) {
            return $this->destinationNotConfigured();
        }

        // A forward is dialed only as an extension number or as an outside number a whitelist rule matches; a SIP address is never dialed.
        if (! $this->forwardPolicy->allowsAtDial((int) $extension->organization_id, $forwardTo, [
            'source' => 'forward_extension',
            'extension_id' => $extension->id,
        ])) {
            return $this->destinationNotConfigured();
        }

        $recording = app(CallRecordingDecisionService::class)->resolve(
            (int) $request->input('_organization_id'),
            $request->input('_call_category', 'inbound')
        );

        // Case 1: External phone number (E.164 format, starts with +)
        if ($this->forwardPolicy->isDialableE164($forwardTo)) {
            return response(
                CxmlBuilder::simpleDial($forwardTo, null, null, null, null, $recording->record, $recording->recordingStatusCallback),
                200,
                ['Content-Type' => 'application/xml']
            );
        }

        // Case 2: Internal extension number
        $organizationId = $extension->organization_id;

        $targetExtension = Extension::where('organization_id', $organizationId)
            ->where('extension_number', $forwardTo)
            ->first();

        // The configured value is never spoken to the caller: one generic answer for every unreachable target.
        $sipUri = $targetExtension?->isActive() ? $targetExtension->getSipUri() : null;
        if (! $sipUri) {
            Log::warning('ForwardRoutingStrategy: Forward target extension is not reachable', [
                'extension_id' => $extension->id,
                'organization_id' => $organizationId,
                'reason' => match (true) {
                    $targetExtension === null => 'not_found',
                    ! $targetExtension->isActive() => 'inactive',
                    default => 'no_sip_uri',
                },
                'forward_to' => PhoneNumberMask::mask($forwardTo),
            ]);

            return $this->destinationNotConfigured();
        }

        return response(
            CxmlBuilder::dialExtension($sipUri, null, $recording->record, $recording->recordingStatusCallback),
            200,
            ['Content-Type' => 'application/xml']
        );
    }

    /** Same answer as a Forward extension with no `forward_to`; also the answer of a skipped forward. */
    private function destinationNotConfigured(): Response
    {
        return response(CxmlBuilder::unavailable('Forward destination not configured'), 200, ['Content-Type' => 'application/xml']);
    }
}
