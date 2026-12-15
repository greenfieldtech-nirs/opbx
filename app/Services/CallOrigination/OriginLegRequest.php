<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Models\CallOrigination;
use App\Models\OutboundWhitelist;
use App\Services\VoiceRouting\OutboundCallerIdResolver;

/** The origin-leg application-call payload with its signed connect and status URLs (ADR-0001 decision 1). */
class OriginLegRequest
{
    public function __construct(
        private readonly OriginationUrlSigner $signer,
        private readonly OutboundCallerIdResolver $callerIdResolver,
    ) {}

    /**
     * @param  OutboundWhitelist|null  $originRule  the rule of the policy decision that allowed an external origin: its trunk and DID are used, with no second lookup (F-7)
     * @return array<string, mixed>
     */
    public function payload(CallOrigination $call, ?OutboundWhitelist $originRule = null): array
    {
        $leg = [
            'destination' => $call->origin,
            'caller-id' => $call->destination,
            'timeout' => OriginationConfig::atLeastOne('ring_timeout'),
            'timeLimit' => $call->call_cap_seconds,
            'execute' => 'connected',
            'url' => $this->signer->connectUrl($call),
            'callback' => $this->signer->statusUrl($call),
        ];

        if ($originRule === null) {
            return $leg;
        }

        return [
            'trunk' => $originRule->outbound_trunk_name,
            'caller-id' => $this->callerIdResolver->resolve(null, $originRule, $call->organization_id)['callerId'],
        ] + $leg;
    }
}
