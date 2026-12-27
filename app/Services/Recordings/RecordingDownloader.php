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
     * The extension and type follow the answer's Content-Type header.
     *
     * @param  string  $targetPath  path on the disk, without the extension
     * @return array{extension: string, mimeType: string} the file is stored at "{$targetPath}.{extension}"
     *
     * @throws RefusedRecordingAddressException before any request is made
     * @throws RecordingDownloadException
     */
    public function download(#[\SensitiveParameter] string $sourceUrl, string $targetPath): array
    {
        return $this->fetch($sourceUrl, $targetPath, function (string $file, string $header): array {
            $contentType = $header ?: 'audio/mpeg';

            return ['extension' => str_contains($contentType, 'wav') ? 'wav' : 'mp3', 'mimeType' => $contentType];
        });
    }

    /**
     * Like download(), but the extension and type follow the first bytes of the file, never the remote
     * header (SR-36). An empty answer is not stored and gives null.
     *
     * @return array{extension: string, mimeType: string}|null
     *
     * @throws RefusedRecordingAddressException before any request is made
     * @throws RecordingDownloadException
     */
    public function downloadByContent(#[\SensitiveParameter] string $sourceUrl, string $targetPath): ?array
    {
        return $this->fetch($sourceUrl, $targetPath, function (string $file): ?array {
            if (filesize($file) === 0) {
                return null;
            }

            return file_get_contents($file, length: 4) === 'RIFF'
                ? ['extension' => 'wav', 'mimeType' => 'audio/wav']
                : ['extension' => 'mp3', 'mimeType' => 'audio/mpeg'];
        });
    }

    /**
     * @param  \Closure(string, string): (array{extension: string, mimeType: string}|null)  $typeOf  given the
     *                                                                                               temporary file and the Content-Type header
     * @return array{extension: string, mimeType: string}|null
     */
    private function fetch(#[\SensitiveParameter] string $sourceUrl, string $targetPath, \Closure $typeOf): ?array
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

            // Nothing is unpacked, so a compressed answer is not audio.
            if (! in_array(strtolower($response->header('Content-Encoding')), ['', 'identity'], true)) {
                throw new RecordingDownloadException('Failed to download recording: compressed answer');
            }

            if (filesize($tmpFile) > $maxBytes) {
                throw new RecordingDownloadException($limitMessage);
            }

            $type = $typeOf($tmpFile, $response->header('Content-Type'));
            if ($type === null) {
                return null;
            }

            $stream = fopen($tmpFile, 'rb');
            try {
                // The disk has 'throw' => false, so a failed write only returns false.
                if (! Storage::disk('recordings')->put("{$targetPath}.{$type['extension']}", $stream)) {
                    throw new RecordingDownloadException('Failed to store recording');
                }
            } finally {
                // The storage library may have closed it already.
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            return $type;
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
