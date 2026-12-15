<?php

declare(strict_types=1);

namespace App\Services\VoiceRouting;

use App\Models\Extension;
use App\Models\OutboundWhitelist;
use App\Scopes\OrganizationScope;
use App\Services\CallRecording\CallRecordingDecisionService;
use App\Services\CxmlBuilder\CxmlBuilder;
use App\Services\PhoneNumberService;
use App\Support\PhoneNumberMask;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Outbound Routing Service
 *
 * Handles outbound call routing for calls from internal extensions to external
 * destinations. Validates outbound whitelist entries and routes via configured trunks.
 */
class OutboundRoutingService
{
    public function __construct(
        private readonly PhoneNumberService $phoneNumberService,
        private readonly VoiceRoutingCacheService $cache,
        private readonly OutboundCallerIdResolver $callerIdResolver,
        private readonly CallRecordingDecisionService $recordingDecision
    ) {}

    /**
     * Handle outbound routing via whitelist for calls from internal extensions.
     *
     * @param  Request  $request  The incoming call request
     * @param  string  $to  The destination phone number
     * @param  string  $from  The caller phone number
     * @param  int  $orgId  The organization ID
     * @return Response|null CXML response if outbound routing applies, null otherwise
     */
    public function handleOutboundRouting(Request $request, string $to, string $from, int $orgId): ?Response
    {
        Log::info('OutboundRoutingService: ========== OUTBOUND ROUTING START ==========');
        Log::info('OutboundRoutingService: Checking for outbound whitelist routing', [
            'direction' => $request->input('Direction', 'unknown'),
            'to' => PhoneNumberMask::mask($to),
            'from' => PhoneNumberMask::mask($from),
            'org_id' => $orgId,
        ]);

        // Check if destination looks like an external phone number (E.164 format or numeric)
        // Skip outbound routing for internal extension calls (3-4 digit numbers)
        $toDigits = preg_replace('/[^0-9]/', '', $to);
        if (strlen($toDigits) < 7) {
            Log::debug('OutboundRoutingService: Destination appears to be internal extension, skipping outbound routing', [
                'to' => PhoneNumberMask::mask($to),
                'to_digits' => $toDigits,
                'digit_count' => strlen($toDigits),
            ]);

            return null;
        }

        // Only allow outbound routing for calls from internal extensions
        $fromExtension = $this->cache->getExtension($orgId, $from);

        if (! $fromExtension || ! $fromExtension->isActive()) {
            Log::info('OutboundRoutingService: Outbound routing not allowed - caller is not an active internal extension', [
                'from' => PhoneNumberMask::mask($from),
                'extension_found' => $fromExtension !== null,
                'extension_active' => $fromExtension?->isActive(),
            ]);

            return null;
        }

        Log::info('OutboundRoutingService: Caller is active internal extension, checking outbound whitelist', [
            'from' => PhoneNumberMask::mask($from),
            'extension_found' => $fromExtension !== null,
            'extension_active' => $fromExtension->isActive(),
        ]);

        // Use sophisticated whitelist matching (country code, prefix matching)
        $whitelistEntry = $this->findOutboundWhitelistEntry($orgId, $to);

        if (! $whitelistEntry) {
            Log::warning('OutboundRoutingService: Call rejected - destination not in outbound whitelist', [
                'to' => PhoneNumberMask::mask($to),
                'from' => PhoneNumberMask::mask($from),
                'org_id' => $orgId,
            ]);

            return response(
                CxmlBuilder::unavailable('Outbound calls to this destination are not allowed'),
                200,
                ['Content-Type' => 'application/xml']
            );
        }

        $trunkName = $whitelistEntry->outbound_trunk_name;

        if (empty($trunkName)) {
            Log::error('OutboundRoutingService: Whitelist entry has no trunk configured', [
                'to' => PhoneNumberMask::mask($to),
                'org_id' => $orgId,
                'whitelist_entry_id' => $whitelistEntry->id,
            ]);

            return response(
                CxmlBuilder::unavailable('Outbound route configuration error'),
                200,
                ['Content-Type' => 'application/xml']
            );
        }

        Log::info('OutboundRoutingService: Routing outbound call via trunk', [
            'to' => PhoneNumberMask::mask($to),
            'from' => PhoneNumberMask::mask($from),
            'org_id' => $orgId,
            'trunk_name' => $trunkName,
            'whitelist_entry_id' => $whitelistEntry->id,
        ]);

        return response(
            $this->dialViaRule($orgId, $to, $whitelistEntry, $fromExtension),
            200,
            ['Content-Type' => 'application/xml']
        );
    }

    /**
     * The CXML that dials $to on the rule's trunk, with the caller ID and recording the organization configured.
     * The caller must already have decided the call may go (rule found, trunk set, number not blocked).
     * A null $from (an external origin, T-017a) skips the extension's own caller ID.
     */
    public function dialViaRule(int $orgId, string $to, OutboundWhitelist $rule, ?Extension $from, ?int $timeLimit = null): string
    {
        // Resolve the outbound caller ID to present.
        // Precedence: extension's selected DID -> whitelist rule's selected DID -> organization default DID -> "Unknown".
        // ponytail: callerName always null now, kept for the simpleDial() signature.
        $resolved = $this->callerIdResolver->resolve($from, $rule, $orgId);

        Log::info('OutboundRoutingService: Resolved outbound caller ID', [
            'from_extension_id' => $from?->id,
            'org_id' => $orgId,
            'caller_id' => PhoneNumberMask::mask($resolved['callerId']),
            'caller_name' => $resolved['callerName'],
        ]);

        $recording = $this->recordingDecision->resolve($orgId, 'outbound');

        return CxmlBuilder::simpleDial(
            $to,
            $resolved['callerId'],
            null,
            $rule->outbound_trunk_name,
            $resolved['callerName'],
            $recording->record,
            $recording->recordingStatusCallback,
            $timeLimit,
        );
    }

    /**
     * Find the best matching outbound whitelist entry for a destination.
     *
     * Matching algorithm:
     * 1. Get all whitelist entries for the organization
     * 2. Extract country calling code from destination
     * 3. Match against destination_country (ISO code or calling code)
     * 4. Within matches, check destination_prefix for additional matching
     * 5. Return the longest matching prefix
     *
     * @param  int  $organizationId  The organization ID
     * @param  string  $destinationNumber  The destination phone number
     * @return OutboundWhitelist|null The best matching whitelist entry or null
     */
    public function findOutboundWhitelistEntry(int $organizationId, string $destinationNumber): ?OutboundWhitelist
    {
        $whitelistEntries = OutboundWhitelist::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organizationId)
            ->where('status', 'active')
            ->get();

        Log::debug('OutboundRoutingService: Checking active outbound whitelist entries', [
            'organization_id' => $organizationId,
            'destination_number' => PhoneNumberMask::mask($destinationNumber),
            'whitelist_entries_count' => $whitelistEntries->count(),
        ]);

        // Log all entries for debugging
        foreach ($whitelistEntries as $entry) {
            Log::debug('OutboundRoutingService: Whitelist entry', [
                'entry_id' => $entry->id,
                'name' => $entry->name,
                'destination_country' => $entry->destination_country,
                'destination_prefix' => $entry->destination_prefix,
                'outbound_trunk_name' => $entry->outbound_trunk_name,
            ]);
        }

        // Normalize phone number first (ensure + prefix for proper country code extraction)
        $normalizedNumber = $this->phoneNumberService->normalizeToE164($destinationNumber);

        // Extract country calling code from destination number
        $callingCode = $normalizedNumber ? $this->phoneNumberService->extractCallingCode($normalizedNumber) : null;
        // The number's own region: a US rule never covers CA/Caribbean +1, nor RU covers KZ (SR-07, T-024).
        $countryCode = $normalizedNumber ? $this->phoneNumberService->regionOfNumber($normalizedNumber) : null;

        Log::debug('OutboundRoutingService: Extracted calling code and country code', [
            'destination_number' => PhoneNumberMask::mask($destinationNumber),
            'normalized_number' => PhoneNumberMask::mask($normalizedNumber),
            'calling_code' => $callingCode,
            'country_code' => $countryCode,
        ]);

        $matches = [];

        foreach ($whitelistEntries as $entry) {
            $matchScore = 0;
            $matchReason = '';
            $countryMatched = false;

            Log::debug('OutboundRoutingService: Evaluating entry', [
                'entry_id' => $entry->id,
                'name' => $entry->name,
                'destination_country' => $entry->destination_country,
                'destination_prefix' => $entry->destination_prefix,
            ]);

            // Check country code match (both ISO codes and calling codes)
            if ($countryCode && $entry->destination_country === $countryCode) {
                $countryMatched = true;
                $matchScore += 10;
                $matchReason .= 'country_match ';
            } elseif ($callingCode && $entry->destination_country === $callingCode) {
                $countryMatched = true;
                $matchScore += 10;
                $matchReason .= 'calling_code_match ';
            } elseif ($callingCode && $entry->destination_country === ltrim($callingCode, '+')) {
                $countryMatched = true;
                $matchScore += 10;
                $matchReason .= 'calling_code_no_plus_match ';
            }

            // If country doesn't match, skip this entry entirely
            if (! $countryMatched) {
                Log::debug('OutboundRoutingService: Entry country did not match', [
                    'entry_id' => $entry->id,
                    'entry_country' => $entry->destination_country,
                    'destination_country_code' => $countryCode,
                ]);

                continue;
            }

            // Check prefix match - REQUIRED if prefix is specified
            $prefixMatched = false;
            if (! empty($entry->destination_prefix)) {
                // Spaces and hyphens are display formatting (the request allows them); they never appear in dialed numbers.
                $normalizedPrefix = preg_replace('/[\s-]+/', '', $entry->destination_prefix);
                $destWithoutPlus = ltrim($destinationNumber, '+');

                Log::debug('OutboundRoutingService: Checking prefix', [
                    'entry_id' => $entry->id,
                    'prefix' => $normalizedPrefix,
                    'destination' => PhoneNumberMask::mask($destinationNumber),
                    'dest_without_plus' => PhoneNumberMask::mask($destWithoutPlus),
                ]);

                if (str_starts_with($normalizedPrefix, '+')) {
                    // Full international prefix (e.g., +12123)
                    $checkResult = str_starts_with($destinationNumber, $normalizedPrefix);
                    Log::debug('OutboundRoutingService: Checking +prefixed prefix', [
                        'destinationNumber' => PhoneNumberMask::mask($destinationNumber),
                        'normalizedPrefix' => $normalizedPrefix,
                        'checkResult' => $checkResult,
                    ]);
                    if ($checkResult) {
                        $prefixLength = strlen($normalizedPrefix);
                        $matchScore += $prefixLength;
                        $matchReason .= "full_prefix_match({$prefixLength}) ";
                        $prefixMatched = true;
                    }
                } else {
                    // Prefix without + (e.g., 2123) - match after the country code
                    // Strip the country code from the beginning of the number
                    $numberAfterCountryCode = $destWithoutPlus;
                    if ($callingCode) {
                        $codeWithoutPlus = ltrim($callingCode, '+');
                        if (str_starts_with($destWithoutPlus, $codeWithoutPlus)) {
                            $numberAfterCountryCode = substr($destWithoutPlus, strlen($codeWithoutPlus));
                        }
                    }

                    $checkResult = str_starts_with($numberAfterCountryCode, $normalizedPrefix);
                    Log::debug('OutboundRoutingService: Checking prefix after country code', [
                        'destWithoutPlus' => PhoneNumberMask::mask($destWithoutPlus),
                        'numberAfterCountryCode' => PhoneNumberMask::mask($numberAfterCountryCode),
                        'normalizedPrefix' => $normalizedPrefix,
                        'checkResult' => $checkResult,
                    ]);
                    if ($checkResult) {
                        $prefixLength = strlen($normalizedPrefix);
                        $matchScore += $prefixLength;
                        $matchReason .= "prefix_match({$prefixLength}) ";
                        $prefixMatched = true;
                    }
                }

                // If entry has a prefix but it didn't match, reject this entry
                if (! $prefixMatched) {
                    Log::debug('OutboundRoutingService: Entry prefix did not match - rejecting', [
                        'entry_id' => $entry->id,
                        'prefix' => $normalizedPrefix,
                        'destination' => PhoneNumberMask::mask($destinationNumber),
                    ]);

                    continue;
                }
            }

            if ($matchScore > 0) {
                $matches[] = [
                    'entry' => $entry,
                    'score' => $matchScore,
                    'reason' => $matchReason,
                ];
                Log::info('OutboundRoutingService: Entry matched', [
                    'entry_id' => $entry->id,
                    'score' => $matchScore,
                    'reason' => $matchReason,
                ]);
            }
        }

        if (empty($matches)) {
            return null;
        }

        // Sort by score (descending) and return the best match
        usort($matches, fn ($a, $b) => $b['score'] <=> $a['score']);
        $bestMatch = $matches[0];

        Log::info('OutboundRoutingService: Best whitelist match found', [
            'entry_id' => $bestMatch['entry']->id,
            'score' => $bestMatch['score'],
            'reason' => $bestMatch['reason'],
        ]);

        return $bestMatch['entry'];
    }
}
