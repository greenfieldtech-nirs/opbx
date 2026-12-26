<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use App\Jobs\DownloadCallRecordingJob;
use App\Models\CallDetailRecord;
use App\Models\CloudonixSettings;
use App\Models\Organization;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Remaining paths of the recording webhook and download job log lines.
 */
class RecordingWebhookLoggingEdgesTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'recording-test-key';

    private const URL = 'https://api.cloudonix.io/recordings/address-marker.mp3';

    private const SID = 'sid-marker';

    private CallDetailRecord $cdr;

    private string $log = '';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('recordings');
        $org = Organization::factory()->create();
        CloudonixSettings::factory()->create(['organization_id' => $org->id, 'domain_requests_api_key' => self::KEY]);
        $this->cdr = CallDetailRecord::factory()->create([
            'organization_id' => $org->id,
            'recording_status' => 'pending',
            'recording_source_url' => self::URL,
        ]);

        Event::listen(function (MessageLogged $entry): void {
            $exception = $entry->context['exception'] ?? null;
            $this->log .= $entry->message.' '.json_encode($entry->context, JSON_UNESCAPED_SLASHES).' '.$exception?->getMessage()."\n";
        });
    }

    /**
     * @return array<string, array{int, bool, int, string}>
     */
    public static function refusedDeliveries(): array
    {
        return [
            'old timestamp' => [-3600, false, 400, 'timestamp too old'],
            'future timestamp' => [3600, false, 400, 'future timestamp'],
            'first delivery still running' => [0, true, 409, 'still processing'],
        ];
    }

    #[DataProvider('refusedDeliveries')]
    public function test_a_delivery_stopped_by_the_middleware_logs_the_path_only(int $offset, bool $claimed, int $status, string $line): void
    {
        Queue::fake();
        if ($claimed) {
            Cache::add('idem:webhook:edge-key:lock', 1, 60);
        }
        $fields = [
            'CallSid' => $this->cdr->call_id,
            'RecordingUrl' => self::URL,
            'RecordingSid' => self::SID,
            'timestamp' => time() + $offset,
        ];

        $this->postJson('/api/webhooks/cloudonix/recording-status?'.http_build_query($fields), $fields, [
            'Authorization' => 'Bearer '.self::KEY,
            'X-Idempotency-Key' => 'edge-key',
        ])->assertStatus($status);

        $this->assertStringContainsString($line, $this->log);
        $this->assertLogIsClean();
    }

    public function test_an_http_error_status_still_reaches_the_log(): void
    {
        Http::fake(['*' => Http::response('', 404)]);

        $this->assertDownloadFailsWith('Failed to download recording: HTTP 404');
    }

    public function test_the_size_limit_of_a_received_file_still_reaches_the_log(): void
    {
        config(['recordings.max_download_bytes' => 4]);
        Http::fake(['*' => Http::response('too-many-bytes', 200)]);

        $this->assertDownloadFailsWith('Recording exceeds the 4 byte limit');
    }

    public function test_a_file_that_could_not_be_stored_keeps_the_source_column(): void
    {
        Http::fake(['*' => Http::response('audio-bytes', 200, ['Content-Type' => 'audio/mpeg'])]);
        // The recordings disk has 'throw' => false: a failed write returns false.
        $disk = $this->createStub(FilesystemAdapter::class);
        $disk->method('put')->willReturn(false);
        Storage::set('recordings', $disk);

        try {
            (new DownloadCallRecordingJob($this->cdr->id, self::URL))->handle();
        } catch (\RuntimeException) {
            // A thrown error (so the job is retried) is as good as a plain return.
        }

        $cdr = $this->cdr->fresh();
        $this->assertSame(self::URL, $cdr->recording_source_url);
        $this->assertNotSame('available', $cdr->recording_status);
        $this->assertLogIsClean();
    }

    private function assertDownloadFailsWith(string $message): void
    {
        try {
            (new DownloadCallRecordingJob($this->cdr->id, self::URL))->handle();
            $this->fail('The job must throw, so it is retried');
        } catch (\RuntimeException $e) {
            $this->assertSame($message, $e->getMessage());
            report($e);
            $this->assertStringNotContainsString('address-marker', (string) $e);
        }

        $this->assertStringContainsString($message, $this->log);
        $this->assertSame(self::URL, $this->cdr->fresh()->recording_source_url);
        $this->assertLogIsClean();
    }

    private function assertLogIsClean(): void
    {
        $this->assertNotSame('', $this->log);
        $this->assertStringNotContainsString('address-marker', $this->log);
        $this->assertStringNotContainsString(self::SID, $this->log);
    }
}
