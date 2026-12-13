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
use App\Models\Organization;
use App\Scopes\OrganizationScope;

/**
 * The authority a call origination needs, one fact per method (ADR-0005 decision 3).
 * The POST asks each fact at its own position so its error codes keep their precedence;
 * the job asks them all through allows(). Model methods only: no request, no middleware.
 */
class OriginationAuthorization
{
    /** These extension types dial outward by configuration, so reaching them needs the external grant (T-013 F-1). */
    private const OUTWARD_DESTINATION_TYPES = [ExtensionType::FORWARD, ExtensionType::CUSTOM_LOGIC];

    public function keyIsLive(?ApiKey $key): bool
    {
        return $key !== null && ! $key->isRevoked();
    }

    public function hasOriginationGrant(ApiKey $key): bool
    {
        return $key->levelForResource(GrantableResource::CALL_ORIGINATIONS)?->permitsMethod('POST') === true;
    }

    public function hasExternalGrant(ApiKey $key): bool
    {
        return $key->levelForResource(GrantableResource::CALL_ORIGINATIONS_EXTERNAL)?->permitsMethod('POST') === true;
    }

    public function destinationDialsOutward(Extension $destination): bool
    {
        return in_array($destination->type, self::OUTWARD_DESTINATION_TYPES, true);
    }

    public function organizationIsActive(?Organization $organization): bool
    {
        return $organization?->isActive() === true;
    }

    public function originExtensionIsActive(Extension $origin): bool
    {
        return $origin->isActive();
    }

    public function originExtensionTypeCanCall(Extension $origin): bool
    {
        return $origin->type->canMakeOutboundCalls();
    }

    public function voiceIsConfigured(?CloudonixSettings $settings): bool
    {
        return $settings?->isConfigured() === true;
    }

    /** Every fact, for a row that already exists (the job). Anything missing refuses. */
    public function allows(CallOrigination $row): bool
    {
        return OrganizationScope::bypass(fn (): bool => $this->allowsRow($row));
    }

    private function allowsRow(CallOrigination $row): bool
    {
        $key = $row->apiKey;

        if (! $this->keyIsLive($key)
            || ! $this->hasOriginationGrant($key)
            || ! $this->organizationIsActive(Organization::find($row->organization_id))
            || ! $this->voiceIsConfigured(CloudonixSettings::forOrganization($row->organization_id))) {
            return false;
        }

        $externalOrigin = $row->origin_type !== CallOriginationPartyType::EXTENSION;

        if (($externalOrigin || $this->destinationExtensionDialsOutward($row)) && ! $this->hasExternalGrant($key)) {
            return false;
        }

        return $externalOrigin || $this->originExtensionCanCall($row);
    }

    private function originExtensionCanCall(CallOrigination $row): bool
    {
        $origin = $this->extensionNumbered($row->organization_id, $row->origin);

        return $origin !== null && $this->originExtensionIsActive($origin) && $this->originExtensionTypeCanCall($origin);
    }

    private function destinationExtensionDialsOutward(CallOrigination $row): bool
    {
        if ($row->destination_type !== CallOriginationPartyType::EXTENSION) {
            return false;
        }

        $destination = $this->extensionNumbered($row->organization_id, $row->destination);

        return $destination !== null && $this->destinationDialsOutward($destination);
    }

    private function extensionNumbered(int $organizationId, string $number): ?Extension
    {
        return Extension::where('organization_id', $organizationId)->where('extension_number', $number)->first();
    }
}
