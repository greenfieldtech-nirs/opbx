<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use App\Jobs\DownloadCallRecordingJob;
use App\Models\CallDetailRecord;
use App\Models\CloudonixSettings;
use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The recording webhook and the download job log fewer fields.
 */
class RecordingWebhookLoggingTest extends TestCase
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
            // json_encode() renders an exception as {}; its string form carries the message.
            $exception = $entry->context['exception'] ?? '';
            $this->log .= $entry->message.' '.json_encode($entry->context, JSON_UNESCAPED_SLASHES).' '.$exception."\n";
        });
    }

    public function test_a_database_error_on_the_webhook_reports_no_bound_values(): void
    {
        Queue::fake();
        // Valid for the request rules, too long for the column.
        $fields = [
            'CallSid' => $this->cdr->call_id,
            'RecordingStatus' => 'completed',
            'RecordingUrl' => 'https://api.cloudonix.io/address-marker/'.str_repeat('a', 300),
        ];

        $this->postJson('/api/webhooks/cloudonix/recording-status', $fields, ['Authorization' => 'Bearer '.self::KEY])
            ->assertStatus(500);

        $this->assertStringContainsString('update `call_detail_records`', $this->log);
        $this->assertLogIsClean();
        Queue::assertNothingPushed();
    }

    public function test_the_webhook_and_its_repeat_log_neither_address_nor_recording_sid(): void
    {
        Queue::fake();
        $fields = [
            'CallSid' => $this->cdr->call_id,
            'RecordingStatus' => 'completed',
            'RecordingUrl' => self::URL,
            'RecordingSid' => self::SID,
        ];
        $uri = '/api/webhooks/cloudonix/recording-status?'.http_build_query($fields);

        $this->postJson($uri, $fields, ['Authorization' => 'Bearer '.self::KEY])->assertOk();
        $this->postJson($uri, $fields, ['Authorization' => 'Bearer '.self::KEY])->assertOk();

        $this->assertStringContainsString('Duplicate webhook detected', $this->log);
        $this->assertLogIsClean();
    }

    public function test_a_stored_download_logs_no_address_and_clears_the_column(): void
    {
        Http::fake(['*' => Http::response('audio-bytes', 200, ['Content-Type' => 'audio/mpeg'])]);

        (new DownloadCallRecordingJob($this->cdr->id, self::URL))->handle();

        $this->assertNull($this->cdr->fresh()->recording_source_url);
        $this->assertLogIsClean();
    }

    public function test_a_refused_host_logs_no_address_and_keeps_the_column(): void
    {
        (new DownloadCallRecordingJob($this->cdr->id, 'https://example.com/address-marker.mp3'))->handle();

        $this->assertSame(self::URL, $this->cdr->fresh()->recording_source_url);
        $this->assertLogIsClean();
    }

    public function test_a_connection_error_is_logged_and_rethrown_by_class_name_only(): void
    {
        Http::fake(['*' => Http::failedConnection('cURL error 6: could not resolve host for '.self::URL)]);
        $job = new DownloadCallRecordingJob($this->cdr->id, self::URL);

        try {
            $job->handle();
            $this->fail('A connection error must throw, so the job is retried');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('ConnectionException', $e->getMessage());
            $this->assertStringNotContainsString('address-marker', $e->getMessage());
            $this->assertNull($e->getPrevious());
            $job->failed($e);
        }

        $this->assertSame(self::URL, $this->cdr->fresh()->recording_source_url);
        $this->assertStringContainsString('ConnectionException', $this->log);
        $this->assertLogIsClean();
    }

    private function assertLogIsClean(): void
    {
        $this->assertNotSame('', $this->log);
        $this->assertStringNotContainsString('address-marker', $this->log);
        $this->assertStringNotContainsString(self::SID, $this->log);
    }
}
