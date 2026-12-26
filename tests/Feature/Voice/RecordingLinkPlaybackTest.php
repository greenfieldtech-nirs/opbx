<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\UserRole;
use App\Http\Controllers\Api\RecordingsController;
use App\Models\CallQueue;
use App\Models\DidNumber;
use App\Models\IvrMenu;
use App\Models\Organization;
use App\Models\Recording;
use App\Models\User;
use App\Services\VoiceRouting\Strategies\IvrRoutingStrategy;
use App\Services\VoiceRouting\Strategies\QueueRoutingStrategy;
use DOMDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Files the application stores still play through the link a menu or a queue hands out. */
final class RecordingLinkPlaybackTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organization = Organization::factory()->create();
        Storage::fake('recordings');
    }

    /** @return array<string, array{0: string}> */
    public static function uploadedNames(): array
    {
        return [
            'spaces' => ['My office greeting.wav'],
            'accents' => ['Héllo wörld.wav'],
            'non-latin' => ['こんにちは.wav'],
            'dots inside' => ['greeting.v1.2.final.wav'],
        ];
    }

    #[DataProvider('uploadedNames')]
    public function test_uploaded_file_plays_in_a_menu(string $originalName): void
    {
        Queue::fake();
        Sanctum::actingAs(User::factory()->create([
            'organization_id' => $this->organization->id,
            'role' => UserRole::OWNER,
        ]));
        $this->postJson('/api/v1/recordings', [
            'name' => 'Greeting',
            'type' => 'upload',
            'file' => new UploadedFile(base_path('tests/fixtures/sample.wav'), $originalName, 'audio/wav', null, true),
        ])->assertCreated();

        $storedName = Recording::query()->withoutGlobalScopes()->sole()->file_path;

        $this->assertPlays($this->menuXml($storedName), file_get_contents(base_path('tests/fixtures/sample.wav')));
    }

    /** @return array<string, array{0: string}> */
    public static function plainNames(): array
    {
        return [
            'spaces' => ['old greeting.mp3'],
            'unicode' => ['ברוכים.mp3'],
            'dots inside' => ['a..b.v1.2.mp3'],
            'leading dot' => ['.hidden.mp3'],
        ];
    }

    #[DataProvider('plainNames')]
    public function test_plain_file_name_is_served(string $name): void
    {
        Storage::disk('recordings')->put("{$this->organization->id}/{$name}", 'audio');
        $expires = time() + 60;
        $signature = RecordingsController::generateSignature("{$this->organization->id}/{$name}", $expires);

        $response = $this->get("/api/storage/recordings/{$this->organization->id}/".rawurlencode($name)."?expires={$expires}&sig={$signature}");

        $this->assertSame('audio', $response->assertOk()->getContent());
    }

    public function test_queue_plays_an_uploaded_recording(): void
    {
        [$queue, $recording] = $this->queueFor('AbC12345_hold.mp3');
        Storage::disk('recordings')->put("{$this->organization->id}/{$recording->file_path}", 'whole file');

        $this->assertPlays($this->holdXml($queue), 'whole file');
    }

    public function test_queue_plays_each_hold_music_segment(): void
    {
        [$queue, $recording] = $this->queueFor('AbC12345_hold.mp3');
        $segments = [];
        foreach (['000', '001'] as $name) {
            $segments[] = $path = "{$this->organization->id}/moh-segments/{$recording->id}/{$name}.mp3";
            Storage::disk('recordings')->put($path, "segment {$name}");
        }
        Redis::setex("moh:segments:{$recording->id}", 60, json_encode($segments));

        $this->assertPlays($this->holdXml($queue, 0), 'segment 000');
        $this->assertPlays($this->holdXml($queue, 1), 'segment 001');

        Redis::del("moh:segments:{$recording->id}");
    }

    public function test_queue_with_an_unlinkable_segment_goes_on_without_a_file(): void
    {
        [$queue, $recording] = $this->queueFor('AbC12345_hold.mp3');
        Redis::setex("moh:segments:{$recording->id}", 60, json_encode(["{$this->organization->id}/call-recordings/1.mp3"]));

        $document = $this->parse($this->holdXml($queue));

        $this->assertSame(0, $document->getElementsByTagName('Play')->length);
        $this->assertSame(1, $document->getElementsByTagName('Say')->length);
        $this->assertSame(1, $document->getElementsByTagName('Redirect')->length);

        Redis::del("moh:segments:{$recording->id}");
    }

    public function test_menu_with_an_unlinkable_path_is_a_valid_document(): void
    {
        $document = $this->parse($this->menuXml('voicemail/1.mp3'));

        $this->assertSame(0, $document->getElementsByTagName('Play')->length);
        $this->assertSame(1, $document->getElementsByTagName('Gather')->length);
        $this->assertGreaterThan(0, $document->getElementsByTagName('Say')->length);
    }

    private function assertPlays(string $xml, string $content): void
    {
        $plays = $this->parse($xml)->getElementsByTagName('Play');
        $this->assertGreaterThan(0, $plays->length, $xml);
        $url = trim($plays->item(0)->textContent);
        $this->assertStringContainsString('/api/storage/recordings/', $url);

        $this->assertSame($content, $this->get($url)->assertOk()->getContent());
    }

    private function parse(string $xml): DOMDocument
    {
        $document = new DOMDocument;
        $this->assertTrue($document->loadXML($xml), $xml);
        $this->assertSame('Response', $document->documentElement->nodeName);

        return $document;
    }

    /** @return array{0: CallQueue, 1: Recording} */
    private function queueFor(string $filePath): array
    {
        $recording = Recording::factory()->create([
            'organization_id' => $this->organization->id,
            'file_path' => $filePath,
        ]);
        Redis::del("moh:segments:{$recording->id}");

        return [CallQueue::factory()->create([
            'organization_id' => $this->organization->id,
            'moh_recording_id' => $recording->id,
        ]), $recording];
    }

    private function holdXml(CallQueue $queue, int $mohIdx = 0): string
    {
        return (string) app(QueueRoutingStrategy::class)
            ->holdResponse($this->voiceRequest(), $queue, 'CA-recording-link', null, $mohIdx)
            ->getContent();
    }

    private function menuXml(string $audioPath): string
    {
        $menu = IvrMenu::factory()->active()->create([
            'organization_id' => $this->organization->id,
            'audio_file_path' => $audioPath,
            'tts_text' => null,
        ]);

        return (string) app(IvrRoutingStrategy::class)
            ->route($this->voiceRequest(), new DidNumber, ['ivr_menu' => $menu])
            ->getContent();
    }

    private function voiceRequest(): Request
    {
        return Request::create('http://localhost/voice/route', 'POST', [
            'CallSid' => 'CA-recording-link',
            'From' => '+15550001',
            'To' => '+15550002',
            '_organization_id' => $this->organization->id,
        ]);
    }
}
