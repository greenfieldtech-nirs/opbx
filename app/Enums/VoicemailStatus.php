<?php

declare(strict_types=1);

namespace App\Enums;

enum VoicemailStatus: string
{
    /** The greeting played; nothing to show yet. */
    case RECORDING = 'recording';
    /** Cloudonix reported the recording; the audio is being downloaded. */
    case PENDING = 'pending';
    case AVAILABLE = 'available';
    /** The audio could not be stored; the message is still listed. */
    case UNAVAILABLE = 'unavailable';
}
