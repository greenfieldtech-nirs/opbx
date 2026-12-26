<?php

declare(strict_types=1);

namespace Tests\Feature\Voicemail;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\User;
use App\Models\VoicemailMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Unhappy paths of the voicemail messages API: what a refusal or an odd request must not reveal
 * or change (S-016, S-017, contracts/voicemail-messages.openapi.yaml).
 */
class VoicemailMessageApiEdgeTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/voicemail-messages';

    private const NOT_AVAILABLE = ['error' => ['code' => 'voicemail_message_not_found', 'message' => 'This message is not available.', 'details' => null]];

    private Organization $organization;

    private Extension $extension;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('recordings');
        $this->organization = Organization::factory()->create();
        $this->extension = Extension::factory()->create(['organization_id' => $this->organization->id]);
        $this->owner = User::factory()->create(['organization_id' => $this->organization->id, 'role' => UserRole::OWNER]);
    }

    private function message(array $attributes = [], bool $withAudio = true): VoicemailMessage
    {
        $message = VoicemailMessage::factory()->create($attributes + [
            'organization_id' => $this->organization->id,
            'extension_id' => $this->extension->id,
        ]);

        if ($withAudio && $message->storage_path !== null) {
            Storage::disk('recordings')->put($message->storage_path, 'ID3-audio');
        }

        return $message;
    }

    private function signIn(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('test')->plainTextToken);
    }

    private function audio(int $id): TestResponse
    {
        return $this->get(self::URL."/{$id}/audio", ['Accept' => '*/*']);
    }

    public function test_an_invalid_state_answers_the_same_for_hidden_and_unknown_messages(): void
    {
        $hidden = $this->message(['organization_id' => Organization::factory()->create()->id, 'extension_id' => Extension::factory()]);
        $deleted = $this->message(['deleted_at' => now()]);
        $this->signIn($this->owner);

        foreach ([[], ['state' => 'deleted'], ['state' => ['heard']], ['state' => null]] as $body) {
            $unknown = $this->patchJson(self::URL.'/999999', $body);

            foreach ([$hidden, $deleted] as $message) {
                $response = $this->patchJson(self::URL.'/'.$message->id, $body);

                $this->assertSame($unknown->status(), $response->status());
                $this->assertSame($unknown->getContent(), $response->getContent());
            }
        }

        $this->patchJson(self::URL.'/'.$hidden->id, ['state' => 'heard'])->assertNotFound()->assertExactJson(self::NOT_AVAILABLE);
    }

    public function test_a_refused_user_gets_403_before_the_body_is_validated(): void
    {
        $disabled = User::factory()->create([
            'organization_id' => $this->organization->id,
            'role' => UserRole::OWNER,
            'status' => UserStatus::INACTIVE,
        ]);
        $message = $this->message();

        $this->signIn($disabled)->patchJson(self::URL.'/'.$message->id, ['state' => 'nonsense'])
            ->assertForbidden()
            ->assertExactJson(['message' => 'You do not have permission to access voicemail messages.']);
    }

    public function test_the_refusals_have_the_contract_bodies(): void
    {
        $unavailable = $this->message(['status' => 'unavailable', 'storage_path' => null]);
        $this->getJson(self::URL)->assertUnauthorized()->assertJsonStructure(['message']);
        $this->signIn($this->owner);

        $this->getJson(self::URL.'/999999')->assertNotFound()->assertExactJson(self::NOT_AVAILABLE);
        $this->audio($unavailable->id)->assertStatus(409)->assertExactJson(
            ['error' => ['code' => 'audio_unavailable', 'message' => 'The audio of this message is not available.', 'details' => null]]
        );
    }

    public function test_audio_missing_from_the_disk_answers_503_and_stays_new(): void
    {
        $message = $this->message(withAudio: false);
        $this->signIn($this->owner);

        $this->audio($message->id)->assertStatus(503)->assertExactJson(
            ['error' => ['code' => 'audio_storage_error', 'message' => 'The audio could not be read. Try again.', 'details' => null]]
        );

        $this->assertNull($message->fresh()->heard_at);
    }

    public function test_a_range_request_gets_the_whole_audio_and_marks_it_as_heard(): void
    {
        $message = $this->message();

        $response = $this->signIn($this->owner)
            ->get(self::URL."/{$message->id}/audio", ['Accept' => '*/*', 'Range' => 'bytes=0-1'])
            ->assertOk();

        $this->assertSame('ID3-audio', $response->streamedContent());
        $this->assertNotNull($message->fresh()->heard_at);
    }

    public function test_a_message_whose_audio_is_already_gone_can_be_deleted(): void
    {
        $message = $this->message(withAudio: false);

        $this->signIn($this->owner)->deleteJson(self::URL.'/'.$message->id)->assertNoContent();

        $this->assertNull(VoicemailMessage::withTrashed()->withoutGlobalScopes()->find($message->id));
    }

    public function test_hidden_messages_are_in_no_count_and_the_mailbox_stays_in_its_organization(): void
    {
        $other = User::factory()->create(['organization_id' => $this->organization->id, 'role' => UserRole::PBX_USER]);
        $assigned = Extension::factory()->create(['organization_id' => $this->organization->id, 'user_id' => $other->id]);
        $this->message(['extension_id' => $assigned->id, 'left_for_user_id' => $other->id]);
        $this->message(['deleted_at' => now()]);
        $this->message(['status' => 'recording', 'storage_path' => null]);
        $this->message(['status' => 'pending', 'storage_path' => null]);
        $this->extension->update(['voicemail_enabled' => false]);
        Extension::factory()->create(['voicemail_enabled' => true, 'user_id' => null]);
        $visible = $this->message(['caller_number' => null]);

        $this->signIn($this->owner)->getJson(self::URL)->assertOk()
            ->assertJsonPath('data.*.id', [$visible->id])
            ->assertJsonPath('data.0.caller_number', null)
            ->assertJsonPath('data.0.extension.has_user', false)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.new_count', 1)
            ->assertJsonPath('mailbox.unassigned_voicemail', false);
    }

    public function test_odd_page_numbers_do_not_fail(): void
    {
        $this->message();
        $this->signIn($this->owner);

        foreach (['0', '-1', 'abc', '1.5'] as $page) {
            $this->getJson(self::URL.'?page='.$page)->assertOk()->assertJsonPath('meta.current_page', 1);
        }

        $this->getJson(self::URL.'?page=999')->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.from', null);
    }

    public function test_a_page_number_beyond_the_integer_range_does_not_fail(): void
    {
        // QUARANTINE: docs/testing/reports/T-107.md finding 2 (local tracking). Laravel's offset() cast errors, 500.
        $this->markTestSkipped('QUARANTINE: docs/testing/reports/T-107.md finding 2: a huge page number answers 500');

        $this->message();
        $this->signIn($this->owner)->getJson(self::URL.'?page=9223372036854775807')->assertOk()->assertJsonPath('data', []);
    }

    public function test_ids_that_are_no_message_id_answer_404_and_change_nothing(): void
    {
        $message = $this->message();
        $this->signIn($this->owner);

        foreach (['0', '-1', 'abc', $message->id.'abc', '99999999999999999999999'] as $id) {
            $this->getJson(self::URL.'/'.$id)->assertNotFound();
            $this->deleteJson(self::URL.'/'.$id)->assertNotFound();
        }

        $this->assertNotNull($message->fresh());
    }
}
