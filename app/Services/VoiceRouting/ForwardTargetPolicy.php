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
        // A forward is a number: SIP addresses are never dialed (owner decision, 2026-12-15).
        if ($this->isSipAddress($target)) {
            return false;
        }

        if (! $this->isOutsideNumber($target)) {
            return true;
        }

        return $this->outboundRouting->findOutboundWhitelistEntry($organizationId, $target) !== null;
    }

    /**
     * The save-time warning for a refused target, or none: a forward is saved either way (owner D-2).
     *
     * @return list<array{code: string, field: string, message: string}>
     */
    public function saveWarnings(int $organizationId, ?string $target, string $field): array
    {
        if ($target === null || $target === '' || $this->isAllowedOrLookupFailed($organizationId, $target, $field)) {
            return [];
        }

        return [[
            'code' => 'forward_target_not_whitelisted',
            'field' => $field,
            'message' => 'No active outbound whitelist rule matches this number, so calls will not be forwarded to it. Add a rule on the Outbound Whitelist page.',
        ]];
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

    // The save already succeeded: a lookup failure must not turn it into an error, so no warning is shown.
    private function isAllowedOrLookupFailed(int $organizationId, string $target, string $field): bool
    {
        try {
            return $this->isAllowed($organizationId, $target);
        } catch (\Throwable $e) {
            Log::warning('Forward save warning skipped: whitelist lookup failed', [
                'organization_id' => $organizationId,
                'field' => $field,
                'forward_to' => PhoneNumberMask::mask($target),
                'exception' => $e::class,
            ]);

            return true;
        }
    }

    private function isSipAddress(string $target): bool
    {
        return str_starts_with(strtolower($target), 'sip:') || str_starts_with(strtolower($target), 'sips:');
    }

    private function isOutsideNumber(string $target): bool
    {
        // A leading + always means a number to dial out, however short: the dial branch must not see it as free.
        return str_starts_with($target, '+')
            || strlen(preg_replace('/\D/', '', $target) ?? '') >= self::MIN_OUTSIDE_DIGITS;
    }
}
