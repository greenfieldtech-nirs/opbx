<?php

declare(strict_types=1);

namespace Tests\Feature\Voicemail;

use App\Models\CloudonixSettings;
use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * The voice request log masks recording fields in any key spelling and keeps the call id readable.
 */
final class RecordingFieldLogMaskingTest extends TestCase
{
    use RefreshDatabase;

    private const ADDRESS = 'https://recordings.example.com/RE-private/message.mp3';

    /** @var array<int, array<string, mixed>> */
    private array $payloads = [];

    private string $log = '';

    protected function setUp(): void
    {
        parent::setUp();

        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->log .= str_replace('\/', '/', $event->message.json_encode($event->context));
            if ($event->message === 'Voice app request received') {
                $this->payloads[] = $event->context['payload'];
            }
        });
    }

    private static function body(): array
    {
        $fields = [
            'RecordingURL' => self::ADDRESS,
            'recording_url' => self::ADDRESS,
            'Recording-Sid' => 'RE-private',
            'recordingSid' => 'RE-private',
            'rawRecordings' => [self::ADDRESS],
            'raw_recordings' => self::ADDRESS,
            'recordings' => ['RE-private'],
            'appCallData' => ['cxml' => self::ADDRESS, 'nested' => ['call_id' => 'RE-private']],
            'app_call_data' => self::ADDRESS,
        ];

        return $fields + ['CallSid' => 'CA-readable', 'SessionData' => ['profile' => $fields]];
    }

    private function assertMasked(): void
    {
        $this->assertCount(1, $this->payloads);
        $this->assertSame('CA-readable', $this->payloads[0]['CallSid']);
        $this->assertSame('***', $this->payloads[0]['SessionData']['profile']['appCallData']['nested']['call_id']);
        $this->assertStringNotContainsString('recordings.example.com', $this->log);
        $this->assertStringNotContainsString('RE-private', $this->log);
    }

    public function test_recorded_notice_in_body_and_query(): void
    {
        $this->postJson('/api/callbacks/voice/voicemail-recorded?'.http_build_query(self::body()), self::body())->assertOk();

        $this->assertMasked();
    }

    public function test_voice_route_request(): void
    {
        $org = Organization::factory()->create(['status' => 'active']);
        $settings = CloudonixSettings::factory()->create(['organization_id' => $org->id, 'domain_name' => 'voicemail.example.com']);

        $this->postJson('/api/voice/route', self::body() + [
            'Domain' => 'voicemail.example.com',
            'From' => '1001',
            'To' => '1005',
            'Direction' => 'subscriber',
        ], ['Authorization' => 'Bearer '.$settings->domain_requests_api_key])->assertOk();

        $this->assertMasked();
    }
}
