<?php

declare(strict_types=1);

namespace App\Enums;

enum CallOriginationOutcome: string
{
    case ANSWERED = 'answered';
    case NO_ANSWER = 'no_answer';
    case BUSY = 'busy';
    case FAILED = 'failed';
    case PROVIDER_ERROR = 'provider_error';
    case INTERNAL_ERROR = 'internal_error';
    case CANCELLED = 'cancelled';
    case EXPIRED = 'expired';
    case DESTINATION_NOT_ALLOWED = 'destination_not_allowed';
    case DESTINATION_BLOCKED = 'destination_blocked';
    case OUTBOUND_ROUTE_MISCONFIGURED = 'outbound_route_misconfigured';
    case ORIGIN_NOT_ALLOWED = 'origin_not_allowed';
    case ORIGIN_BLOCKED = 'origin_blocked';
}
