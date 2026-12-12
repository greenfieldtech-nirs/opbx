<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Enums\OriginationValueKind;
use App\Models\DidNumber;
use App\Scopes\OrganizationScope;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberUtil;

/**
 * Classifies an origin or destination value as an extension, an own DID, an external number or invalid.
 * Only ASCII digits are accepted, so look-alike digits never reach a database lookup (SR-22).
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

        if (! $this->isValidExternalNumber($value)) {
            return new ClassifiedValue(OriginationValueKind::INVALID, $value);
        }

        return new ClassifiedValue(
            $this->isActiveDidOf($organizationId, $value) ? OriginationValueKind::OWN_DID : OriginationValueKind::EXTERNAL,
            $value,
        );
    }

    private function isValidExternalNumber(string $value): bool
    {
        if (preg_match(self::E164_PATTERN, $value) !== 1) {
            return false;
        }

        try {
            $util = PhoneNumberUtil::getInstance();

            return $util->isValidNumber($util->parse($value, null));
        } catch (NumberParseException) {
            return false;
        }
    }

    private function isActiveDidOf(int $organizationId, string $e164): bool
    {
        return DidNumber::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organizationId)
            ->where('phone_number', $e164)
            ->where('status', 'active')
            ->exists();
    }
}
