<?php

declare(strict_types=1);

namespace App\Enums;

enum CallOriginationOutcome: string
{
    case ANSWERED = 'answered';
    case NO_ANSWER = 'no_answer';
    case BUSY = 'busy';
    case FAILED = 'failed';
}
