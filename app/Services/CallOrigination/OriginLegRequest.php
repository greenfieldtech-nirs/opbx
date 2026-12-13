<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Models\CallOrigination;

/** The origin-leg application-call payload with its signed connect and status URLs (ADR-0001 decision 1). */
class OriginLegRequest
{
    public function __construct(private readonly OriginationUrlSigner $signer) {}

    /** @return array<string, mixed> */
    public function payload(CallOrigination $call): array
    {
        return [
            'destination' => $call->origin,
            'caller-id' => $call->destination,
            'timeout' => OriginationConfig::atLeastOne('ring_timeout'),
            'timeLimit' => $call->call_cap_seconds,
            'execute' => 'connected',
            'url' => $this->signer->connectUrl($call),
            'callback' => $this->signer->statusUrl($call),
        ];
    }
}
