<?php

declare(strict_types=1);

namespace App\Http\Controllers\Voice;

use App\Http\Controllers\Controller;
use App\Http\Requests\Voice\QueueCallbackRequest;
use App\Models\CallQueue;
use App\Models\QueueCall;
use App\Scopes\OrganizationScope;
use App\Services\CallQueue\AcdWorkerClient;
use App\Services\CallQueue\QueueCallLifecycleService;
use App\Services\CallQueue\QueueDialOfferService;
use App\Services\CxmlBuilder\CxmlBuilder;
use App\Services\VoiceRouting\Strategies\QueueRoutingStrategy;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Dial callback: Cloudonix reports the result of the agent <Dial>.
 *
 * No media (any status) → the agent did not take the call: release the agent
 * and re-offer, or put the caller back on hold.
 * Media → the bridge ended; call finalization is driven by the CDR webhook,
 * so we only hang up here.
 */
class QueueDialCallbackController extends Controller
{
    public function handle(QueueCallbackRequest $request): Response
    {
        $context = $request->queueContext();

        if ($context === null) {
            return response(CxmlBuilder::simpleHangup(), 200, ['Content-Type' => 'application/xml']);
        }

        $callStatus = (string) $request->input('CallStatus', 'completed');

        // The dial result is the authoritative bridge outcome, used by the CDR
        // finalization to distinguish a real agent bridge from a spurious
        // teardown 'answer' session update.
        Log::info('QueueDialCallbackController: dial result', [
            'session_token' => $request->input('Session') ?? $request->input('token'),
            'call_queue_id' => $context['call_queue_id'],
            'call_id' => $context['call_id'],
            'call_status' => $callStatus,
        ]);

        // The queue must belong to the authenticated org before any state is touched.
        $callQueue = CallQueue::withoutGlobalScope(OrganizationScope::class)
            ->where('id', $context['call_queue_id'])
            ->where('organization_id', $context['organization_id'])
            ->first();

        if (! $callQueue) {
            return response(CxmlBuilder::simpleHangup(), 200, ['Content-Type' => 'application/xml']);
        }

        // A dial of an earlier wait (the call re-entered the queue since) says nothing about this one.
        // Hold, never hang up: the poll loop re-serves the pending offer.
        if ($context['wait'] !== null && $this->isSuperseded($callQueue, $context['call_id'], $context['wait'])) {
            Log::info('QueueDialCallbackController: ignoring the dial result of an earlier wait', [
                'call_queue_id' => $callQueue->id,
                'call_id' => $context['call_id'],
            ]);

            return app(QueueRoutingStrategy::class)->holdResponse($request, $callQueue, $context['call_id']);
        }

        $lifecycle = app(QueueCallLifecycleService::class);

        // Only media proves a bridge: not answered_at (claimed from session updates, possibly
        // early) and not the status (a ring_all callback can report a LOSING leg's failure
        // after another agent talked; re-offering then would loop).
        if ((int) $request->input('DialMediaDuration') > 0) {
            $lifecycle->recordDialResult($context['call_id'], 'completed');

            return response(CxmlBuilder::simpleHangup(), 200, ['Content-Type' => 'application/xml']);
        }

        Log::info('QueueDialCallbackController: Agent dial failed, offering to next agent immediately', [
            'call_queue_id' => $callQueue->id,
            'call_id' => $context['call_id'],
            'call_status' => $callStatus,
        ]);

        // Order matters: reverting an early bridge claim also drops the recorded dial result.
        $lifecycle->handleDialFailed($callQueue, $context['call_id']);
        $lifecycle->recordDialResult($context['call_id'], 'failed');

        // Re-offer immediately: another agent may be available and the
        // caller should not wait out the hold cycle for the next offer.
        $queueCall = QueueCall::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $callQueue->organization_id)
            ->where('call_queue_id', $callQueue->id)
            ->where('call_id', $context['call_id'])
            ->whereNull('disposition')
            ->first();

        // Already finalized (e.g. the CDR came first): there is no caller to hold.
        if (! $queueCall) {
            return response(CxmlBuilder::simpleHangup(), 200, ['Content-Type' => 'application/xml']);
        }

        $dialOffer = app(QueueDialOfferService::class);
        $result = app(AcdWorkerClient::class)->poll(
            $callQueue->organization_id,
            $callQueue->id,
            $queueCall->call_id,
            $dialOffer->roster($callQueue),
            $callQueue->strategy->value,
            $callQueue->max_wait_seconds
        );

        if (($result['action'] ?? 'wait') === 'dial') {
            $dialResponse = $dialOffer->buildDialResponse($request, $callQueue, $queueCall, $result['agents'] ?? []);

            if ($dialResponse !== null) {
                return $dialResponse;
            }
        }

        return app(QueueRoutingStrategy::class)->holdResponse($request, $callQueue, $context['call_id'], null, $context['moh_idx']);
    }

    private function isSuperseded(CallQueue $callQueue, string $callId, int $wait): bool
    {
        $enteredAt = QueueCall::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $callQueue->organization_id)
            ->where('call_queue_id', $callQueue->id)
            ->where('call_id', $callId)
            ->first()?->entered_at;

        return $enteredAt !== null && $enteredAt->getTimestamp() !== $wait;
    }
}
