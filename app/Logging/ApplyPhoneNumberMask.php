<?php

declare(strict_types=1);

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Processor\PsrLogMessageProcessor;

/**
 * Channel tap: the `single` and `daily` drivers do not read a `processors` list,
 * so the phone number mask is attached here.
 */
class ApplyPhoneNumberMask
{
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();
        $monolog->pushProcessor(new MaskPhoneNumbersProcessor);
        // pushProcessor prepends: this one runs first, so placeholders are filled before the mask.
        $monolog->pushProcessor(new PsrLogMessageProcessor);
    }
}
