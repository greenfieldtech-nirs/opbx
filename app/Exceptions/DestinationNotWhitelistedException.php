<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a campaign destination is allowed by no active outbound whitelist rule.
 * The auto-dialer refuses it before any provider request is made.
 */
class DestinationNotWhitelistedException extends RuntimeException
{
    public const REASON = 'not_whitelisted';

    public function __construct()
    {
        parent::__construct(self::REASON);
    }
}
