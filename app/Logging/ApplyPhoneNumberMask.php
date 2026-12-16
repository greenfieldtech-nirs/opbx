<?php

declare(strict_types=1);

namespace App\Logging;

use Illuminate\Log\Logger;

/**
 * Channel tap: the `single` and `daily` drivers do not read a `processors` list,
 * so the phone number mask is attached here.
 */
class ApplyPhoneNumberMask
{
    public function __invoke(Logger $logger): void
    {
        $logger->getLogger()->pushProcessor(new MaskPhoneNumbersProcessor);
    }
}
