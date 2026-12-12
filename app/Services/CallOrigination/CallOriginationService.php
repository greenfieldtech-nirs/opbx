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
use Throwable;

/** Places the origin leg of a call origination and records what the provider answered (ADR-0001, ADR-0003). */
class CallOriginationService
{
    public function __construct(
        private readonly OriginationUrlSigner $signer,
        private readonly CallOriginationTransitions $transitions,
    ) {}

    /** @throws CallOriginationException */
    public function originate(ApiKey $key, string $origin, string $destination): CallOrigination
    {
        $this->requireExternalGrantWhenNeeded($key, [$origin, $destination]);
        // M1 only: classification of the other party types is T-013.
        $this->requireActiveUserExtension($key->organization_id, $origin, 'origin');
        $this->requireActiveUserExtension($key->organization_id, $destination, 'destination');

        $settings = CloudonixSettings::forOrganization($key->organization_id)
            ?? throw CallOriginationException::voiceNotConfigured();

        $call = CallOrigination::create([
            'organization_id' => $key->organization_id,
            'api_key_id' => $key->id,
            'origin_type' => CallOriginationPartyType::EXTENSION,
            'destination_type' => CallOriginationPartyType::EXTENSION,
            'origin' => $origin,
            'destination' => $destination,
            'call_cap_seconds' => $this->atLeastOne(config('call_origination.max_call_seconds')),
        ]);

        $result = $this->place($settings, $call);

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
        $this->transitions->markFailed($call->id);

        throw CallOriginationException::providerUnavailable();
    }

    /** Any failure of the provider call leaves the outcome unknown: the call may have been placed. */
    private function place(CloudonixSettings $settings, CallOrigination $call): ApplicationCallResult
    {
        try {
            return (new CloudonixCallsClient($settings))->placeApplicationCall([
                'destination' => $call->origin,
                'caller-id' => $call->destination,
                'timeout' => $this->atLeastOne(config('call_origination.ring_timeout')),
                'timeLimit' => $call->call_cap_seconds,
                'execute' => 'connected',
                'url' => $this->signer->connectUrl($call),
                'callback' => $this->signer->statusUrl($call),
            ], $this->atLeastOne(config('call_origination.provider_timeout')));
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
        $external = array_filter($values, fn (string $value) => str_starts_with($value, '+'));

        if ($external !== [] && $key->levelForResource(GrantableResource::CALL_ORIGINATIONS_EXTERNAL)?->permitsMethod('POST') !== true) {
            throw CallOriginationException::externalOriginNotPermitted();
        }
    }

    private function requireActiveUserExtension(int $organizationId, string $number, string $field): void
    {
        $found = Extension::where('organization_id', $organizationId)
            ->where('extension_number', $number)
            ->where('type', ExtensionType::USER->value)
            ->active()
            ->exists();

        $found || throw CallOriginationException::unknownExtension($field);
    }

    /** A zero, empty or non-numeric config value must never reach the provider as 0. */
    private function atLeastOne(mixed $configured): int
    {
        return max(1, (int) $configured);
    }
}
