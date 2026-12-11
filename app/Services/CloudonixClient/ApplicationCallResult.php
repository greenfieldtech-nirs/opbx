<?php

declare(strict_types=1);

namespace App\Services\CloudonixClient;

/**
 * Outcome of a provider application-call request.
 *
 * A 2xx without a token (empty or non-JSON body) is still `accepted`, with a null token.
 * `unknown` means the provider may have placed the call (timeout, dropped
 * connection): callers must not treat it as refused.
 */
final readonly class ApplicationCallResult
{
    public const ACCEPTED = 'accepted';

    public const REFUSED = 'refused';

    public const UNKNOWN = 'unknown';

    private function __construct(
        public string $outcome,
        public ?string $token = null,
    ) {}

    public static function accepted(?string $token): self
    {
        return new self(self::ACCEPTED, $token);
    }

    public static function refused(): self
    {
        return new self(self::REFUSED);
    }

    public static function unknown(): self
    {
        return new self(self::UNKNOWN);
    }
}
