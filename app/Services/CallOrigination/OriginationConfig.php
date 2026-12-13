<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

/** Reads the call origination config with its floors, so every consumer sees the same effective value. */
final class OriginationConfig
{
    private const MAX_PROVIDER_TIMEOUT_SECONDS = 5;

    /** A zero, empty or non-numeric value must never come out as 0 (Security F-1). */
    public static function atLeastOne(string $key): int
    {
        return max(1, (int) config("call_origination.{$key}"));
    }

    /** Within 1..5 s so the contract's "answered within 5 s" holds whatever the config says; also the limiter's short window. */
    public static function providerTimeoutSeconds(): int
    {
        return min(self::MAX_PROVIDER_TIMEOUT_SECONDS, self::atLeastOne('provider_timeout'));
    }
}
