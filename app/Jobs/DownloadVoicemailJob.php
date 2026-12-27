<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\VoicemailStatus;
use App\Models\VoicemailMessage;
use App\Scopes\OrganizationScope;
use App\Services\Recordings\RecordingDownloader;
use App\Services\Recordings\RecordingDownloadException;
use App\Services\Recordings\RefusedRecordingAddressException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PDOException;
use RuntimeException;

/**
 * Stores the audio of a reported voicemail message as `{organization}/voicemail/{id}.{ext}` (ADR-0006
 * decisions 5 and 6). The payload is the message id only: the address is a secret (SR-40).
 */
class DownloadVoicemailJob implements ShouldQueue
{
    use Queueable;

    private const EXTENSIONS = ['wav', 'mp3'];

    public int $timeout = 90;

    /** @var array<int, int> */
    public array $backoff = [30, 120, 600];

    public int $tries = 3;

    public function __construct(private readonly int $messageId) {}

    public function handle(RecordingDownloader $downloader = new RecordingDownloader): void
    {
        $message = $this->database(fn (): ?VoicemailMessage => $this->query()->first());

        if ($message?->status !== VoicemailStatus::PENDING) {
            // A run again on a settled message only repeats its email (ADR-0008 decision 1).
            if ($message !== null && $message->status !== VoicemailStatus::RECORDING && $message->email_settled_at === null) {
                SendVoicemailEmailJob::dispatch($this->messageId);
            }

            return;
        }

        if ($this->isDeleted($message)) {
            // An earlier attempt may have stored a file.
            $leftOver = $this->removeStoredAudio($this->target($message));
            $this->database(fn (): int => $this->query()->update(['source_url' => null, 'storage_path' => $leftOver]));

            return;
        }

        $target = $this->target($message);

        try {
            $file = $downloader->downloadByContent((string) $message->source_url, $target);
        } catch (RefusedRecordingAddressException) {
            Log::error('DownloadVoicemailJob: refused recording address', ['voicemail_message_id' => $this->messageId]);
            $this->database(fn () => $this->settle(VoicemailStatus::UNAVAILABLE));

            return;
        } catch (RecordingDownloadException $e) {
            Log::warning('DownloadVoicemailJob: download attempt failed', [
                'voicemail_message_id' => $this->messageId,
                'error' => $e->getMessage(),
            ]);

            // Thrown only on the last attempt: the worker reports every throw as an error.
            if ($this->attempts() >= $this->tries) {
                throw $e;
            }

            $this->release($this->backoff[$this->attempts() - 1]);

            return;
        }

        if ($file === null) {
            Log::warning('DownloadVoicemailJob: empty recording, no message kept', ['voicemail_message_id' => $this->messageId]);
            $this->database(fn () => DB::transaction(fn () => $this->drop($target)));

            return;
        }

        $path = "{$target}.{$file['extension']}";

        $this->database(fn () => DB::transaction(fn () => $this->keep($path, $file['mimeType'])));
    }

    /**
     * Every attempt failed. The message is still listed, without audio.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('DownloadVoicemailJob: recording unavailable', [
            'voicemail_message_id' => $this->messageId,
            'error' => $exception::class,
        ]);

        $this->database(fn () => DB::transaction(function (): void {
            $message = $this->query()->lockForUpdate()->first();

            if ($message?->status !== VoicemailStatus::PENDING) {
                return;
            }

            $leftOver = $this->removeStoredAudio($this->target($message));

            $this->settle(VoicemailStatus::UNAVAILABLE, ['storage_path' => $leftOver]);
        }));
    }

    /**
     * An empty recording is no message.
     */
    private function drop(string $target): void
    {
        $message = $this->query()->lockForUpdate()->first();

        // Settled meanwhile by another run: its audio stays.
        if ($message !== null && $message->status !== VoicemailStatus::PENDING) {
            return;
        }

        $leftOver = $this->removeStoredAudio($target);

        if ($leftOver === null) {
            $this->query()->forceDelete();

            return;
        }

        // A row goes only after its audio (SR-41): hidden until the cleanup has removed the file.
        $this->query()->update(['deleted_at' => now(), 'source_url' => null, 'storage_path' => $leftOver]);
    }

    /**
     * An earlier attempt may have stored a file and then failed to save the row.
     * Returns a path that could not be removed, or null.
     */
    private function removeStoredAudio(string $target): ?string
    {
        $leftOver = null;
        foreach (self::EXTENSIONS as $extension) {
            $leftOver = $this->removeAudio("{$target}.{$extension}") ?? $leftOver;
        }

        return $leftOver;
    }

    /**
     * The file is stored by now, so the row is read again: the message may have been deleted meanwhile.
     */
    private function keep(string $path, string $mimeType): void
    {
        $message = $this->query()->lockForUpdate()->first();

        if ($message === null || $this->isDeleted($message)) {
            // A path that could not be removed stays on the row for the cleanup (SR-41).
            $this->query()->update(['source_url' => null, 'storage_path' => $this->removeAudio($path)]);

            return;
        }

        $this->settle(VoicemailStatus::AVAILABLE, ['storage_path' => $path, 'mime_type' => $mimeType]);
    }

    /**
     * The one place where a message reaches its final state, `available` or `unavailable`.
     *
     * @param  array<string, string|null>  $attributes
     */
    private function settle(VoicemailStatus $status, array $attributes = []): void
    {
        $changed = $this->query()
            ->where('status', VoicemailStatus::PENDING)
            ->update($attributes + ['status' => $status, 'source_url' => null]);

        if ($changed === 1) {
            SendVoicemailEmailJob::dispatch($this->messageId)->afterCommit();

            Log::info('DownloadVoicemailJob: message settled', [
                'voicemail_message_id' => $this->messageId,
                'status' => $status->value,
            ]);
        }
    }

    /** Deleted messages included: their audio must not be left behind. */
    private function query(): Builder
    {
        return VoicemailMessage::withoutGlobalScope(OrganizationScope::class)->withTrashed()->whereKey($this->messageId);
    }

    /** A message whose extension is gone counts as deleted. */
    private function isDeleted(VoicemailMessage $message): bool
    {
        return $message->trashed() || $message->extension_id === null;
    }

    /** The path on the disk without the extension, built from our own ids only. */
    private function target(VoicemailMessage $message): string
    {
        return "{$message->organization_id}/voicemail/{$this->messageId}";
    }

    /** Returns the path when it could not be removed. The disk returns false instead of throwing. */
    private function removeAudio(string $path): ?string
    {
        if (Storage::disk('recordings')->delete($path)) {
            return null;
        }

        Log::warning('Voicemail audio could not be removed', ['voicemail_message_id' => $this->messageId]);

        return $path;
    }

    /**
     * The original error holds the bound values (SR-40), so it is neither chained nor logged.
     */
    private function database(\Closure $work): mixed
    {
        try {
            return $work();
        } catch (PDOException $e) {
            throw new RuntimeException(sprintf(
                'Voicemail message %d not saved: %s (SQLSTATE %s)',
                $this->messageId,
                $e::class,
                $e->getCode(),
            ));
        }
    }
}
