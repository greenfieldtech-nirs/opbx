<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Enums\OriginationValueKind;

/** A classified request value; `number` is the normalized form and the only one that is stored or dialed (SR-22). */
final readonly class ClassifiedValue
{
    public function __construct(
        public OriginationValueKind $kind,
        public string $number,
    ) {}

    /** An external number or a DID is a phone number: it needs the external grant when it is the origin. */
    public function isPhoneNumber(): bool
    {
        return in_array($this->kind, [OriginationValueKind::EXTERNAL, OriginationValueKind::OWN_DID], true);
    }
}
