<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Enums\CallOriginationPartyType;
use App\Enums\ExtensionType;
use App\Enums\GrantableResource;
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

    public function __construct(
        private readonly OriginationUrlSigner $signer,
        private readonly CallOriginationTransitions $transitions,
    ) {}

    /** @throws CallOriginationException */
    public function originate(ApiKey $key, string $origin, string $destination): CallOrigination
    {
        $this->requireExternalGrantWhenNeeded($key, [$origin, $destination]);
        // M1 only: classification of the other party types is T-013.
        $originExtension = $this->activeUserExtension($key->organization_id, $origin, 'origin');
        $destinationExtension = $this->activeUserExtension($key->organization_id, $destination, 'destination');

        // Before the row exists: a refusal here must leave nothing behind.
        $client = $this->clientFor($key->organization_id);

        // The extension's own numbers, not the request strings: the lookup collation is not byte-exact (SR-22).
        $call = CallOrigination::create([
            'organization_id' => $key->organization_id,
            'api_key_id' => $key->id,
            'origin_type' => CallOriginationPartyType::EXTENSION,
            'destination_type' => CallOriginationPartyType::EXTENSION,
            'origin' => $originExtension->extension_number,
            'destination' => $destinationExtension->extension_number,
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

    /** @param  list<string>  $values */
    private function requireExternalGrantWhenNeeded(ApiKey $key, array $values): void
    {
        // shortcut: prefix classification; T-013 replaces with the classifier
        $external = array_filter($values, fn (string $value) => str_starts_with($value, '+'));

        if ($external !== [] && $key->levelForResource(GrantableResource::CALL_ORIGINATIONS_EXTERNAL)?->permitsMethod('POST') !== true) {
            throw CallOriginationException::externalOriginNotPermitted();
        }
    }

    private function activeUserExtension(int $organizationId, string $number, string $field): Extension
    {
        return Extension::where('organization_id', $organizationId)
            ->where('extension_number', $number)
            ->where('type', ExtensionType::USER->value)
            ->active()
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
