<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\VoicemailStatus;
use App\Jobs\DownloadVoicemailJob;
use App\Jobs\SendVoicemailEmailJob;
use App\Models\Organization;
use App\Models\PlatformAuditLog;
use App\Models\VoicemailMessage;
use App\Scopes\OrganizationScope;
use App\Services\Voicemail\VoicemailEraser;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Messages are kept until deleted, and deletion is complete (ADR-0006 decision 6, SR-41 to SR-43).
 */
class CleanupVoicemail extends Command
{
    protected $signature = 'voicemail:cleanup';

    protected $description = 'Finish voicemail deletions, apply retention, restart stuck downloads and lost emails, and remove audio of deleted organizations';

    public function handle(VoicemailEraser $eraser): int
    {
        $this->erase($eraser, $this->expired());
        $this->erase($eraser, $this->deleted());
        $this->erase($eraser, $this->abandonedRecordings());
        $this->restartStuckDownloads();
        $this->queueLostEmails();
        // Last, so that a failure here does not stop the steps above.
        $this->removeDeletedOrganizationFolders();

        return self::SUCCESS;
    }

    private function erase(VoicemailEraser $eraser, ?Builder $messages): void
    {
        foreach ($messages?->lazyById() ?? [] as $message) {
            $eraser->erase($message);
        }
    }

    /** Null when retention is off. */
    private function expired(): ?Builder
    {
        $days = $this->retentionDays();

        return $days === null ? null : $this->messages()
            ->whereIn('status', [VoicemailStatus::PENDING, VoicemailStatus::AVAILABLE, VoicemailStatus::UNAVAILABLE])
            ->whereNull('deleted_at')
            ->where('created_at', '<', now()->subDays($days));
    }

    /** Deleted by a user or with their extension, and not yet removed. */
    private function deleted(): Builder
    {
        return $this->messages()
            ->where(fn (Builder $query) => $query->whereNotNull('deleted_at')->orWhereNull('extension_id'))
            // A download of a pending message may still be running.
            ->where(fn (Builder $query) => $query
                ->where('status', '!=', VoicemailStatus::PENDING)
                ->orWhere('updated_at', '<', now()->subHour()));
    }

    /** The notice that ends a recording never came. */
    private function abandonedRecordings(): Builder
    {
        return $this->messages()
            ->where('status', VoicemailStatus::RECORDING)
            ->where('created_at', '<', now()->subDays(2));
    }

    private function restartStuckDownloads(): void
    {
        $stuck = $this->messages()
            ->where('status', VoicemailStatus::PENDING)
            ->whereNull('deleted_at')
            ->whereNotNull('extension_id')
            ->where('created_at', '<', now()->subHour())
            ->where('updated_at', '<', now()->subHour());

        foreach ($stuck->lazyById() as $message) {
            // Touched first, so the next runs leave this download alone for an hour.
            $message->touch();
            DownloadVoicemailJob::dispatch($message->id);
        }
    }

    /**
     * A settled message whose email job was lost (ADR-0008 decision 1). The job itself prevents a
     * second email, so one that is only waiting may be queued again.
     */
    private function queueLostEmails(): void
    {
        $unsent = $this->messages()
            ->whereIn('status', [VoicemailStatus::AVAILABLE, VoicemailStatus::UNAVAILABLE])
            ->whereNull('deleted_at')
            ->whereNull('email_settled_at')
            ->where('created_at', '<', now()->subHour());
        $dayAgo = now()->subDay();

        foreach ($unsent->lazyById() as $message) {
            if ($message->created_at->lte($dayAgo)) {
                $message->update(['email_settled_at' => now()]);
                Log::warning('voicemail:cleanup: email given up', ['voicemail_message_id' => $message->id]);

                continue;
            }

            // Every attempt and rate-limit wait updates the row: that job is not lost.
            if ($message->updated_at->lt(now()->subHour())) {
                SendVoicemailEmailJob::dispatch($message->id);
            }
        }
    }

    /**
     * Starts from the record of the deletion, never from the disk: a folder without a row proves
     * nothing, the database may have been emptied (SR-42). Repeated on every run while the record
     * lasts, which also catches a file that arrives late.
     */
    private function removeDeletedOrganizationFolders(): void
    {
        $recorded = PlatformAuditLog::query()
            ->where('action', 'organization.deleted')
            ->where('target_entity_type', 'Organization')
            ->where('target_entity_id', '>', 0)
            ->distinct()
            ->pluck('target_entity_id');

        $existing = Organization::withTrashed()->whereIn('id', $recorded)->pluck('id');

        foreach ($recorded->diff($existing) as $organizationId) {
            if (! Storage::disk('recordings')->deleteDirectory("{$organizationId}/voicemail")) {
                Log::warning('Voicemail folder of a deleted organization could not be removed', ['organization_id' => $organizationId]);
            }
        }
    }

    private function retentionDays(): ?int
    {
        $value = config('retention.voicemail_days');

        if ($value === null || $value === '') {
            return null;
        }

        // Not a cast: `abc` or `1.5` would become a number and delete messages (SR-43).
        if ((is_string($value) || is_int($value)) && preg_match('/\A[1-9][0-9]{0,4}\z/', (string) $value) === 1) {
            return (int) $value;
        }

        Log::warning('VOICEMAIL_RETENTION_DAYS is not a whole number from 1 to 99999: no message is deleted by age');

        return null;
    }

    private function messages(): Builder
    {
        return VoicemailMessage::withoutGlobalScope(OrganizationScope::class)->withTrashed();
    }
}
