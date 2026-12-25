<?php

declare(strict_types=1);

namespace App\Services\VoiceRouting;

use App\Enums\ExtensionType;
use App\Enums\UserStatus;
use App\Models\Extension;
use App\Scopes\OrganizationScope;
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

    // An outside number written without its "+" (MIN_OUTSIDE_DIGITS or more).
    private const BARE_OUTSIDE_NUMBER = '/^[1-9]\d{6,14}$/D';

    public function __construct(private readonly OutboundRoutingService $outboundRouting) {}

    /** Pure check, no log: used when a forward is saved. */
    public function isAllowed(int $organizationId, string $target): bool
    {
        // A forward is a number: SIP addresses are never dialed (owner decision, 2026-12-15).
        if (self::isSipAddress($target)) {
            return false;
        }

        if (! $this->isOutsideNumber($target)) {
            return true;
        }

        return $this->outboundRouting->findOutboundWhitelistEntry($organizationId, $this->dialTarget($target)) !== null;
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
        return $this->logUnlessAllowed($this->isAllowed($organizationId, $target), $organizationId, $target, $context);
    }

    /**
     * The same check for paths that do not look up an extension before dialing (simultaneous ring group,
     * call tracking). Pass the dialTarget() form, the value handed to the provider: it must be strict E.164
     * with a matching rule, or the number of an active USER extension of the organization. Nothing else is dialed.
     *
     * @param  array<string, mixed>  $context
     */
    public function allowsRawDialAtDial(int $organizationId, string $target, array $context): bool
    {
        $allowed = $this->isDialableE164($target)
            ? $this->isAllowed($organizationId, $target)
            : $this->isActiveUserExtensionNumber($organizationId, $target);

        return $this->logUnlessAllowed($allowed, $organizationId, $target, $context);
    }

    /**
     * The value to dial for a stored target: a bare outside number gets its "+", anything else is unchanged.
     * The whitelist is checked against this same value (a rule prefix written with "+" never matches the bare form).
     */
    public function dialTarget(string $target): string
    {
        return preg_match(self::BARE_OUTSIDE_NUMBER, $target) === 1 ? '+'.$target : $target;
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
            'reason' => self::isSipAddress($target) ? 'sip_address' : 'no_whitelist_rule',
        ]);

        return false;
    }

    private function isActiveUserExtensionNumber(int $organizationId, string $target): bool
    {
        // Form first: the database collation can match non-ASCII digits to ASCII ones, and the raw value is what gets dialed.
        if (! ctype_digit($target) || $this->isOutsideNumber($target)) {
            return false;
        }

        return Extension::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organizationId)
            ->where('extension_number', $target)
            ->where('type', ExtensionType::USER->value)
            ->where('status', UserStatus::ACTIVE->value)
            ->exists();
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

    /** One reading for the save-time check and the dial-time check: case-insensitive, outer whitespace ignored. */
    public static function isSipAddress(string $target): bool
    {
        $scheme = strtolower(ltrim($target));

        return str_starts_with($scheme, 'sip:') || str_starts_with($scheme, 'sips:');
    }

    private function isOutsideNumber(string $target): bool
    {
        // A leading + always means a number to dial out, however short: the dial branch must not see it as free.
        return str_starts_with($target, '+')
            || strlen(preg_replace('/\D/', '', $target) ?? '') >= self::MIN_OUTSIDE_DIGITS;
    }
}
