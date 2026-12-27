<?php

declare(strict_types=1);

namespace App\Services\Recordings;

/**
 * The source address is not one we fetch from, so trying again cannot help.
 */
class RefusedRecordingAddressException extends RecordingDownloadException {}
