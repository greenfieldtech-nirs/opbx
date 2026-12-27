<?php

declare(strict_types=1);

namespace App\Http\Controllers\Voice;

use App\Http\Controllers\Controller;
use App\Services\CallRecording\CallRecordingDecisionService;
use App\Services\CxmlBuilder\CxmlBuilder;
use App\Services\VoiceRouting\AttendedTransferService;
use App\Services\VoiceRouting\CallTransferService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Attended transfer callbacks (signed URLs, no Bearer auth). See AttendedTransferService.
 */
final class AttendedTransferController extends Controller
{
    public function __construct(
        private readonly AttendedTransferService $transfers,
    ) {}

    public function consult(Request $request): Response
    {
        $context = $this->context($request, 'consult');

        if ($context === null) {
            return response(CxmlBuilder::simpleHangup(), 200, ['Content-Type' => 'application/xml']);
        }

        $id = (string) $context['transfer'];

        return match ($this->transfers->consultStatus($id, (int) ($context['check'] ?? 1))) {
            'join' => (new CxmlBuilder)->dialQueueConference($this->transfers->roomName($id))->toResponse(),
            'wait' => (new CxmlBuilder)->pause(1)->redirect($this->transfers->nextConsultUrl($context))->toResponse(),
            default => (new CxmlBuilder)->say('The transfer could not be completed. Goodbye.')->hangup()->toResponse(),
        };
    }

    public function caller(Request $request, CallTransferService $blind, CallRecordingDecisionService $recording): Response
    {
        $context = $this->context($request, 'caller');

        if ($context === null) {
            return response(CxmlBuilder::simpleHangup(), 200, ['Content-Type' => 'application/xml']);
        }

        $id = (string) $context['transfer'];
        $organizationId = (int) $context['organization_id'];

        if (! $this->transfers->callerArrived($id)) {
            // The target left: ring it as a blind transfer.
            Log::info('AttendedTransferController: target gone, ringing it as a blind transfer', ['transfer' => $id]);

            return (new CxmlBuilder)
                ->redirect($blind->transferUrl($organizationId, (string) $context['from'], (string) $context['to']))
                ->toResponse();
        }

        $decision = $recording->resolve($organizationId, (string) ($context['category'] ?? 'inbound'));

        return (new CxmlBuilder)
            ->dialQueueConference(
                $this->transfers->roomName($id),
                record: $decision->record !== null,
                recordingStatusCallback: $decision->recordingStatusCallback,
            )
            ->toResponse();
    }

    /** @return array<string, mixed>|null */
    private function context(Request $request, string $party): ?array
    {
        $context = $this->transfers->verifiedContext((string) $request->query('sd', ''), (string) $request->query('sig', ''));

        if ($context === null || ($context['party'] ?? null) !== $party || ! isset($context['transfer'], $context['organization_id'])) {
            Log::warning('AttendedTransferController: invalid or expired signature');

            return null;
        }

        return $context;
    }
}
