<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Http\Controllers\Api\RecordingsController;
use App\Models\CallQueue;
use App\Models\DidNumber;
use App\Models\IvrMenu;
use App\Models\Organization;
use App\Models\Recording;
use App\Services\VoiceRouting\Strategies\IvrRoutingStrategy;
use App\Services\VoiceRouting\Strategies\QueueRoutingStrategy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Recording links are made and served for uploaded recordings and hold-music segments. */
final class RecordingLinkTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URL = 'http://localhost';

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organization = Organization::factory()->create();
    }

    /**
     * Path inside the organization's folder: as requested in the URL, and as it is signed.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function refusedPaths(): array
    {
        $plain = fn (string $path): array => [$path, $path];

        return [
            'voicemail folder' => $plain('voicemail/1.mp3'),
            'call recordings folder' => $plain('call-recordings/1.mp3'),
            'other folder, encoded separator' => ['call-recordings%2F1.mp3', 'call-recordings/1.mp3'],
            'parent part' => $plain('../2/call-recordings/1.mp3'),
            'parent part, encoded' => ['%2E%2E%2F2%2Fcall-recordings%2F1.mp3', '../2/call-recordings/1.mp3'],
            'parent part after segments' => $plain('moh-segments/../call-recordings/1.mp3'),
            'current part' => $plain('moh-segments/./1.mp3'),
            'empty part' => $plain('moh-segments//1.mp3'),
            'leading slash' => ['%2Fcall-recordings%2F1.mp3', '/call-recordings/1.mp3'],
            'backslash' => ['moh-segments%5C..%5Ccall-recordings%5C1.mp3', 'moh-segments\\..\\call-recordings\\1.mp3'],
        ];
    }

    #[DataProvider('refusedPaths')]
    public function test_signed_request_for_another_path_is_refused_without_reading_storage(string $requested, string $signed): void
    {
        Storage::shouldReceive('disk')->never();

        $this->getSigned($requested, $signed)->assertForbidden();
    }

    #[DataProvider('refusedPaths')]
    public function test_no_link_is_made_for_another_path(string $requested, string $signed): void
    {
        $this->assertNull(RecordingsController::generateSignedRecordingUrl(self::BASE_URL, $this->organization->id, $signed));
    }

    public function test_twice_encoded_path_stays_a_literal_file_name(): void
    {
        Storage::fake('recordings');
        Storage::fake('public');
        Storage::disk('recordings')->put("{$this->organization->id}/call-recordings/1.mp3", 'audio');

        $response = $this->getSigned('call-recordings%252F1.mp3', 'call-recordings%2F1.mp3');

        $this->assertFalse($response->isSuccessful());
    }

    /** @return array<string, array{0: string}> */
    public static function allowedPaths(): array
    {
        return [
            'uploaded recording' => ['AbC12345_welcome.mp3'],
            'hold-music segment' => ['moh-segments/7/000.mp3'],
        ];
    }

    #[DataProvider('allowedPaths')]
    public function test_link_to_an_allowed_path_serves_the_file(string $path): void
    {
        Storage::fake('recordings');
        Storage::disk('recordings')->put("{$this->organization->id}/{$path}", 'audio');

        $url = RecordingsController::generateSignedRecordingUrl(self::BASE_URL, $this->organization->id, $path);

        $this->assertSame('audio', $this->get($url)->assertOk()->getContent());
    }

    public function test_menu_with_an_uploaded_recording_plays_it(): void
    {
        $xml = $this->menuXml('AbC12345_welcome.mp3', null);

        $this->assertStringContainsString('AbC12345_welcome.mp3', $xml);
        $this->assertStringContainsString('<Play', $xml);
    }

    public function test_menu_with_another_path_says_its_text_instead(): void
    {
        $xml = $this->menuXml('call-recordings/1.mp3', 'Press one for sales');

        $this->assertStringNotContainsString('<Play', $xml);
        $this->assertStringContainsString('Press one for sales', $xml);
        $this->assertStringContainsString('<Gather', $xml);
    }

    public function test_menu_with_another_path_and_no_text_says_the_default_prompt(): void
    {
        $xml = $this->menuXml('call-recordings/1.mp3', null);

        $this->assertStringNotContainsString('<Play', $xml);
        $this->assertStringContainsString('Please enter the number', $xml);
        $this->assertStringContainsString('<Gather', $xml);
    }

    public function test_queue_hold_with_another_path_goes_on_without_a_file(): void
    {
        $recording = Recording::factory()->create([
            'organization_id' => $this->organization->id,
            'file_path' => 'call-recordings/1.mp3',
        ]);
        Redis::del("moh:segments:{$recording->id}");
        $queue = CallQueue::factory()->create([
            'organization_id' => $this->organization->id,
            'moh_recording_id' => $recording->id,
        ]);

        $xml = (string) app(QueueRoutingStrategy::class)
            ->holdResponse($this->voiceRequest(), $queue, 'CA-recording-link')
            ->getContent();

        $this->assertStringNotContainsString('<Play', $xml);
        $this->assertStringContainsString('Please hold the line.', $xml);
        $this->assertStringContainsString('<Redirect', $xml);
    }

    private function getSigned(string $requested, string $signed): TestResponse
    {
        $expires = time() + 60;
        $signature = RecordingsController::generateSignature("{$this->organization->id}/{$signed}", $expires);

        return $this->get("/api/storage/recordings/{$this->organization->id}/{$requested}?expires={$expires}&sig={$signature}");
    }

    private function menuXml(string $audioPath, ?string $text): string
    {
        $menu = IvrMenu::factory()->active()->create([
            'organization_id' => $this->organization->id,
            'audio_file_path' => $audioPath,
            'tts_text' => $text,
        ]);

        return (string) app(IvrRoutingStrategy::class)
            ->route($this->voiceRequest(), new DidNumber, ['ivr_menu' => $menu])
            ->getContent();
    }

    private function voiceRequest(): Request
    {
        return Request::create('/voice/route', 'POST', [
            'CallSid' => 'CA-recording-link',
            'From' => '+15550001',
            'To' => '+15550002',
            '_organization_id' => $this->organization->id,
        ]);
    }
}
