<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Jobs\DownloadCallRecordingJob;
use App\Models\CallDetailRecord;
use App\Models\Organization;
use App\Services\Recordings\RecordingDownloader;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The download job run by a real database queue worker until it gives up or
 * succeeds. Asserts only what a user or operator can see (row, retries,
 * failed_jobs, stored files, logs), so it holds for any shape of the job.
 */
class DownloadCallRecordingFailurePathsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://api.cloudonix.io/recordings/address-marker.mp3';

    private CallDetailRecord $cdr;

    private string $log = '';

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database']);
        Storage::fake('recordings');
        Http::preventStrayRequests();
        $this->cdr = CallDetailRecord::factory()->create([
            'organization_id' => Organization::factory()->create()->id,
            'recording_status' => 'pending',
            'recording_source_url' => self::URL,
        ]);

        Event::listen(function (MessageLogged $entry): void {
            $exception = $entry->context['exception'] ?? '';
            $this->log .= $entry->message.' '.json_encode($entry->context, JSON_UNESCAPED_SLASHES).' '.$exception."\n";
        });
    }

    /**
     * @return array<string, array{string, string, int}> failure, address, requests per attempt
     */
    public static function failures(): array
    {
        return [
            'refused address' => ['refused', 'https://example.com/address-marker.mp3', 0],
            'redirect' => ['redirect', self::URL, 1],
            'HTTP error' => ['http', self::URL, 1],
            'storage returns false' => ['storage', self::URL, 1],
            'oversized with a length header' => ['length', self::URL, 1],
            'oversized without a length header' => ['oversized', self::URL, 1],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_failing_download_ends_as_failed_and_keeps_the_address(string $failure, string $url, int $perAttempt): void
    {
        $this->arrange($failure);
        DownloadCallRecordingJob::dispatch($this->cdr->id, $url);

        if ($perAttempt > 0) {
            foreach ([30, 120] as $backoff) {
                $this->work();
                $this->assertRow('pending');
                $this->assertDatabaseCount('failed_jobs', 0);
                $this->assertEqualsWithDelta($backoff, DB::table('jobs')->value('available_at') - now()->getTimestamp(), 2);
                $this->travel($backoff + 1)->seconds();
            }
        }
        $this->work();

        $this->assertRow('failed');
        $this->assertDatabaseCount('jobs', 0);
        // A refused address is given up at once, without an exception.
        $this->assertDatabaseCount('failed_jobs', $perAttempt > 0 ? 1 : 0);
        Http::assertSentCount(3 * $perAttempt);
        if ($failure !== 'storage') {
            $this->assertSame([], Storage::disk('recordings')->allFiles());
        }
        $this->assertNoAddressIsReported();
    }

    public function test_a_database_error_after_the_write_is_retried_and_downloads_again(): void
    {
        // The first answer's type does not fit the column, so the real update fails.
        Http::fakeSequence()
            ->push('first', 200, ['Content-Type' => 'audio/mpeg; x='.str_repeat('a', 300)])
            ->push('second', 200, ['Content-Type' => 'audio/mpeg']);
        DownloadCallRecordingJob::dispatch($this->cdr->id, self::URL);

        $this->work();

        $this->assertRow('pending');
        $this->assertStringContainsString('QueryException', $this->log);

        $this->travel(31)->seconds();
        $this->work();

        $path = "call-recordings/{$this->cdr->id}.mp3";
        $cdr = $this->cdr->fresh();
        $this->assertSame(['available', $path, null], [$cdr->recording_status, $cdr->recording_stored_path, $cdr->recording_source_url]);
        $this->assertSame(["{$cdr->organization_id}/{$path}"], Storage::disk('recordings')->allFiles());
        $this->assertSame('second', Storage::disk('recordings')->get("{$cdr->organization_id}/{$path}"));
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertNoAddressIsReported();
    }

    public function test_a_database_error_on_every_attempt_ends_as_failed_without_the_address(): void
    {
        Http::fake(['*' => fn () => Http::response('audio', 200, ['Content-Type' => 'audio/mpeg; x='.str_repeat('a', 300)])]);
        DownloadCallRecordingJob::dispatch($this->cdr->id, self::URL);

        foreach ([31, 121, 0] as $wait) {
            $this->work();
            $this->travel($wait)->seconds();
        }

        $this->assertRow('failed');
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertStringContainsString('Job failed permanently', $this->log);
        $this->assertNoAddressIsReported();
    }

    public function test_the_queued_job_uses_the_downloader_the_application_provides(): void
    {
        $this->mock(RecordingDownloader::class)
            ->shouldReceive('download')->once()
            ->andReturn(['extension' => 'wav', 'mimeType' => 'audio/x-wav']);
        DownloadCallRecordingJob::dispatch($this->cdr->id, self::URL);

        $this->work();

        $this->assertSame("call-recordings/{$this->cdr->id}.wav", $this->cdr->fresh()->recording_stored_path);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    private function arrange(string $failure): void
    {
        if (in_array($failure, ['length', 'oversized'], true)) {
            config(['recordings.max_download_bytes' => 4]);
        }

        // A closure: a shared response body is already read on the second attempt.
        Http::fake(['*' => fn () => match ($failure) {
            'redirect' => Http::response('', 302, ['Location' => 'https://example.com/address-marker.mp3']),
            'http' => Http::response('', 500),
            'length' => Http::response('more-than-four-bytes', 200, ['Content-Length' => '20']),
            default => Http::response('more-than-four-bytes', 200),
        }]);

        if ($failure === 'storage') {
            // The disk has 'throw' => false: a failed write only returns false.
            $disk = $this->createStub(FilesystemAdapter::class);
            $disk->method('put')->willReturn(false);
            Storage::set('recordings', $disk);
        }
    }

    private function work(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);
    }

    private function assertRow(string $status): void
    {
        $cdr = $this->cdr->fresh();

        $this->assertSame(
            [$status, self::URL, null, null],
            [$cdr->recording_status, $cdr->recording_source_url, $cdr->recording_stored_path, $cdr->recording_mime_type],
        );
    }

    private function assertNoAddressIsReported(): void
    {
        $reported = $this->log.DB::table('failed_jobs')->pluck('exception')->implode("\n");

        $this->assertNotSame('', $reported);
        $this->assertStringNotContainsString('address-marker', $reported);
        // Stack traces cut arguments to 15 characters, so look for the scheme too.
        $this->assertStringNotContainsString('https://', $reported);
    }
}
