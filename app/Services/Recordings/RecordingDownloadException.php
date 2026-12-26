<?php

declare(strict_types=1);

namespace App\Services\Recordings;

/**
 * A recording could not be downloaded or stored. The message never holds the
 * source address, and no previous exception is attached: a recording address
 * opens without a key.
 */
class RecordingDownloadException extends \RuntimeException {}
