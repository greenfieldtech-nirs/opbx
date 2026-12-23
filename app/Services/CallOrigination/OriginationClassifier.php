<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Enums\OriginationValueKind;
use App\Models\DidNumber;
use App\Scopes\OrganizationScope;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * Classifies an origin or destination value as an extension, an own DID, an external number or invalid.
 * Only ASCII digits are accepted, so look-alike digits never reach a database lookup (SR-22).
 * An external number is returned in canonical E.164, whatever its spelling.
 */
class OriginationClassifier
{
    private const EXTENSION_PATTERN = '/^[0-9]+$/D';

    private const E164_PATTERN = '/^\+[0-9]{7,15}$/D';

    public function classify(string $value, int $organizationId): ClassifiedValue
    {
        $value = trim($value);

        if (preg_match(self::EXTENSION_PATTERN, $value) === 1) {
            // Digits only: an extension number wins over a short external number.
            return new ClassifiedValue(OriginationValueKind::EXTENSION, $value);
        }

        $canonical = $this->canonicalExternalNumber($value);

        if ($canonical === null) {
            return new ClassifiedValue(OriginationValueKind::INVALID, $value);
        }

        return new ClassifiedValue(
            $this->isActiveDidOf($organizationId, $canonical) ? OriginationValueKind::OWN_DID : OriginationValueKind::EXTERNAL,
            $canonical,
        );
    }

    private function canonicalExternalNumber(string $value): ?string
    {
        if (preg_match(self::E164_PATTERN, $value) !== 1) {
            return null;
        }

        try {
            $util = PhoneNumberUtil::getInstance();
            $parsed = $util->parse($value, null);

            return $util->isValidNumber($parsed) ? $util->format($parsed, PhoneNumberFormat::E164) : null;
        } catch (NumberParseException) {
            return null;
        }
    }

    private function isActiveDidOf(int $organizationId, string $e164): bool
    {
        $did = DidNumber::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organizationId)
            ->where('phone_number', $e164)
            ->first();

        return $did?->isActive() === true;
    }
}
