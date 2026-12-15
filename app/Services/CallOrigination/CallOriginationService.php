<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationPartyType;
use App\Enums\CallOriginationStatus;
use App\Enums\OriginationValueKind;
use App\Jobs\PlaceCallOrigination;
use App\Models\ApiKey;
use App\Models\CallOrigination;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Admits a call origination as a queued row and hands it to the PlaceCallOrigination job (ADR-0005). */
class CallOriginationService
{
    public function __construct(
        private readonly CallOriginationTransitions $transitions,
        private readonly OriginationClassifier $classifier,
        private readonly OriginationIdempotency $idempotency,
        private readonly OriginationLimiter $limiter,
        private readonly OriginationAuthorization $authorization,
        private readonly OutsideLegPolicy $outsideLegs,
    ) {}

    /**
     * @return array{0: CallOrigination, 1: bool} the call and whether it is an idempotent replay
     *
     * @throws CallOriginationException
     */
    public function originate(ApiKey $key, string $origin, string $destination, ?string $idempotencyKey = null): array
    {
        $organizationId = $key->organization_id;
        $classifiedOrigin = $this->classify($organizationId, $origin, 'origin');
        $classifiedDestination = $this->classify($organizationId, $destination, 'destination');
        if ($classifiedOrigin->isPhoneNumber()) {
            $this->requireExternalGrant($key);
        }

        if ($classifiedOrigin->number === $classifiedDestination->number) {
            throw CallOriginationException::sameOriginAndDestination();
        }

        [$originNumber, $originType, $capSeconds] = $this->originLeg($organizationId, $classifiedOrigin);
        [$destinationNumber, $destinationType] = $this->destinationLeg($key, $classifiedDestination);

        // shortcut: only M3 (external origin to an extension) is served; M4 and an own-DID destination refuse until T-017 adds the connect branch.
        if ($originType !== CallOriginationPartyType::EXTENSION && $destinationType !== CallOriginationPartyType::EXTENSION) {
            throw CallOriginationException::originNotAllowed();
        }

        // Ahead of every limit (T-019): a replay must not be refused by, or counted against, a limit.
        $placeNew = fn (): CallOrigination => $this->placeNew($key, $originNumber, $originType, $capSeconds, $destinationNumber, $destinationType);

        return $idempotencyKey === null
            ? [$placeNew(), false]
            : $this->idempotency->replayOrPlace($key, $idempotencyKey, $classifiedOrigin, $classifiedDestination, $placeNew);
    }

    private function placeNew(
        ApiKey $key,
        string $originNumber,
        CallOriginationPartyType $originType,
        int $capSeconds,
        string $destinationNumber,
        CallOriginationPartyType $destinationType,
    ): CallOrigination {
        // Before the row exists: a refusal here must leave nothing behind.
        $this->requireVoiceConfigured($key->organization_id);

        // Lock order is fixed: idempotency (held by the caller), then limits (taken inside admit).
        // The extension's own numbers, not the request strings: the lookup collation is not byte-exact (SR-22).
        $call = $this->limiter->admit($key->organization_id, function () use ($key, $originNumber, $originType, $capSeconds, $destinationNumber, $destinationType): CallOrigination {
            $call = new CallOrigination([
                'organization_id' => $key->organization_id,
                'api_key_id' => $key->id,
                'origin_type' => $originType,
                'destination_type' => $destinationType,
                'origin' => $originNumber,
                'destination' => $destinationNumber,
                'call_cap_seconds' => $capSeconds,
            ]);
            // Not fillable (only the state machine moves it), so set explicitly rather than rely on the column default.
            $call->status = CallOriginationStatus::QUEUED;
            $call->save();

            return $call;
        });

        // After the limits lock is released. The row is already committed (save() autocommits); afterCommit only
        // guards against a future enclosing transaction.
        return $this->dispatch($call);
    }

    /**
     * A failed push expires the row so the caller can retry (503). If a worker already claimed it, the call is
     * in flight: answer with its current state instead (expire() only touches a queued row).
     * originate() must not run inside a DB transaction: afterCommit would then defer the push past this try.
     */
    private function dispatch(CallOrigination $call): CallOrigination
    {
        try {
            PlaceCallOrigination::dispatch($call->id)->afterCommit();
        } catch (Throwable $e) {
            Log::warning('CallOriginationService: dispatch failed', [
                'organization_id' => $call->organization_id,
                'call_origination_id' => $call->id,
                'exception' => $e::class,
            ]);

            return $this->expireAfterFailedDispatch($call);
        }

        return $call;
    }

    /** @throws CallOriginationException service_busy when the row was expired, so the caller may retry */
    private function expireAfterFailedDispatch(CallOrigination $call): CallOrigination
    {
        try {
            $expired = $this->transitions->expire($call->id);
            if (! $expired) {
                $call->refresh();
            }
        } catch (Throwable $e) {
            // Unknown whether a job exists: answer 202 so the idempotency record is stored and a retry cannot place a second call.
            Log::warning('CallOriginationService: expire or refresh after a failed dispatch failed', [
                'organization_id' => $call->organization_id,
                'call_origination_id' => $call->id,
                'exception' => $e::class,
            ]);

            return $call;
        }

        return $expired ? throw CallOriginationException::serviceBusy() : $call;
    }

    private function requireExternalGrant(ApiKey $key): void
    {
        if (! $this->authorization->hasExternalGrant($key)) {
            throw CallOriginationException::externalOriginNotPermitted();
        }
    }

    private function classify(int $organizationId, string $value, string $field): ClassifiedValue
    {
        $classified = $this->classifier->classify($value, $organizationId);

        return $classified->kind === OriginationValueKind::INVALID
            ? throw CallOriginationException::invalidNumber($field)
            : $classified;
    }

    /**
     * Checks the origin and returns the number to store, its party type and the call's time cap.
     * An own DID is not a placeable origin: refused like "no rule".
     *
     * @return array{0: string, 1: CallOriginationPartyType, 2: int}
     */
    private function originLeg(int $organizationId, ClassifiedValue $origin): array
    {
        return match ($origin->kind) {
            OriginationValueKind::EXTENSION => [
                $this->originExtension($organizationId, $origin)->extension_number,
                CallOriginationPartyType::EXTENSION,
                OriginationConfig::atLeastOne('max_call_seconds'),
            ],
            OriginationValueKind::EXTERNAL => [
                $this->externalOrigin($organizationId, $origin),
                CallOriginationPartyType::EXTERNAL,
                OriginationConfig::atLeastOne('max_external_call_seconds'),
            ],
            default => throw CallOriginationException::originNotAllowed(),
        };
    }

    /** The POST's early answer; the job decides again with its own lookup before the origin is rung. */
    private function externalOrigin(int $organizationId, ClassifiedValue $origin): string
    {
        $refusal = $this->outsideLegs->evaluateOrigin($organizationId, $origin->number)->refusal;

        return match ($refusal) {
            null => $origin->number,
            CallOriginationOutcome::ORIGIN_BLOCKED => throw CallOriginationException::originBlocked(),
            CallOriginationOutcome::OUTBOUND_ROUTE_MISCONFIGURED => throw CallOriginationException::outboundRouteMisconfigured('origin'),
            default => throw CallOriginationException::originNotAllowed(),
        };
    }

    private function originExtension(int $organizationId, ClassifiedValue $origin): Extension
    {
        $extension = $this->extensionOf($organizationId, $origin, 'origin');

        return match (true) {
            ! $this->authorization->originExtensionIsActive($extension) => throw CallOriginationException::extensionInactive('origin'),
            ! $this->authorization->originExtensionTypeCanCall($extension) => throw CallOriginationException::extensionTypeCannotOriginate('origin'),
            default => $extension,
        };
    }

    /**
     * Checks the destination and returns the number to store and its party type.
     * An own active DID needs no whitelist rule: the connect step routes it like an inbound call to that DID.
     *
     * @return array{0: string, 1: CallOriginationPartyType}
     */
    private function destinationLeg(ApiKey $key, ClassifiedValue $destination): array
    {
        return match ($destination->kind) {
            OriginationValueKind::EXTENSION => [$this->destinationExtension($key, $destination)->extension_number, CallOriginationPartyType::EXTENSION],
            // No whitelist or blacklist check at the POST: the job decides it (ADR-0005 decision 1).
            OriginationValueKind::EXTERNAL => [$destination->number, CallOriginationPartyType::EXTERNAL],
            OriginationValueKind::OWN_DID => [$destination->number, CallOriginationPartyType::OWN_DID],
            OriginationValueKind::INVALID => throw CallOriginationException::invalidNumber('destination'),
        };
    }

    private function destinationExtension(ApiKey $key, ClassifiedValue $destination): Extension
    {
        $extension = $this->extensionOf($key->organization_id, $destination, 'destination');

        if (! $extension->isActive()) {
            throw CallOriginationException::extensionInactive('destination');
        }

        // These types dial outward by configuration, so they carry the external grant too (owner decision, T-013 F-1).
        if ($this->authorization->destinationDialsOutward($extension)) {
            $this->requireExternalGrant($key);
        }

        return $extension;
    }

    /** Scoped to the organization: another organization's extension answers exactly like one that exists nowhere. */
    private function extensionOf(int $organizationId, ClassifiedValue $value, string $field): Extension
    {
        return $this->authorization->extensionNumbered($organizationId, $value->number) ?? throw CallOriginationException::unknownExtension($field);
    }

    /** Missing credentials are a configuration refusal at the POST, not a job outcome. */
    private function requireVoiceConfigured(int $organizationId): void
    {
        if (! $this->authorization->voiceIsConfigured(CloudonixSettings::forOrganization($organizationId))) {
            throw CallOriginationException::voiceNotConfigured();
        }
    }
}
