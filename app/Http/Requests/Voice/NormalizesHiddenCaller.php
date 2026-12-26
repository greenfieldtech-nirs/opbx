<?php

declare(strict_types=1);

namespace App\Http\Requests\Voice;

use App\Services\VoiceRouting\OutboundCallerIdResolver;

/**
 * A caller that is not a number (a hidden caller: "anonymous", "", missing) is routed
 * as "no caller ID", the value OPBX already uses for that (OutboundCallerIdResolver).
 */
trait NormalizesHiddenCaller
{
    // D: without it `$` also matches before a trailing line break.
    private const CALLER_NUMBER_PATTERN = '/^(\+?[1-9]\d{1,14}|\d{1,10})$/D';

    protected function prepareForValidation(): void
    {
        if (self::callerNumber($this->input('From')) === null) {
            $this->merge(['From' => OutboundCallerIdResolver::NO_CALLER_ID]);
        }
    }

    private static function callerNumber(mixed $from): ?string
    {
        return is_string($from) && preg_match(self::CALLER_NUMBER_PATTERN, $from) ? $from : null;
    }
}
