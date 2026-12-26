<?php

declare(strict_types=1);

namespace App\Services\Email\Exceptions;

/**
 * Thrown before the provider is called, so the send can be tried again later.
 */
class EmailRateLimitException extends EmailException {}
