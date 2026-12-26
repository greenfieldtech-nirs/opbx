<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\CallDetailRecord;
use App\Scopes\OrganizationScope;
use App\Services\Recordings\RecordingDownloader;
use App\Services\Recordings\RecordingDownloadException;
use App\Services\Recordings\RefusedRecordingAddressException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Downloads a call recording from the URL Cloudonix provided in its
 * recordingStatusCallback and stores it on the "recordings" MinIO disk,
 * under the same `{organization_id}/...` convention RecordingUploadService
 * uses for uploaded prompt files.
 */
class DownloadCallRecordingJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 90;

    /** @var array<int, int> */
    public array $backoff = [30, 120, 600];

    public int $tries = 3;

    public int $maxExceptions = 3;

    public function __construct(
        private readonly int $callDetailRecordId,
        private readonly string $sourceUrl
    ) {}

    public function handle(RecordingDownloader $downloader = new RecordingDownloader): void
    {
        $cdr = CallDetailRecord::withoutGlobalScope(OrganizationScope::class)->find($this->callDetailRecordId);

        if (! $cdr) {
            Log::warning('DownloadCallRecordingJob: CDR not found', [
                'call_detail_record_id' => $this->callDetailRecordId,
            ]);

            return;
        }

        Log::info('DownloadCallRecordingJob: Starting download', [
            'call_detail_record_id' => $this->callDetailRecordId,
        ]);

        // Keyed by the CDR id: call_id comes from the webhook payload and could carry "../".
        $basePath = "call-recordings/{$cdr->id}";

        try {
            $file = $downloader->download($this->sourceUrl, "{$cdr->organization_id}/{$basePath}");
        } catch (RefusedRecordingAddressException) {
            Log::error('DownloadCallRecordingJob: Refusing to fetch recording from disallowed host', [
                'call_detail_record_id' => $this->callDetailRecordId,
            ]);

            $cdr->update(['recording_status' => 'failed']);

            return;
        } catch (RecordingDownloadException $e) {
            Log::error('DownloadCallRecordingJob: Download failed', [
                'call_detail_record_id' => $this->callDetailRecordId,
                'error' => $e->getMessage(),
            ]);

            // Status stays as-is while retries remain; failed() marks it failed for good.
            throw $e;
        }

        $relativePath = "{$basePath}.{$file['extension']}";

        $cdr->update([
            'recording_status' => 'available',
            'recording_stored_path' => $relativePath,
            'recording_mime_type' => $file['mimeType'],
            'recording_source_url' => null,
        ]);

        Log::info('DownloadCallRecordingJob: Recording stored successfully', [
            'call_detail_record_id' => $this->callDetailRecordId,
            'storage_path' => "{$cdr->organization_id}/{$relativePath}",
        ]);
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('DownloadCallRecordingJob: Job failed permanently', [
            'call_detail_record_id' => $this->callDetailRecordId,
            'error' => $exception->getMessage(),
        ]);

        CallDetailRecord::withoutGlobalScope(OrganizationScope::class)
            ->where('id', $this->callDetailRecordId)
            ->update(['recording_status' => 'failed']);
    }
}
