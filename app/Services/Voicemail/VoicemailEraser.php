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

        // Both names too: a download can store a file and fail to save its path on the row.
        $name = "{$message->organization_id}/voicemail/{$message->id}";
        $paths = array_unique(array_filter(["{$name}.wav", "{$name}.mp3", $message->storage_path]));
        $disk = Storage::disk('recordings');
        // A missing file counts as deleted. The disk returns false instead of throwing.
        $left = array_filter($paths, fn (string $path): bool => ! $disk->delete($path));

        if ($left !== []) {
            // The row stays, so the cleanup can try again.
            Log::warning('Voicemail audio could not be removed', ['voicemail_message_id' => $message->id]);

            return;
        }

        $message->forceDelete();
    }
}
