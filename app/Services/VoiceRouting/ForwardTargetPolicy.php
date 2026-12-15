<?php

declare(strict_types=1);

namespace App\Services\VoiceRouting;

use App\Support\PhoneNumberMask;
use Illuminate\Support\Facades\Log;

/**
 * The single decision point for dialing an admin-configured forward target (owner D-2, ADR-0002 amendment).
 * A target outside the PBX is dialed only when an active outbound whitelist rule of the organization matches it.
 */
class ForwardTargetPolicy
{
    // The threshold OutboundRoutingService uses for "not an internal extension".
    private const MIN_OUTSIDE_DIGITS = 7;

    public function __construct(private readonly OutboundRoutingService $outboundRouting) {}

    /** Pure check, no log: used when a forward is saved. */
    public function isAllowed(int $organizationId, string $target): bool
    {
        if (! $this->isOutsideNumber($target)) {
            return true;
        }

        return $this->outboundRouting->findOutboundWhitelistEntry($organizationId, $target) !== null;
    }

    /**
     * Check used when routing a call; a refused forward writes one masked warning.
     *
     * @param  array<string, mixed>  $context  `source` and the owning id (extension_id, ring_group_id, campaign_id)
     */
    public function allowsAtDial(int $organizationId, string $target, array $context): bool
    {
        if ($this->isAllowed($organizationId, $target)) {
            return true;
        }

        Log::warning('Forward skipped: no outbound whitelist rule matches the target', [
            ...$context,
            'organization_id' => $organizationId,
            'forward_to' => PhoneNumberMask::mask($target),
        ]);

        return false;
    }

    private function isOutsideNumber(string $target): bool
    {
        if (str_starts_with(strtolower($target), 'sip:')) {
            return false;
        }

        return strlen(preg_replace('/\D/', '', $target) ?? '') >= self::MIN_OUTSIDE_DIGITS;
    }
}
