<?php

declare(strict_types=1);

namespace App\Enums;

enum CallOriginationStatus: string
{
    case QUEUED = 'queued';
    case PLACING = 'placing';
    case ORIGIN_RINGING = 'origin_ringing';
    case CONNECTED = 'connected';
    case ENDED = 'ended';
    case FAILED = 'failed';
}
