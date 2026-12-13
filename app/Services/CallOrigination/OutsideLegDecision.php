<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Enums\CallOriginationOutcome;
use App\Models\OutboundWhitelist;

/** What the outside-leg policy decided: a refusal, or the whitelist rule that allows the number. */
final readonly class OutsideLegDecision
{
    private function __construct(
        public ?CallOriginationOutcome $refusal,
        public ?OutboundWhitelist $rule,
    ) {}

    public static function refused(CallOriginationOutcome $refusal): self
    {
        return new self($refusal, null);
    }

    public static function allowed(OutboundWhitelist $rule): self
    {
        return new self(null, $rule);
    }

    public function isAllowed(): bool
    {
        return $this->refusal === null;
    }
}
