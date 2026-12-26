<?php

declare(strict_types=1);

namespace App\Services\Voicemail;

use App\Models\VoicemailMessage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Removes a voicemail message: it leaves the lists at once, then the audio goes, then the row
 * (ADR-0006 decision 6, SR-41).
 */
class VoicemailEraser
{
    public function erase(VoicemailMessage $message): void
    {
        $message->delete();

        // The disk returns false instead of throwing. The row then stays, so the cleanup can try again.
        if ($message->storage_path !== null && ! Storage::disk('recordings')->delete($message->storage_path)) {
            Log::warning('Voicemail audio could not be removed', ['voicemail_message_id' => $message->id]);

            return;
        }

        $message->forceDelete();
    }
}
