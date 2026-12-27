<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Enums\ExtensionType;
use App\Enums\VoicemailStatus;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\User;
use App\Models\VoicemailMessage;
use App\Scopes\OrganizationScope;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class VoicemailMessageTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_second_row_for_one_organization_and_session_token_is_refused(): void
    {
        $first = VoicemailMessage::factory()->create(['session_token' => 'session-1']);

        $this->expectException(UniqueConstraintViolationException::class);
        VoicemailMessage::factory()->create([
            'organization_id' => $first->organization_id,
            'session_token' => 'session-1',
        ]);
    }

    public function test_a_deleted_message_still_holds_its_session_token(): void
    {
        $first = VoicemailMessage::factory()->create(['session_token' => 'session-1']);
        $first->delete();

        $this->assertSoftDeleted($first);
        $this->expectException(UniqueConstraintViolationException::class);
        VoicemailMessage::factory()->create([
            'organization_id' => $first->organization_id,
            'session_token' => 'session-1',
        ]);
    }

    public function test_the_same_session_token_is_accepted_in_another_organization(): void
    {
        VoicemailMessage::factory()->count(2)->create(['session_token' => 'session-1']);

        $this->assertDatabaseCount('voicemail_messages', 2);
    }

    public function test_queries_return_only_the_signed_in_users_organization(): void
    {
        $own = VoicemailMessage::factory()->create();
        VoicemailMessage::factory()->create();

        $this->actingAs(User::factory()->create(['organization_id' => $own->organization_id]));

        $this->assertSame([$own->id], VoicemailMessage::pluck('id')->all());
    }

    public function test_queries_return_nothing_without_a_user_unless_the_scope_is_bypassed(): void
    {
        VoicemailMessage::factory()->create();

        $this->assertSame(0, VoicemailMessage::count());
        $this->assertSame(1, OrganizationScope::bypass(fn () => VoicemailMessage::count()));
    }

    public function test_attributes_are_cast(): void
    {
        $id = VoicemailMessage::factory()->create([
            'heard_at' => '2026-01-02 03:04:05',
            'email_settled_at' => '2026-01-02 03:05:00',
            'email_attempts' => 2,
        ])->id;

        $message = OrganizationScope::bypass(fn () => VoicemailMessage::findOrFail($id));

        $this->assertSame(VoicemailStatus::AVAILABLE, $message->status);
        $this->assertSame(12, $message->duration_seconds);
        $this->assertSame(2, $message->email_attempts);
        $this->assertInstanceOf(Carbon::class, $message->heard_at);
        $this->assertInstanceOf(Carbon::class, $message->email_settled_at);
    }

    public function test_the_recording_address_is_hidden_from_arrays_and_json(): void
    {
        $message = VoicemailMessage::factory()->pending()->create();

        $this->assertArrayNotHasKey('source_url', $message->toArray());
        $this->assertStringNotContainsString('recordings.example.com', $message->toJson());
    }

    public function test_deleting_the_user_leaves_left_for_user_id_unchanged(): void
    {
        $user = User::factory()->create();
        $message = VoicemailMessage::factory()->create([
            'organization_id' => $user->organization_id,
            'left_for_user_id' => $user->id,
        ]);

        $user->delete();

        $this->assertModelMissing($user);
        $this->assertDatabaseHas('voicemail_messages', ['id' => $message->id, 'left_for_user_id' => $user->id]);
    }

    public function test_deleting_the_extension_soft_deletes_the_row_without_an_extension(): void
    {
        $message = VoicemailMessage::factory()->create(['left_for_user_id' => 7]);

        OrganizationScope::bypass(fn () => Extension::findOrFail($message->extension_id)->delete());

        // The row stays until voicemail:cleanup has removed its audio.
        $this->assertSoftDeleted('voicemail_messages', [
            'id' => $message->id,
            'extension_id' => null,
            'left_for_user_id' => 7,
        ]);
    }

    public function test_changing_the_extension_type_leaves_the_message_unchanged(): void
    {
        $message = VoicemailMessage::factory()->create(['left_for_user_id' => 7]);

        OrganizationScope::bypass(
            fn () => Extension::findOrFail($message->extension_id)->update(['type' => ExtensionType::CONFERENCE])
        );

        $this->assertDatabaseHas('voicemail_messages', [
            'id' => $message->id,
            'extension_id' => $message->extension_id,
            'left_for_user_id' => 7,
        ]);
    }

    public function test_really_deleting_the_organization_removes_its_messages(): void
    {
        $message = VoicemailMessage::factory()->create();

        Organization::findOrFail($message->organization_id)->forceDelete();

        $this->assertDatabaseMissing('voicemail_messages', ['id' => $message->id]);
    }
}
