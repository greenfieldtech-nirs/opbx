<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Enums\CallOriginationPartyType;
use App\Enums\ExtensionType;
use App\Enums\GrantableResource;
use App\Enums\OriginationValueKind;
use App\Models\ApiKey;
use App\Models\CallOrigination;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Services\CloudonixClient\ApplicationCallResult;
use App\Services\CloudonixClient\CloudonixCallsClient;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/** Places the origin leg of a call origination and records what the provider answered (ADR-0001, ADR-0003). */
class CallOriginationService
{
    private const MAX_PROVIDER_TIMEOUT_SECONDS = 5;

    private const OUTWARD_DESTINATION_TYPES = [ExtensionType::FORWARD, ExtensionType::CUSTOM_LOGIC];

    public function __construct(
        private readonly OriginationUrlSigner $signer,
        private readonly CallOriginationTransitions $transitions,
        private readonly OriginationClassifier $classifier,
        private readonly OriginationIdempotency $idempotency,
        private readonly OutsideLegPolicy $outsideLegPolicy,
        private readonly OriginationLimiter $limiter,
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

        $originExtension = $this->originExtension($organizationId, $classifiedOrigin);
        [$destinationNumber, $destinationType] = $this->destinationLeg($key, $classifiedDestination);

        // Ahead of every limit (T-019): a replay must not be refused by, or counted against, a limit.
        $placeNew = fn (): CallOrigination => $this->placeNew($key, $originExtension, $destinationNumber, $destinationType);

        return $idempotencyKey === null
            ? [$placeNew(), false]
            : $this->idempotency->replayOrPlace($key, $idempotencyKey, $classifiedOrigin, $classifiedDestination, $placeNew);
    }

    private function placeNew(ApiKey $key, Extension $originExtension, string $destinationNumber, CallOriginationPartyType $destinationType): CallOrigination
    {
        // Before the row exists: a refusal here must leave nothing behind.
        $client = $this->clientFor($key->organization_id);

        // Lock order is fixed: idempotency (held by the caller), then limits (taken inside admit).
        // The extension's own numbers, not the request strings: the lookup collation is not byte-exact (SR-22).
        $call = $this->limiter->admit($key->organization_id, [
            'organization_id' => $key->organization_id,
            'api_key_id' => $key->id,
            'origin_type' => CallOriginationPartyType::EXTENSION,
            'destination_type' => $destinationType,
            'origin' => $originExtension->extension_number,
            'destination' => $destinationNumber,
            'call_cap_seconds' => $this->atLeastOne(config('call_origination.max_call_seconds')),
        ]);

        $result = $this->place($client, $call);

        return match ($result->outcome) {
            ApplicationCallResult::ACCEPTED => $this->accepted($call, $result),
            ApplicationCallResult::REFUSED => $this->refused($call),
            default => throw CallOriginationException::providerTimeout($call->uuid),
        };
    }

    private function accepted(CallOrigination $call, ApplicationCallResult $result): CallOrigination
    {
        $this->transitions->markOriginRinging($call->id);
        $this->transitions->acceptsSessionToken($call, $result->token);

        return $call->refresh();
    }

    private function refused(CallOrigination $call): never
    {
        if (! $this->transitions->markFailed($call->id)) {
            Log::warning('CallOriginationService: refused row was no longer placing', ['call_origination_id' => $call->id]);
        }

        throw CallOriginationException::providerUnavailable();
    }

    /** Any failure of the provider call leaves the outcome unknown: the call may have been placed. */
    private function place(CloudonixCallsClient $client, CallOrigination $call): ApplicationCallResult
    {
        try {
            return $client->placeApplicationCall([
                'destination' => $call->origin,
                'caller-id' => $call->destination,
                'timeout' => $this->atLeastOne(config('call_origination.ring_timeout')),
                'timeLimit' => $call->call_cap_seconds,
                'execute' => 'connected',
                'url' => $this->signer->connectUrl($call),
                'callback' => $this->signer->statusUrl($call),
            ], $this->providerTimeout());
        } catch (Throwable $e) {
            Log::warning('CallOriginationService: provider call failed, outcome unknown', [
                'organization_id' => $call->organization_id,
                'call_origination_id' => $call->id,
                'exception' => $e::class,
            ]);

            return ApplicationCallResult::unknown();
        }
    }

    private function requireExternalGrant(ApiKey $key): void
    {
        if ($key->levelForResource(GrantableResource::CALL_ORIGINATIONS_EXTERNAL)?->permitsMethod('POST') !== true) {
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

    private function originExtension(int $organizationId, ClassifiedValue $origin): Extension
    {
        // shortcut: no external origin until T-016 adds the whitelist check; refused like "no rule".
        if ($origin->kind !== OriginationValueKind::EXTENSION) {
            throw CallOriginationException::originNotAllowed();
        }

        $extension = $this->extensionOf($organizationId, $origin, 'origin');

        return match (true) {
            ! $extension->isActive() => throw CallOriginationException::extensionInactive('origin'),
            ! $extension->type->canMakeOutboundCalls() => throw CallOriginationException::extensionTypeCannotOriginate('origin'),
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
            OriginationValueKind::EXTERNAL => $this->externalDestination($key->organization_id, $destination),
            OriginationValueKind::OWN_DID => [$destination->number, CallOriginationPartyType::OWN_DID],
            OriginationValueKind::INVALID => throw CallOriginationException::invalidNumber('destination'),
        };
    }

    /** @return array{0: string, 1: CallOriginationPartyType} */
    private function externalDestination(int $organizationId, ClassifiedValue $destination): array
    {
        $this->outsideLegPolicy->checkDestination($organizationId, $destination->number);

        return [$destination->number, CallOriginationPartyType::EXTERNAL];
    }

    private function destinationExtension(ApiKey $key, ClassifiedValue $destination): Extension
    {
        $extension = $this->extensionOf($key->organization_id, $destination, 'destination');

        if (! $extension->isActive()) {
            throw CallOriginationException::extensionInactive('destination');
        }

        // These types dial outward by configuration, so they carry the external grant too (owner decision, T-013 F-1).
        if (in_array($extension->type, self::OUTWARD_DESTINATION_TYPES, true)) {
            $this->requireExternalGrant($key);
        }

        return $extension;
    }

    /** Scoped to the organization: another organization's extension answers exactly like one that exists nowhere. */
    private function extensionOf(int $organizationId, ClassifiedValue $value, string $field): Extension
    {
        return Extension::where('organization_id', $organizationId)
            ->where('extension_number', $value->number)
            ->first() ?? throw CallOriginationException::unknownExtension($field);
    }

    /** The client throws on missing credentials; that is a configuration refusal, not a provider outcome. */
    private function clientFor(int $organizationId): CloudonixCallsClient
    {
        $settings = CloudonixSettings::forOrganization($organizationId);

        if ($settings === null || ! $settings->isConfigured()) {
            throw CallOriginationException::voiceNotConfigured();
        }

        try {
            return new CloudonixCallsClient($settings);
        } catch (RuntimeException) {
            throw CallOriginationException::voiceNotConfigured();
        }
    }

    /** Within 1..5 s so the contract's "answered within 5 s" holds whatever the config says. */
    private function providerTimeout(): int
    {
        return min(self::MAX_PROVIDER_TIMEOUT_SECONDS, $this->atLeastOne(config('call_origination.provider_timeout')));
    }

    /** A zero, empty or non-numeric config value must never reach the provider as 0. */
    private function atLeastOne(mixed $configured): int
    {
        return max(1, (int) $configured);
    }
}
