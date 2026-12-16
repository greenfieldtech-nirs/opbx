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

        // Ahead of every limit (T-019): a replay must not be refused by, or counted against, a limit.
        $placeNew = fn (): CallOrigination => $this->placeNew($key, $classifiedOrigin, $classifiedDestination);

        return $idempotencyKey === null
            ? [$placeNew(), false]
            : $this->idempotency->replayOrPlace($key, $idempotencyKey, $classifiedOrigin, $classifiedDestination, $placeNew);
    }

    /**
     * Every refusal that does not depend on an extension is decided before the extensions are looked up, so
     * "unknown_extension" is the same answer for either leg, and a refused or replayed request reveals nothing about them.
     */
    private function placeNew(ApiKey $key, ClassifiedValue $origin, ClassifiedValue $destination): CallOrigination
    {
        // Before the row exists: a refusal here must leave nothing behind.
        $this->requireVoiceConfigured($key->organization_id);
        if ($origin->kind !== OriginationValueKind::EXTENSION) {
            $this->requirePlaceableOutsideOrigin($key->organization_id, $origin);
        }

        // Lock order is fixed: idempotency (held by the caller), then limits (taken inside admit).
        $call = $this->limiter->admit($key->organization_id, function () use ($key, $origin, $destination): CallOrigination {
            // Both lookups run before either leg is decided, so the answer and the cost do not say which leg failed.
            $originExtension = $this->extensionFor($key, $origin);
            $destinationExtension = $this->extensionFor($key, $destination);
            $originUsable = $origin->kind !== OriginationValueKind::EXTENSION
                || ($originExtension !== null && $this->canOriginate($originExtension));
            $destinationUsable = $destination->kind !== OriginationValueKind::EXTENSION
                || ($destinationExtension !== null && $this->canBeDialed($key, $destinationExtension));
            if (! $originUsable || ! $destinationUsable) {
                throw CallOriginationException::unknownExtension();
            }

            // The extension's own numbers, not the request strings: the lookup collation is not byte-exact (SR-22).
            $call = new CallOrigination([
                'organization_id' => $key->organization_id,
                'api_key_id' => $key->id,
                'origin_type' => $originExtension !== null ? CallOriginationPartyType::EXTENSION : CallOriginationPartyType::EXTERNAL,
                'destination_type' => $this->destinationType($destination),
                'origin' => $originExtension?->extension_number ?? $origin->number,
                'destination' => $destinationExtension?->extension_number ?? $destination->number,
                'call_cap_seconds' => OriginationConfig::atLeastOne($originExtension !== null ? 'max_call_seconds' : 'max_external_call_seconds'),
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
     * The POST's early answer; the job decides again with its own lookup before the origin is rung.
     * An own DID is not a placeable origin: refused like "no rule".
     */
    private function requirePlaceableOutsideOrigin(int $organizationId, ClassifiedValue $origin): void
    {
        if ($origin->kind !== OriginationValueKind::EXTERNAL) {
            throw CallOriginationException::originNotAllowed();
        }

        match ($this->outsideLegs->evaluateOrigin($organizationId, $origin->number)->refusal) {
            null => null,
            CallOriginationOutcome::ORIGIN_BLOCKED => throw CallOriginationException::originBlocked(),
            CallOriginationOutcome::OUTBOUND_ROUTE_MISCONFIGURED => throw CallOriginationException::outboundRouteMisconfigured('origin'),
            default => throw CallOriginationException::originNotAllowed(),
        };
    }

    /**
     * An own active DID needs no whitelist rule: the connect step routes it like an inbound call to that DID.
     * An external destination gets no whitelist or blacklist check at the POST: the job decides it (ADR-0005 decision 1).
     */
    private function destinationType(ClassifiedValue $destination): CallOriginationPartyType
    {
        return match ($destination->kind) {
            OriginationValueKind::EXTENSION => CallOriginationPartyType::EXTENSION,
            OriginationValueKind::OWN_DID => CallOriginationPartyType::OWN_DID,
            OriginationValueKind::EXTERNAL => CallOriginationPartyType::EXTERNAL,
            OriginationValueKind::INVALID => throw CallOriginationException::invalidNumber('destination'),
        };
    }

    /** Scoped to the organization: another organization's extension is as absent as one that exists nowhere. Null for a phone number. */
    private function extensionFor(ApiKey $key, ClassifiedValue $value): ?Extension
    {
        return $value->kind === OriginationValueKind::EXTENSION
            ? $this->authorization->extensionNumbered($key->organization_id, $value->number)
            : null;
    }

    private function canOriginate(Extension $extension): bool
    {
        return $this->authorization->originExtensionIsActive($extension) && $this->authorization->originExtensionTypeCanCall($extension);
    }

    /** Active, and if it dials outward, the key needs the external grant (owner decision, T-013 F-1). */
    private function canBeDialed(ApiKey $key, Extension $extension): bool
    {
        return $extension->isActive()
            && (! $this->authorization->destinationDialsOutward($extension) || $this->authorization->hasExternalGrant($key));
    }

    /** Missing credentials are a configuration refusal at the POST, not a job outcome. */
    private function requireVoiceConfigured(int $organizationId): void
    {
        if (! $this->authorization->voiceIsConfigured(CloudonixSettings::forOrganization($organizationId))) {
            throw CallOriginationException::voiceNotConfigured();
        }
    }
}
