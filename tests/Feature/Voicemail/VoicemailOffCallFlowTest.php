<?php

declare(strict_types=1);

namespace Tests\Feature\Voicemail;

use App\Enums\ExtensionType;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\User;
use App\Services\VoiceRouting\CallTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * With voicemail off, the call answers are exactly those from before voicemail existed.
 * Uses no voicemail class, so it also runs against the code without the feature.
 */
final class VoicemailOffCallFlowTest extends TestCase
{
    use RefreshDatabase;

    private const HEAD = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<Response>\n";

    private Organization $org;

    private CloudonixSettings $settings;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create(['status' => 'active']);
        $this->settings = CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id,
            'domain_name' => 'voicemail.example.com',
            'webhook_base_url' => 'https://opbx.example.com',
        ]);
        $this->userExtension('1001');
        $this->userExtension('1006');
    }

    private function userExtension(string $number, array $configuration = []): void
    {
        Extension::factory()->create([
            'organization_id' => $this->org->id,
            'user_id' => User::factory()->create(['organization_id' => $this->org->id])->id,
            'type' => ExtensionType::USER,
            'status' => 'active',
            'extension_number' => $number,
            'configuration' => $configuration,
        ]);
    }

    private function direct(string $to): string
    {
        return (string) $this->postJson('/api/voice/route', [
            'Domain' => 'voicemail.example.com',
            'From' => '1001',
            'To' => $to,
            'Direction' => 'subscriber',
            'Session' => 'session-off-1',
            'CallSid' => 'CA-off',
        ], ['Authorization' => 'Bearer '.$this->settings->domain_requests_api_key])->assertOk()->getContent();
    }

    private static function plainDial(string $number): string
    {
        return self::HEAD."  <Dial timeout=\"30\">\n    <Number>{$number}</Number>\n  </Dial>\n  <Hangup/>\n</Response>\n";
    }

    public function test_a_direct_call(): void
    {
        $this->assertSame(self::plainDial('1006'), $this->direct('1006'));
    }

    public function test_a_forwarded_call(): void
    {
        $this->userExtension('1008', ['forward_to' => '1006']);

        // The forwarded dial as develop writes it; no action, no pause.
        $this->assertSame(
            self::HEAD."  <Dial timeout=\"30\">\n    <Number>1006</Number>\n  </Dial>\n  <Hangup/>\n</Response>\n",
            $this->direct('1008'),
        );
    }

    public function test_a_transferred_call(): void
    {
        $url = app(CallTransferService::class)->transferUrl($this->org->id, '1001', '1006');
        $cxml = (string) $this->post(substr($url, strlen('https://opbx.example.com')), ['Session' => 'session-off-1'])->getContent();

        $this->assertSame(
            self::HEAD."  <Dial timeout=\"30\" action=\"SIGNED\">\n    <Number>1006</Number>\n  </Dial>\n  <Pause length=\"3\"/>\n  <Hangup/>\n</Response>\n",
            preg_replace('~action="https://opbx\.example\.com/api/callbacks/voice/transfer-result\?[^"]+"~', 'action="SIGNED"', $cxml),
        );
    }
}
