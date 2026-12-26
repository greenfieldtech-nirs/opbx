<?php

declare(strict_types=1);

namespace App\Services\Recordings;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Fetches a recording from Cloudonix and stores it on the "recordings" disk.
 */
class RecordingDownloader
{
    /**
     * @param  string  $targetPath  path on the disk, without the extension
     * @return array{extension: string, mimeType: string} the file is stored at "{$targetPath}.{extension}"
     *
     * @throws RefusedRecordingAddressException before any request is made
     * @throws RecordingDownloadException
     */
    public function download(#[\SensitiveParameter] string $sourceUrl, string $targetPath): array
    {
        if (! $this->isAllowedRecordingHost($sourceUrl)) {
            throw new RefusedRecordingAddressException('Recording address is not allowed');
        }

        $maxBytes = (int) config('recordings.max_download_bytes', 209715200);
        $limitMessage = "Recording exceeds the {$maxBytes} byte limit";
        $limitHit = false;
        $tmpFile = tempnam(sys_get_temp_dir(), 'cdr-rec-');

        try {
            // No redirects: the host allowlist would not apply to the redirect target.
            // Stream to a temp file (not memory) and abort once the body exceeds the cap.
            $response = Http::timeout(60)
                ->withoutRedirecting()
                ->sink($tmpFile)
                // The limit counts received bytes: never unpack, or a small answer could fill the disk.
                ->withHeaders(['Accept-Encoding' => 'identity'])
                ->withOptions(['decode_content' => false, 'progress' => function ($downloadTotal, $downloaded) use ($maxBytes, &$limitHit): void {
                    if ($downloaded > $maxBytes) {
                        // curl wraps what is thrown here in a ConnectionException, so remember why.
                        $limitHit = true;
                        throw new RecordingDownloadException('Transfer aborted');
                    }
                }])
                ->get($sourceUrl);

            if (! $response->successful()) {
                throw new RecordingDownloadException("Failed to download recording: HTTP {$response->status()}");
            }

            if (filesize($tmpFile) > $maxBytes) {
                throw new RecordingDownloadException($limitMessage);
            }

            $contentType = $response->header('Content-Type') ?: 'audio/mpeg';
            $extension = str_contains($contentType, 'wav') ? 'wav' : 'mp3';

            $stream = fopen($tmpFile, 'rb');
            try {
                // The disk has 'throw' => false, so a failed write only returns false.
                if (! Storage::disk('recordings')->put("{$targetPath}.{$extension}", $stream)) {
                    throw new RecordingDownloadException('Failed to store recording');
                }
            } finally {
                // The storage library may have closed it already.
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            return ['extension' => $extension, 'mimeType' => $contentType];
        } catch (\Exception $e) {
            if ($limitHit) {
                throw new RecordingDownloadException($limitMessage);
            }

            if ($e instanceof RecordingDownloadException) {
                throw $e;
            }

            // Other messages can quote the address: pass on the class name only.
            throw new RecordingDownloadException('Failed to download recording: '.$e::class);
        } finally {
            @unlink($tmpFile);
        }
    }

    /**
     * Defence in depth against SSRF: even an authenticated recordingStatus
     * webhook only ever points at Cloudonix's own domains, so refuse anything else.
     */
    private function isAllowedRecordingHost(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        $scheme = strtolower($parts['scheme'] ?? '');

        // A user name in the address would become an Authorization header.
        if ($scheme !== 'https' || $host === '' || isset($parts['user'])) {
            return false;
        }

        return $host === 'cloudonix.io'
            || str_ends_with($host, '.cloudonix.io')
            || $host === 'cloudonix.net'
            || str_ends_with($host, '.cloudonix.net');
    }
}
