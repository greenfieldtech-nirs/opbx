<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Enums\CallOriginationErrorCode;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A refusal of the call origination API; renders itself as the contract's error body. */
final class CallOriginationException extends RuntimeException
{
    /** @param  array<string, mixed>  $details */
    private function __construct(
        public readonly CallOriginationErrorCode $errorCode,
        string $message,
        public readonly int $status,
        public readonly array $details = [],
        public readonly int $retryAfterSeconds = 0,
    ) {
        parent::__construct($message);
    }

    public static function apiKeyRequired(): self
    {
        return new self(CallOriginationErrorCode::API_KEY_REQUIRED, 'Only an organization API key can originate calls.', 403);
    }

    public static function externalOriginNotPermitted(): self
    {
        return new self(CallOriginationErrorCode::EXTERNAL_ORIGIN_NOT_PERMITTED, 'This API key may not use an external number as origin.', 403);
    }

    public static function unknownExtension(string $field): self
    {
        return self::unprocessable(CallOriginationErrorCode::UNKNOWN_EXTENSION, 'No extension has this number.', $field);
    }

    public static function invalidNumber(string $field): self
    {
        return self::unprocessable(CallOriginationErrorCode::INVALID_NUMBER, 'The value is neither an extension number nor a valid E.164 number.', $field);
    }

    public static function extensionInactive(string $field): self
    {
        return self::unprocessable(CallOriginationErrorCode::EXTENSION_INACTIVE, 'The extension is not active.', $field);
    }

    public static function extensionTypeCannotOriginate(string $field): self
    {
        return self::unprocessable(CallOriginationErrorCode::EXTENSION_TYPE_CANNOT_ORIGINATE, 'Only a user extension can originate a call.', $field);
    }

    public static function sameOriginAndDestination(): self
    {
        return self::unprocessable(CallOriginationErrorCode::SAME_ORIGIN_AND_DESTINATION, 'Origin and destination are the same.', 'destination');
    }

    public static function originNotAllowed(): self
    {
        return self::unprocessable(CallOriginationErrorCode::ORIGIN_NOT_ALLOWED, 'This origin is not allowed.', 'origin');
    }

    public static function destinationNotAllowed(): self
    {
        return self::unprocessable(CallOriginationErrorCode::DESTINATION_NOT_ALLOWED, 'No active outbound rule allows this destination.', 'destination');
    }

    public static function destinationBlocked(): self
    {
        return self::unprocessable(CallOriginationErrorCode::DESTINATION_BLOCKED, 'This destination is blocked.', 'destination');
    }

    public static function outboundRouteMisconfigured(): self
    {
        return self::unprocessable(CallOriginationErrorCode::OUTBOUND_ROUTE_MISCONFIGURED, 'The outbound rule for this destination has no trunk.', 'destination');
    }

    /** The origin leg is the first one placed through the provider, so it is the field that cannot be served. */
    public static function voiceNotConfigured(): self
    {
        return self::unprocessable(CallOriginationErrorCode::VOICE_NOT_CONFIGURED, 'The organization has no voice provider configured.', 'origin');
    }

    private static function unprocessable(CallOriginationErrorCode $code, string $message, string $field): self
    {
        return new self($code, $message, 422, ['field' => $field]);
    }

    public static function providerUnavailable(): self
    {
        return new self(CallOriginationErrorCode::VOICE_PROVIDER_UNAVAILABLE, 'The call could not be placed. Retry later.', 503, [], 5);
    }

    public static function providerTimeout(string $callOriginationId): self
    {
        return new self(
            CallOriginationErrorCode::VOICE_PROVIDER_TIMEOUT,
            'The voice provider did not answer in time; the call may still be placed.',
            503,
            ['call_origination_id' => $callOriginationId],
            5,
        );
    }

    public static function idempotencyKeyReused(): self
    {
        return new self(CallOriginationErrorCode::IDEMPOTENCY_KEY_REUSED, 'This Idempotency-Key was already used with a different request body.', 409);
    }

    public static function concurrentCallLimit(int $retryAfterSeconds): self
    {
        return new self(CallOriginationErrorCode::CONCURRENT_CALL_LIMIT, 'Too many calls are in progress. Retry later.', 429, [], $retryAfterSeconds);
    }

    public static function rateLimit(int $retryAfterSeconds): self
    {
        return new self(CallOriginationErrorCode::RATE_LIMIT, 'Too many calls were placed in the last minute. Retry later.', 429, [], $retryAfterSeconds);
    }

    public static function serviceBusy(): self
    {
        return new self(CallOriginationErrorCode::SERVICE_BUSY, 'The service is busy. Retry shortly.', 503, [], 1);
    }

    /** Laravel calls this to turn the exception into the response. */
    public function render(): JsonResponse
    {
        $response = response()->json(['error' => [
            'code' => $this->errorCode->value,
            'message' => $this->getMessage(),
            'details' => $this->details ?: null,
        ]], $this->status);

        return $this->retryAfterSeconds > 0 ? $response->header('Retry-After', (string) $this->retryAfterSeconds) : $response;
    }

    /** Expected refusals are not faults; the service logs the ones that matter. */
    public function report(): bool
    {
        return false;
    }
}
