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
    private const CALLER_NUMBER_PATTERN = '/^(\+?[1-9]\d{1,14}|\d{1,10})$/';

    protected function prepareForValidation(): void
    {
        $from = $this->input('From');

        if (! is_string($from) || ! preg_match(self::CALLER_NUMBER_PATTERN, $from)) {
            $this->merge(['From' => OutboundCallerIdResolver::NO_CALLER_ID]);
        }
    }
}
