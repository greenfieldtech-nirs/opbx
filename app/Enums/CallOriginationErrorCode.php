<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Stable `error.code` values of the call origination API. Single source for the
 * contract's CallOriginationErrorCode schema.
 */
enum CallOriginationErrorCode: string
{
    case API_KEY_REQUIRED = 'api_key_required';
    case EXTERNAL_ORIGIN_NOT_PERMITTED = 'external_origin_not_permitted';
    case UNKNOWN_EXTENSION = 'unknown_extension';
    case INVALID_NUMBER = 'invalid_number';
    case EXTENSION_INACTIVE = 'extension_inactive';
    case EXTENSION_TYPE_CANNOT_ORIGINATE = 'extension_type_cannot_originate';
    case SAME_ORIGIN_AND_DESTINATION = 'same_origin_and_destination';
    case VOICE_NOT_CONFIGURED = 'voice_not_configured';
    case ORIGIN_NOT_ALLOWED = 'origin_not_allowed';
    case DESTINATION_NOT_ALLOWED = 'destination_not_allowed';
    case ORIGIN_BLOCKED = 'origin_blocked';
    case DESTINATION_BLOCKED = 'destination_blocked';
    case OUTBOUND_ROUTE_MISCONFIGURED = 'outbound_route_misconfigured';
    case IDEMPOTENCY_KEY_REUSED = 'idempotency_key_reused';
    case CONCURRENT_CALL_LIMIT = 'concurrent_call_limit';
    case RATE_LIMIT = 'rate_limit';
    case VOICE_PROVIDER_UNAVAILABLE = 'voice_provider_unavailable';
    case VOICE_PROVIDER_TIMEOUT = 'voice_provider_timeout';
    case SERVICE_BUSY = 'service_busy';
}
