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

    // D: no trailing newline slips past `$`.
    private const DIALABLE_E164 = '/^\+[1-9]\d{6,14}$/D';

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
     * Check used when routing a call; a refused forward writes one masked warning.
     *
     * @param  array<string, mixed>  $context  `source` and the owning id (extension_id, ring_group_id, campaign_id)
     */
    public function allowsAtDial(int $organizationId, string $target, array $context): bool
    {
        return $this->logUnlessAllowed($this->isAllowed($organizationId, $target), $organizationId, $target, $context);
    }

    /**
     * The same check for paths that hand the stored value to the provider unchanged (simultaneous ring group,
     * call tracking): an outside number must be strict E.164, so no other reading of it can slip past the rules.
     *
     * @param  array<string, mixed>  $context
     */
    public function allowsRawDialAtDial(int $organizationId, string $target, array $context): bool
    {
        // An internal extension number is dialed as before; only an outside number must also be strict E.164.
        $allowed = $this->isAllowed($organizationId, $target)
            && (! $this->isOutsideNumber($target) || $this->isDialableE164($target));

        return $this->logUnlessAllowed($allowed, $organizationId, $target, $context);
    }

    /** The only number form a forward dial accepts: `+`, then 7 to 15 digits. */
    public function isDialableE164(string $target): bool
    {
        return preg_match(self::DIALABLE_E164, $target) === 1;
    }

    /** @param  array<string, mixed>  $context */
    private function logUnlessAllowed(bool $allowed, int $organizationId, string $target, array $context): bool
    {
        if ($allowed) {
            return true;
        }

        Log::warning('Forward skipped: no outbound whitelist rule matches the target', [
            ...$context,
            'organization_id' => $organizationId,
            'forward_to' => PhoneNumberMask::mask($target),
        ]);

        return false;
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
