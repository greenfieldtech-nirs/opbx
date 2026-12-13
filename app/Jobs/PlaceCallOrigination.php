<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationPartyType;
use App\Enums\OriginationValueKind;
use App\Models\CallOrigination;
use App\Models\CloudonixSettings;
use App\Scopes\OrganizationScope;
use App\Services\CallOrigination\CallOriginationTransitions;
use App\Services\CallOrigination\OriginationAuthorization;
use App\Services\CallOrigination\OriginationClassifier;
use App\Services\CallOrigination\OriginationConfig;
use App\Services\CallOrigination\OriginLegRequest;
use App\Services\CallOrigination\OutsideLegPolicy;
use App\Services\CloudonixClient\ApplicationCallResult;
use App\Services\CloudonixClient\CloudonixCallsClient;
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

    public int $tries = 1;

    public int $timeout = 15;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $callOriginationId)
    {
        $this->onConnection(self::CONNECTION)->onQueue(self::QUEUE);
    }

    public function handle(
        CallOriginationTransitions $transitions,
        OriginationAuthorization $authorization,
        OriginationClassifier $classifier,
        OutsideLegPolicy $policy,
        OriginLegRequest $originLegRequest,
    ): void {
        $call = CallOrigination::withoutGlobalScope(OrganizationScope::class)->find($this->callOriginationId);

        if ($call === null) {
            Log::warning('PlaceCallOrigination: row not found', ['call_origination_id' => $this->callOriginationId]);

            return;
        }

        // The only gate to the provider. An exception here fails the job, and failed() expires the still-queued row.
        if (! $transitions->claim($call->id, now()->subSeconds(config('call_origination.max_queue_seconds')))) {
            $transitions->expire($call->id);

            return;
        }

        $prepared = $this->prepare($call, $authorization, $classifier, $policy, $originLegRequest);

        if ($prepared instanceof CallOriginationOutcome) {
            // If this write throws, the row stays placing and holds its limit slot: the same fail-closed end as an unknown outcome (ADR-0005 decision 4).
            $transitions->fail($call->id, $prepared);
            Log::info('PlaceCallOrigination: not placed', ['call_origination_id' => $call->id, 'outcome' => $prepared->value]);

            return;
        }

        [$client, $payload] = $prepared;
        $this->record($transitions, $call, $this->place($client, $payload, $call->id));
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
        OriginationAuthorization $authorization,
        OriginationClassifier $classifier,
        OutsideLegPolicy $policy,
        OriginLegRequest $originLegRequest,
    ): CallOriginationOutcome|array {
        try {
            return $this->refusal($call, $authorization, $classifier, $policy) ?? [
                new CloudonixCallsClient(CloudonixSettings::forOrganization($call->organization_id)),
                $originLegRequest->payload($call),
            ];
        } catch (Throwable $e) {
            Log::error('PlaceCallOrigination: failed before the provider call', ['call_origination_id' => $call->id, 'exception' => $e::class]);

            return CallOriginationOutcome::INTERNAL_ERROR;
        }
    }

    private function refusal(
        CallOrigination $call,
        OriginationAuthorization $authorization,
        OriginationClassifier $classifier,
        OutsideLegPolicy $policy,
    ): ?CallOriginationOutcome {
        if (! $authorization->allows($call)) {
            return CallOriginationOutcome::CANCELLED;
        }

        // shortcut: outside origins are refused until T-016 adds evaluateOrigin (SR-06).
        if ($call->origin_type !== CallOriginationPartyType::EXTENSION) {
            return CallOriginationOutcome::ORIGIN_NOT_ALLOWED;
        }

        return $this->destinationIsExternal($call, $classifier)
            ? $policy->evaluateDestination($call->organization_id, $call->destination)->refusal
            : null;
    }

    /** An own DID needs no rule, unless it was removed or deactivated since the POST (F-5): the POST's classifier decides. */
    private function destinationIsExternal(CallOrigination $call, OriginationClassifier $classifier): bool
    {
        return match ($call->destination_type) {
            CallOriginationPartyType::EXTERNAL => true,
            CallOriginationPartyType::OWN_DID => $classifier->classify($call->destination, $call->organization_id)->kind !== OriginationValueKind::OWN_DID,
            CallOriginationPartyType::EXTENSION => false,
        };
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

    private function record(CallOriginationTransitions $transitions, CallOrigination $call, ApplicationCallResult $result): void
    {
        match ($result->outcome) {
            ApplicationCallResult::ACCEPTED => $this->accepted($transitions, $call, $result),
            ApplicationCallResult::REFUSED => $this->refused($transitions, $call),
            default => Log::warning('PlaceCallOrigination: provider outcome unknown, row stays placing', ['call_origination_id' => $call->id]),
        };
    }

    private function accepted(CallOriginationTransitions $transitions, CallOrigination $call, ApplicationCallResult $result): void
    {
        $transitions->markOriginRinging($call->id);
        $transitions->acceptsSessionToken($call, $result->token);
    }

    private function refused(CallOriginationTransitions $transitions, CallOrigination $call): void
    {
        // false: a callback moved the row first, which is not an error.
        $transitions->fail($call->id, CallOriginationOutcome::PROVIDER_ERROR);
        Log::warning('PlaceCallOrigination: provider refused the origin leg', ['call_origination_id' => $call->id]);
    }
}
