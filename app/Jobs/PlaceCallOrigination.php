<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\CallOriginationOutcome;
use App\Models\CallOrigination;
use App\Models\CloudonixSettings;
use App\Scopes\OrganizationScope;
use App\Services\CallOrigination\CallOriginationTransitions;
use App\Services\CallOrigination\OriginationConfig;
use App\Services\CallOrigination\OriginLegRequest;
use App\Services\CallOrigination\OutsideLegPolicy;
use App\Services\CloudonixClient\ApplicationCallResult;
use App\Services\CloudonixClient\CloudonixCallsClient;
use App\Support\PhoneNumberMask;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Places the origin leg of a queued call origination (ADR-0005 decision 2).
 * The payload is the row id only (SR-12, SR-27): every number is read from the row at run time,
 * and no log line or exception message carries one.
 */
class PlaceCallOrigination implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const QUEUE = 'call-origination';

    /** Pinned: the app's QUEUE_CONNECTION (database, or sync) must never run this inline or strand it (TH-33). */
    private const CONNECTION = 'redis';

    private const ORIGIN_RINGING = 'origin_ringing';

    private const ALREADY_CLAIMED = 'already_claimed';

    private const UNKNOWN = 'unknown';

    /** Placement lines logged at warning: the run needs a look. Every other outcome is info. */
    private const WARNING_OUTCOMES = ['provider_error', 'internal_error', self::UNKNOWN];

    public int $tries = 1;

    public int $timeout = 15;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $callOriginationId)
    {
        $this->onConnection(self::CONNECTION)->onQueue(self::QUEUE);
    }

    public function handle(
        CallOriginationTransitions $transitions,
        OutsideLegPolicy $policy,
        OriginLegRequest $originLegRequest,
    ): void {
        $startedAt = hrtime(true);
        $call = CallOrigination::withoutGlobalScope(OrganizationScope::class)->find($this->callOriginationId);

        if ($call === null) {
            Log::warning('PlaceCallOrigination: row not found', ['call_origination_id' => $this->callOriginationId]);

            return;
        }

        $claimAttemptAt = now();
        $outcome = $this->run($call, $transitions, $policy, $originLegRequest);

        // The one line per run that the fraud alert counts: numbers masked, never a full number (SR-12, SR-20).
        CallOrigination::logSafely(in_array($outcome, self::WARNING_OUTCOMES, true) ? 'warning' : 'info', 'call_origination.placement', [
            'organization_id' => $call->organization_id,
            'call_origination_id' => $call->id,
            'matrix_row' => $call->matrixRow(),
            'outcome' => $outcome,
            'queue_wait_ms' => max(0, (int) $call->created_at->diffInMilliseconds($claimAttemptAt)),
            'duration_ms' => (int) ((hrtime(true) - $startedAt) / 1_000_000),
            'origin' => PhoneNumberMask::mask($call->origin),
            'destination' => PhoneNumberMask::mask($call->destination),
        ]);
    }

    /** @return string how this run ended: a CallOriginationOutcome value or one of this job's own outcomes */
    private function run(
        CallOrigination $call,
        CallOriginationTransitions $transitions,
        OutsideLegPolicy $policy,
        OriginLegRequest $originLegRequest,
    ): string {
        // The only gate to the provider. An exception here fails the job, and failed() expires the still-queued row.
        if (! $transitions->claim($call->id, now()->subSeconds(OriginationConfig::maxQueueSeconds()))) {
            return $transitions->expire($call->id) ? CallOriginationOutcome::EXPIRED->value : self::ALREADY_CLAIMED;
        }

        $prepared = $this->prepare($call, $policy, $originLegRequest);

        if ($prepared instanceof CallOriginationOutcome) {
            // If this write throws, the row stays placing until a later update ends it: the same fail-closed end as an unknown outcome (ADR-0005 decision 4).
            $transitions->fail($call->id, $prepared);

            return $prepared->value;
        }

        [$client, $payload] = $prepared;

        return $this->record($transitions, $call, $this->place($client, $payload, $call->id));
    }

    /** A queued row that never ran ends as expired; a placing row is left, the call may exist. */
    public function failed(Throwable $e): void
    {
        Log::warning('PlaceCallOrigination: job failed', ['call_origination_id' => $this->callOriginationId, 'exception' => $e::class]);
        app(CallOriginationTransitions::class)->expire($this->callOriginationId);
    }

    /**
     * Everything before the provider call: the refusal, or the client and payload to place.
     * An unexpected fault is an OPBX defect: logged at error with the class and id only (the message can hold SQL bindings with the number, F-4).
     *
     * @return CallOriginationOutcome|array{0: CloudonixCallsClient, 1: array<string, mixed>}
     */
    private function prepare(
        CallOrigination $call,
        OutsideLegPolicy $policy,
        OriginLegRequest $originLegRequest,
    ): CallOriginationOutcome|array {
        try {
            // The shared authority and destination re-check first, then the origin (ADR-0005 decision 2 order).
            $refusal = $policy->recheck($call);
            $origin = $refusal === null ? $policy->originDecision($call) : null;

            return $refusal ?? $origin?->refusal ?? [
                new CloudonixCallsClient(CloudonixSettings::forOrganization($call->organization_id)),
                $originLegRequest->payload($call, $origin?->rule),
            ];
        } catch (Throwable $e) {
            Log::error('PlaceCallOrigination: failed before the provider call', ['call_origination_id' => $call->id, 'exception' => $e::class]);

            return CallOriginationOutcome::INTERNAL_ERROR;
        }
    }

    /** Any failure of the provider call leaves the outcome unknown: the call may have been placed. */
    private function place(CloudonixCallsClient $client, array $payload, int $id): ApplicationCallResult
    {
        try {
            return $client->placeApplicationCall($payload, OriginationConfig::providerTimeoutSeconds());
        } catch (Throwable $e) {
            Log::warning('PlaceCallOrigination: provider call failed, outcome unknown', ['call_origination_id' => $id, 'exception' => $e::class]);

            return ApplicationCallResult::unknown();
        }
    }

    /** An unknown outcome leaves the row placing: the call may exist. */
    private function record(CallOriginationTransitions $transitions, CallOrigination $call, ApplicationCallResult $result): string
    {
        // The writes return false when a callback moved the row first, which is not an error.
        return match ($result->outcome) {
            ApplicationCallResult::ACCEPTED => $this->accepted($transitions, $call, $result),
            ApplicationCallResult::REFUSED => $this->refused($transitions, $call),
            default => self::UNKNOWN,
        };
    }

    private function accepted(CallOriginationTransitions $transitions, CallOrigination $call, ApplicationCallResult $result): string
    {
        $transitions->acceptOrigin($call->id, $result->token);

        return self::ORIGIN_RINGING;
    }

    private function refused(CallOriginationTransitions $transitions, CallOrigination $call): string
    {
        $transitions->fail($call->id, CallOriginationOutcome::PROVIDER_ERROR);

        return CallOriginationOutcome::PROVIDER_ERROR->value;
    }
}
