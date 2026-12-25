<?php

declare(strict_types=1);

namespace App\Http\Controllers\Voice;

use App\Http\Controllers\Controller;
use App\Scopes\OrganizationScope;
use App\Services\CxmlBuilder\CxmlBuilder;
use App\Services\VoiceRouting\CallTransferService;
use App\Services\VoiceRouting\VoiceRoutingManager;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Fetched (signed URL, no Bearer auth) by the session a blind transfer moved: routes the transfer
 * destination as a call dialled by the transferring extension, so extension routing, the outbound
 * whitelist and the organization's caller ID rules apply. result() is the signed action of that
 * destination's Dial.
 */
final class CallTransferController extends Controller
{
    public function __invoke(Request $request, CallTransferService $transfers, VoiceRoutingManager $manager): Response
    {
        $context = $transfers->verifiedContext((string) $request->query('sd', ''), (string) $request->query('sig', ''));

        if ($context === null) {
            Log::warning('CallTransferController: invalid or expired signature');

            return $this->cxml(CxmlBuilder::simpleHangup());
        }

        $request->merge([
            '_organization_id' => (int) $context['organization_id'],
            'Direction' => 'subscriber',
            'From' => (string) $context['from'],
            'To' => (string) $context['to'],
        ]);

        $request->attributes->set(VoiceRoutingManager::SKIP_CATEGORY_MEMORY_ATTRIBUTE, true);

        $response = OrganizationScope::bypass(fn () => $manager->handleInbound($request));

        return $response->setContent($transfers->withReturnOnNoAnswer(
            (string) $response->getContent(),
            (int) $context['organization_id'],
            (string) $context['from'],
        ));
    }

    public function result(Request $request, CallTransferService $transfers): Response
    {
        $context = $transfers->verifiedResultContext((string) $request->query('sd', ''), (string) $request->query('sig', ''));

        if ($context === null) {
            Log::warning('CallTransferController: invalid or expired dial result signature');

            return $this->cxml(CxmlBuilder::simpleHangup());
        }

        // The same parameters the ring group and queue dial actions read.
        $mediaSeconds = $request->input('DialMediaDuration');

        return $this->cxml($transfers->dialResult(
            $context,
            (string) ($request->input('DialCallStatus') ?? $request->input('CallStatus')),
            $mediaSeconds === null ? null : (int) $mediaSeconds,
            $request->input('Session') ?: $request->input('CallSid'),
        ));
    }

    private function cxml(string $body): Response
    {
        return response($body, 200, ['Content-Type' => 'application/xml']);
    }
}
