<?php

declare(strict_types=1);

namespace Tests\Feature\Voicemail;

use App\Enums\UserRole;
use App\Models\ConferenceRoom;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\User;
use App\Models\VoicemailMessage;
use App\Services\CloudonixClient\CloudonixSubscriberService;
use App\Services\Voicemail\VoicemailAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\TestCase;

/** The voicemail switch and the user of an extension, through the extension API (S-026, S-017). */
class ExtensionVoicemailApiTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
        Sanctum::actingAs(User::factory()->create([
            'organization_id' => $this->organization->id,
            'role' => UserRole::OWNER,
        ]));
        $this->mock(CloudonixSubscriberService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('syncToCloudnonix')->andReturn(['success' => true]);
            $mock->shouldReceive('unsyncFromCloudonix')->andReturn(true);
        });
    }

    private function extension(array $attributes = []): Extension
    {
        return Extension::factory()->create($attributes + ['organization_id' => $this->organization->id]);
    }

    public function test_voicemail_turned_on_comes_back_and_survives_another_change(): void
    {
        $extension = $this->extension();

        $this->putJson("/api/v1/extensions/{$extension->id}", ['voicemail_enabled' => true])->assertOk();
        $this->putJson("/api/v1/extensions/{$extension->id}", ['status' => 'inactive'])->assertOk();

        $this->getJson("/api/v1/extensions/{$extension->id}")
            ->assertOk()->assertJsonPath('data.voicemail_enabled', true);
    }

    public function test_voicemail_that_is_off_stays_off_after_another_change(): void
    {
        $extension = $this->extension();

        $this->putJson("/api/v1/extensions/{$extension->id}", ['status' => 'inactive'])->assertOk();

        $this->getJson("/api/v1/extensions/{$extension->id}")
            ->assertOk()->assertJsonPath('data.voicemail_enabled', false);
    }

    public function test_a_new_user_extension_has_voicemail_off(): void
    {
        $this->postJson('/api/v1/extensions', ['extension_number' => '1005', 'type' => 'user', 'status' => 'active'])
            ->assertCreated()->assertJsonPath('data.voicemail_enabled', false);
    }

    public function test_changing_a_user_extension_to_a_conference_removes_the_user_and_voicemail(): void
    {
        $user = User::factory()->create(['organization_id' => $this->organization->id]);
        $extension = $this->extension(['user_id' => $user->id, 'voicemail_enabled' => true]);
        $room = ConferenceRoom::factory()->create(['organization_id' => $this->organization->id]);

        $this->putJson("/api/v1/extensions/{$extension->id}", [
            'type' => 'conference',
            'configuration' => ['conference_room_id' => $room->id],
        ])
            ->assertOk()
            ->assertJsonPath('data.user_id', null)
            ->assertJsonPath('data.voicemail_enabled', false);
    }

    public function test_assigning_a_user_gives_them_the_messages_left_while_there_was_none(): void
    {
        $user = User::factory()->create(['organization_id' => $this->organization->id]);
        $extension = $this->extension();
        $message = VoicemailMessage::factory()->create([
            'organization_id' => $this->organization->id,
            'extension_id' => $extension->id,
        ]);

        $this->putJson("/api/v1/extensions/{$extension->id}", ['user_id' => $user->id])->assertOk();

        $this->assertDatabaseHas('voicemail_messages', ['id' => $message->id, 'left_for_user_id' => $user->id]);
    }

    public function test_the_former_user_does_not_get_access_back_when_the_type_returns_to_user(): void
    {
        $user = User::factory()->create(['organization_id' => $this->organization->id]);
        $extension = $this->extension(['user_id' => $user->id]);
        $message = $this->message($extension, $user);
        $room = ConferenceRoom::factory()->create(['organization_id' => $this->organization->id]);
        $url = "/api/v1/extensions/{$extension->id}";

        $this->putJson($url, ['type' => 'conference', 'configuration' => ['conference_room_id' => $room->id]])->assertOk();
        $this->putJson($url, ['type' => 'user'])->assertOk()->assertJsonPath('data.user_id', null);

        $this->assertReachable($user, []);
        $this->assertReachable(auth()->user(), [$message->id]);
    }

    public function test_a_user_reassigned_twice_keeps_only_their_own_messages(): void
    {
        [$u, $v] = User::factory()->count(2)->create([
            'organization_id' => $this->organization->id,
            'role' => UserRole::PBX_USER,
        ])->all();
        $extension = $this->extension();
        $url = "/api/v1/extensions/{$extension->id}";

        $this->putJson($url, ['user_id' => $u->id])->assertOk();
        $forU = $this->message($extension, $u);
        $this->putJson($url, ['user_id' => $v->id])->assertOk();
        $forV = $this->message($extension, $v);
        $this->assertReachable($u, []);
        $this->assertReachable($v, [$forV->id]);

        $this->putJson($url, ['user_id' => $u->id])->assertOk();

        $this->assertReachable($u, [$forU->id]);
        $this->assertReachable($v, []);
        $this->assertReachable(auth()->user(), []);
    }

    private function message(Extension $extension, User $leftFor): VoicemailMessage
    {
        return VoicemailMessage::factory()->create([
            'organization_id' => $this->organization->id,
            'extension_id' => $extension->id,
            'left_for_user_id' => $leftFor->id,
        ]);
    }

    /** @param  list<int>  $ids */
    private function assertReachable(User $user, array $ids): void
    {
        $this->assertEqualsCanonicalizing($ids, app(VoicemailAccess::class)->query($user)->pluck('id')->all());
    }
}
