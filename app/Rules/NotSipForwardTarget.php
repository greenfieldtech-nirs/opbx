<?php

declare(strict_types=1);

namespace App\Rules;

use App\Services\VoiceRouting\ForwardTargetPolicy;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Owner rule (2026-12-15): a forward goes to a number, never to a SIP address; saving one is a 422. */
final class NotSipForwardTarget implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && ForwardTargetPolicy::isSipAddress($value)) {
            $fail('Forward targets must be an extension number or an outside number; SIP addresses are not allowed.');
        }
    }
}
