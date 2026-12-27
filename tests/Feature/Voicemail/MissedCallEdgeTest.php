<?php

declare(strict_types=1);

namespace Tests\Feature\Voicemail;

use App\Enums\ExtensionType;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\User;
use App\Models\VoicemailMessage;
use App\Services\Voicemail\VoicemailCallbackUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use SimpleXMLElement;
use Tests\TestCase;

/**
 * Dial results with missing or odd fields, the mailbox user at greeting time, and tenant separation.
 */
final class MissedCallEdgeTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URL = 'https://opbx.example.com';

    private function extension(array $attributes = []): Extension
    {
        $org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create(['organization_id' => $org->id, 'webhook_base_url' => self::BASE_URL]);

        return Extension::factory()->create($attributes + [
            'organization_id' => $org->id,
            'user_id' => User::factory()->create(['organization_id' => $org->id])->id,
            'type' => ExtensionType::USER,
            'status' => 'active',
            'extension_number' => '1005',
            'voicemail_enabled' => true,
            'configuration' => [],
        ]);
    }

    private function url(Extension $extension): string
    {
        return app(VoicemailCallbackUrl::class)->dialResult($extension, 'session-edge-1');
    }

    /** @return array<int, string> */
    private function report(string $url, array $body): array
    {
        $response = $this->postJson(substr($url, strlen(self::BASE_URL)), $body)->assertOk();

        $verbs = [];
        foreach ((new SimpleXMLElement($response->getContent()))->children() as $verb) {
            $verbs[] = $verb->getName();
        }

        return $verbs;
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function missed(): array
    {
        return [
            'no status and no media field' => [[]],
            'empty status' => [['DialCallStatus' => '']],
            'unknown status without media field' => [['DialCallStatus' => 'something-new']],
            'canceled without media field' => [['DialCallStatus' => 'canceled']],
            'other letter case' => [['DialCallStatus' => 'Completed']],
            'only CallStatus, unanswered' => [['CallStatus' => 'failed']],
            'media field not a number' => [['DialCallStatus' => 'completed', 'DialMediaDuration' => 'n/a']],
        ];
    }

    #[DataProvider('missed')]
    public function test_an_unclear_result_still_gets_the_greeting(array $body): void
    {
        $this->assertSame(['Say', 'Record', 'Hangup'], $this->report($this->url($this->extension()), $body));
    }

    public function test_only_call_status_answered_is_hung_up(): void
    {
        $this->assertSame(['Hangup'], $this->report($this->url($this->extension()), ['CallStatus' => 'completed']));
    }

    public function test_the_user_is_the_one_on_the_row_not_on_the_earlier_object(): void
    {
        $extension = $this->extension();
        $url = $this->url($extension);
        $newUser = User::factory()->create(['organization_id' => $extension->organization_id]);
        Extension::withoutGlobalScopes()->whereKey($extension->id)->toBase()->update(['user_id' => $newUser->id]);

        $this->report($url, []);

        $this->assertNotSame($newUser->id, $extension->user_id);
        $this->assertSame($newUser->id, VoicemailMessage::withoutGlobalScopes()->firstOrFail()->left_for_user_id);
    }

    public function test_an_extension_without_a_user_gets_a_recording_row_without_a_user(): void
    {
        $this->report($this->url($this->extension(['user_id' => null])), []);

        $message = VoicemailMessage::withoutGlobalScopes()->firstOrFail();
        $this->assertNull($message->left_for_user_id);
        $this->assertSame('recording', $message->status->value);
    }

    public function test_two_organizations_with_the_same_session_token_get_their_own_row(): void
    {
        $first = $this->extension();
        $second = $this->extension();

        $this->assertSame(['Say', 'Record', 'Hangup'], $this->report($this->url($first), []));
        $this->assertSame(['Say', 'Record', 'Hangup'], $this->report($this->url($second), []));

        $this->assertEqualsCanonicalizing(
            [[$first->organization_id, $first->id], [$second->organization_id, $second->id]],
            VoicemailMessage::withoutGlobalScopes()->get()->map(fn ($m) => [$m->organization_id, $m->extension_id])->all(),
        );
    }
}
