<?php

declare(strict_types=1);

namespace Tests\Feature\Voicemail;

use App\Enums\ExtensionType;
use App\Enums\GrantableResource;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Api\VoicemailMessageController;
use App\Http\Middleware\ApplyOperateAsOrganization;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\User;
use App\Models\VoicemailMessage;
use App\Services\ApiKeyService;
use App\Services\EmbedTokenService;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The voicemail messages API (S-016, S-017, SR-28, SR-29, SR-36, SR-41). Requests carry a real
 * token and go through the whole middleware stack.
 */
class VoicemailMessageApiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/voicemail-messages';

    private const AUDIO = 'ID3-voicemail-audio';

    private const OPERATIONS = ['show', 'heard', 'new', 'audio', 'delete'];

    private Organization $organization;

    private Extension $extension;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('recordings');
        $this->organization = Organization::factory()->create();
        $this->extension = $this->createExtension(['extension_number' => '1005']);
    }

    private function createExtension(array $attributes = []): Extension
    {
        return Extension::factory()->create($attributes + ['organization_id' => $this->organization->id]);
    }

    private function user(UserRole $role = UserRole::PBX_USER, array $attributes = []): User
    {
        return User::factory()->create($attributes + ['organization_id' => $this->organization->id, 'role' => $role]);
    }

    private function assign(?User $user): void
    {
        $this->extension->update(['user_id' => $user?->id]);
    }

    private function message(?User $leftFor = null, array $attributes = []): VoicemailMessage
    {
        $message = VoicemailMessage::factory()->create($attributes + [
            'organization_id' => $this->organization->id,
            'extension_id' => $this->extension->id,
            'left_for_user_id' => $leftFor?->id,
        ]);

        return $this->withStoredAudio($message);
    }

    private function withStoredAudio(VoicemailMessage $message): VoicemailMessage
    {
        if ($message->storage_path !== null) {
            Storage::disk('recordings')->put($message->storage_path, self::AUDIO);
        }

        return $message;
    }

    private function withBearer(string $token): static
    {
        // Guards keep the resolved principal between two requests of one test.
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    private function signIn(User $user): static
    {
        return $this->withBearer($user->createToken('test')->plainTextToken);
    }

    private function operate(string $operation, int|string $id): TestResponse
    {
        $url = self::URL.'/'.$id;

        return match ($operation) {
            'list' => $this->getJson(self::URL),
            'show' => $this->getJson($url),
            'heard', 'new' => $this->patchJson($url, ['state' => $operation]),
            'audio' => $this->get($url.'/audio', ['Accept' => '*/*']),
            'delete' => $this->deleteJson($url),
        };
    }

    /** @return list<int> */
    private function listedIds(): array
    {
        return $this->operate('list', 0)->assertOk()->json('data.*.id');
    }

    private function assertAllOperationsWork(User $user, VoicemailMessage $message): void
    {
        $this->signIn($user);
        $this->assertContains($message->id, $this->listedIds());
        $this->operate('show', $message->id)->assertOk()->assertJsonPath('data.state', 'new');
        $this->operate('heard', $message->id)->assertOk()->assertJsonPath('data.state', 'heard');
        $this->assertNotNull($message->fresh()->heard_at);
        $this->operate('new', $message->id)->assertOk()->assertJsonPath('data.state', 'new');
        $this->assertNull($message->fresh()->heard_at);

        $audio = $this->operate('audio', $message->id)->assertOk();
        $this->assertSame(self::AUDIO, $audio->streamedContent());
        $this->assertNotNull($message->fresh()->heard_at);

        $this->operate('delete', $message->id)->assertNoContent();
        $this->assertNull(VoicemailMessage::withTrashed()->withoutGlobalScopes()->find($message->id));
        Storage::disk('recordings')->assertMissing($message->storage_path);
        $this->operate('delete', $message->id)->assertNotFound();
        $this->operate('audio', $message->id)->assertNotFound();
        $this->assertNotContains($message->id, $this->listedIds());
    }

    /** Every operation answers the body an unknown id gets, and nothing changes. */
    private function assertNotAvailable(User $user, VoicemailMessage $message): void
    {
        $this->signIn($user);
        $before = VoicemailMessage::withTrashed()->withoutGlobalScopes()->find($message->id)->getAttributes();

        $this->assertNotContains($message->id, $this->listedIds());

        foreach (self::OPERATIONS as $operation) {
            $unknown = $this->operate($operation, 999999)->assertNotFound()->getContent();
            $response = $this->operate($operation, $message->id)->assertNotFound();

            $this->assertSame($unknown, $response->getContent(), $operation);
        }

        $this->assertSame($before, VoicemailMessage::withTrashed()->withoutGlobalScopes()->find($message->id)->getAttributes());

        if ($message->storage_path !== null) {
            Storage::disk('recordings')->assertExists($message->storage_path);
        }
    }

    private function assertEveryOperationRefused(int $status, VoicemailMessage $message, array $headers = []): void
    {
        $this->withHeaders($headers);

        foreach (['list', ...self::OPERATIONS] as $operation) {
            $response = $this->operate($operation, $message->id)->assertStatus($status);

            $this->assertStringNotContainsString(self::AUDIO, (string) $response->getContent(), $operation);
        }

        $stored = VoicemailMessage::withoutGlobalScopes()->findOrFail($message->id);
        $this->assertNull($stored->heard_at);
        $this->assertNull($stored->deleted_at);
        Storage::disk('recordings')->assertExists($message->storage_path);
    }

    public static function everyRole(): array
    {
        return array_combine(
            array_column(UserRole::cases(), 'value'),
            array_map(fn (UserRole $role): array => [$role], UserRole::cases()),
        );
    }

    #[DataProvider('everyRole')]
    public function test_the_extension_user_can_use_every_operation_in_any_role(UserRole $role): void
    {
        $user = $this->user($role);
        $this->assign($user);

        $this->assertAllOperationsWork($user, $this->message($user));
    }

    #[DataProvider('everyRole')]
    public function test_another_user_gets_the_unknown_answer_in_any_role(UserRole $role): void
    {
        $owner = $this->user();
        $this->assign($owner);

        $this->assertNotAvailable($this->user($role), $this->message($owner));
    }

    #[DataProvider('everyRole')]
    public function test_messages_of_an_extension_with_no_user_are_for_owner_and_admin_only(UserRole $role): void
    {
        $user = $this->user($role);
        $message = $this->message();

        in_array($role, [UserRole::OWNER, UserRole::PBX_ADMIN], true)
            ? $this->assertAllOperationsWork($user, $message)
            : $this->assertNotAvailable($user, $message);
    }

    public function test_access_follows_the_assignment_of_the_extension(): void
    {
        [$first, $second, $owner] = [$this->user(), $this->user(), $this->user(UserRole::OWNER)];
        $this->assign($first);
        $firstsMessage = $this->message($first);

        $this->assign($second);
        $secondsMessage = $this->message($second);
        $this->assertNotAvailable($second, $firstsMessage);
        $this->assertNotAvailable($first, $firstsMessage);

        $this->assign(null);
        $this->signIn($owner);
        $this->assertEqualsCanonicalizing([$firstsMessage->id, $secondsMessage->id], $this->listedIds());

        $this->assign($first);
        $this->signIn($first);
        $this->assertSame([$firstsMessage->id], $this->listedIds());
        $this->assertNotAvailable($first, $secondsMessage);
    }

    public function test_messages_left_while_there_was_no_user_go_to_the_next_user(): void
    {
        $message = $this->message();
        $user = $this->user();
        $this->assign($user);

        $this->assertAllOperationsWork($user, $message->fresh());
    }

    public function test_an_extension_that_is_no_longer_a_user_extension_counts_as_having_no_user(): void
    {
        $user = $this->user();
        $this->assign($user);
        $message = $this->message($user);
        $this->extension->update(['type' => ExtensionType::RING_GROUP]);

        $this->assertNotAvailable($user, $message);

        $this->signIn($this->user(UserRole::OWNER));
        $this->operate('show', $message->id)->assertOk()->assertJsonPath('data.extension.has_user', false);
    }

    public function test_messages_of_a_deleted_user_go_to_the_owner(): void
    {
        $user = $this->user();
        $this->assign($user);
        $message = $this->message($user);
        $user->delete();

        $this->assertAllOperationsWork($this->user(UserRole::OWNER), $message);
    }

    /** @return array<string, array{string}> */
    public static function unreachableMessages(): array
    {
        return ['deleted' => ['deleted'], 'recording' => ['recording'], 'pending' => ['pending'], 'foreign' => ['foreign']];
    }

    #[DataProvider('unreachableMessages')]
    public function test_a_deleted_unfinished_or_foreign_message_gets_the_unknown_answer(string $case): void
    {
        $owner = $this->user(UserRole::OWNER);
        $message = match ($case) {
            'deleted' => $this->message(null, ['deleted_at' => now()]),
            'recording' => VoicemailMessage::factory()->recording()->create($this->unassignedAttributes()),
            'pending' => VoicemailMessage::factory()->pending()->create($this->unassignedAttributes()),
            'foreign' => $this->withStoredAudio(VoicemailMessage::factory()->create()),
        };

        $this->assertNotAvailable($owner, $message);
    }

    /** @return array<string, mixed> */
    private function unassignedAttributes(): array
    {
        return ['organization_id' => $this->organization->id, 'extension_id' => $this->extension->id];
    }

    public function test_an_api_key_with_every_grant_is_refused(): void
    {
        $message = $this->message();
        [, $token] = app(ApiKeyService::class)->create(
            organizationId: $this->organization->id,
            name: 'everything',
            permissions: array_map(fn (string $slug): array => ['resource' => $slug, 'level' => 'write'], GrantableResource::slugs()),
            createdBy: null,
        );

        $this->withBearer($token)->assertEveryOperationRefused(403, $message);
    }

    public function test_no_permission_can_be_granted_for_voicemail(): void
    {
        foreach (['index', 'show', 'update', 'destroy', 'audio'] as $action) {
            $this->assertNotNull(Route::getRoutes()->getByName("voicemail-messages.{$action}"));
            $this->assertNull(GrantableResource::fromRouteName("voicemail-messages.{$action}"));
        }
    }

    /** @return array<string, array{bool}> */
    public static function withAndWithoutUser(): array
    {
        return ['extension without a user' => [false], 'extension with a user' => [true]];
    }

    #[DataProvider('withAndWithoutUser')]
    public function test_a_platform_manager_operating_as_the_organization_is_refused(bool $assigned): void
    {
        $user = $this->user();
        $this->assign($assigned ? $user : null);
        $message = $this->message($assigned ? $user : null);
        $manager = User::factory()->create([
            'organization_id' => Organization::factory()->create()->id,
            'role' => UserRole::OWNER,
        ]);
        $manager->forceFill(['is_platform_manager' => true])->save();

        $this->signIn($manager)->assertEveryOperationRefused(403, $message, [
            ApplyOperateAsOrganization::HEADER => (string) $this->organization->id,
        ]);
    }

    /** @return array<string, array{UserStatus}> */
    public static function inactiveStatuses(): array
    {
        $inactive = array_filter(UserStatus::cases(), fn (UserStatus $status): bool => $status !== UserStatus::ACTIVE);

        return array_combine(array_column($inactive, 'value'), array_map(fn (UserStatus $status): array => [$status], $inactive));
    }

    #[DataProvider('inactiveStatuses')]
    public function test_a_user_who_is_not_active_is_refused(UserStatus $status): void
    {
        $user = $this->user(UserRole::OWNER, ['status' => $status]);
        $this->assign($user);

        $this->signIn($user)->assertEveryOperationRefused(403, $this->message($user));
    }

    public function test_a_request_without_sign_in_is_unauthorized(): void
    {
        $this->assertEveryOperationRefused(401, $this->message());
    }

    public function test_a_web_phone_embed_token_is_unauthorized(): void
    {
        $user = $this->user(UserRole::OWNER);
        $this->assign($user);
        $message = $this->message($user);
        [, $token] = app(EmbedTokenService::class)->generateFor($user);

        $this->withBearer($token)->assertEveryOperationRefused(401, $message);
    }

    public function test_no_embed_route_reaches_voicemail(): void
    {
        $embedRoutes = collect(Route::getRoutes()->getRoutes())->filter(
            fn (RoutingRoute $route): bool => str_starts_with((string) $route->getName(), 'embed.')
        );

        $this->assertNotEmpty($embedRoutes);

        foreach ($embedRoutes as $route) {
            $this->assertStringNotContainsString(VoicemailMessageController::class, $route->getActionName());
        }
    }

    public function test_the_list_has_the_contract_fields_and_describes_the_mailbox(): void
    {
        $user = $this->user();
        $this->assign($user);
        $this->extension->update(['voicemail_enabled' => true]);
        $message = $this->message($user, ['created_at' => '2026-12-25 09:30:00', 'duration_seconds' => 34]);

        $this->signIn($user)->getJson(self::URL)->assertOk()->assertExactJson([
            'data' => [[
                'id' => $message->id,
                'caller_number' => $message->caller_number,
                'extension' => ['id' => $this->extension->id, 'extension_number' => '1005', 'has_user' => true],
                'received_at' => '2026-12-25T09:30:00+00:00',
                'duration_seconds' => 34,
                'state' => 'new',
                'audio_available' => true,
            ]],
            'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 50, 'from' => 1, 'to' => 1, 'total' => 1, 'new_count' => 1],
            'mailbox' => [
                'extensions' => [['id' => $this->extension->id, 'extension_number' => '1005', 'voicemail_enabled' => true]],
                'unassigned_voicemail' => null,
            ],
        ]);
    }

    public function test_an_empty_mailbox_is_an_empty_list_and_tells_the_owner_about_unassigned_voicemail(): void
    {
        $this->signIn($this->user(UserRole::OWNER));

        $this->getJson(self::URL)->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.from', null)
            ->assertJsonPath('mailbox.extensions', [])
            ->assertJsonPath('mailbox.unassigned_voicemail', false);

        $this->extension->update(['voicemail_enabled' => true]);

        $this->getJson(self::URL)->assertJsonPath('mailbox.unassigned_voicemail', true);
    }

    public function test_long_lists_are_paged_newest_first_and_the_new_count_covers_all_pages(): void
    {
        $owner = $this->user(UserRole::OWNER);
        // Stored out of time order; the last two share one second, so the id decides.
        $newest = $this->message(null, ['created_at' => '2026-12-25 12:00:00']);
        $oldest = $this->message(null, ['created_at' => '2026-12-25 08:00:00', 'heard_at' => now()]);
        $middle = [];
        for ($i = 0; $i < 49; $i++) {
            $middle[] = $this->message(null, ['created_at' => '2026-12-25 10:00:00'])->id;
        }
        VoicemailMessage::factory()->create();

        $this->signIn($owner);

        $first = $this->getJson(self::URL)->assertOk()->assertJsonPath('meta.new_count', 50);
        $this->assertSame([$newest->id, ...array_slice(array_reverse($middle), 0, 49)], $first->json('data.*.id'));

        $this->getJson(self::URL.'?page=2')->assertOk()
            ->assertJsonPath('data.*.id', [$oldest->id])
            ->assertJsonPath('meta', ['current_page' => 2, 'last_page' => 2, 'per_page' => 50, 'from' => 51, 'to' => 51, 'total' => 51, 'new_count' => 50]);
    }

    public function test_getting_a_message_does_not_mark_it_as_heard(): void
    {
        $message = $this->message();

        $this->signIn($this->user(UserRole::OWNER))->getJson(self::URL.'/'.$message->id)->assertOk();

        $this->assertNull($message->fresh()->heard_at);
    }

    public function test_a_state_other_than_new_or_heard_is_rejected(): void
    {
        $message = $this->message();
        $this->signIn($this->user(UserRole::OWNER));

        foreach ([[], ['state' => 'deleted'], ['state' => ['heard']]] as $body) {
            $this->patchJson(self::URL.'/'.$message->id, $body)->assertUnprocessable()->assertJsonValidationErrors('state');
        }

        $this->assertNull($message->fresh()->heard_at);
    }

    public function test_a_head_request_for_the_audio_does_not_mark_the_message_as_heard(): void
    {
        $message = $this->message();
        $url = self::URL.'/'.$message->id.'/audio';
        $this->signIn($this->user(UserRole::OWNER));

        $this->head($url)->assertOk();
        $this->assertNull($message->fresh()->heard_at);

        $this->get($url)->assertOk();
        $this->assertNotNull($message->fresh()->heard_at);
    }

    /** @return array<string, array{string, string}> */
    public static function storedTypes(): array
    {
        return ['wav' => ['audio/wav', 'audio/wav'], 'mp3' => ['audio/mpeg', 'audio/mpeg'], 'not audio' => ['text/html', 'audio/mpeg']];
    }

    #[DataProvider('storedTypes')]
    public function test_audio_is_sent_as_an_audio_type_and_not_cached(string $stored, string $sent): void
    {
        $message = $this->message(null, ['mime_type' => $stored]);

        $response = $this->signIn($this->user(UserRole::OWNER))->get(self::URL.'/'.$message->id.'/audio')->assertOk();

        $response->assertHeader('Content-Type', $sent);
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_unavailable_audio_answers_409_and_stays_new(): void
    {
        $message = VoicemailMessage::factory()->unavailable()->create($this->unassignedAttributes());
        $this->signIn($this->user(UserRole::OWNER));

        $this->operate('show', $message->id)->assertOk()->assertJsonPath('data.audio_available', false);
        $this->operate('audio', $message->id)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'audio_unavailable');

        $this->assertNull($message->fresh()->heard_at);

        $this->operate('delete', $message->id)->assertNoContent();
        $this->assertNull(VoicemailMessage::withTrashed()->withoutGlobalScopes()->find($message->id));
    }

    public function test_audio_that_cannot_be_read_answers_503_and_stays_new(): void
    {
        $message = $this->message();
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('readStream')->once()->with($message->storage_path)->andReturnNull();
        Storage::set('recordings', $disk);

        $this->signIn($this->user(UserRole::OWNER))->get(self::URL.'/'.$message->id.'/audio')
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'audio_storage_error');

        $this->assertNull($message->fresh()->heard_at);
    }

    public function test_a_failed_audio_delete_still_hides_the_message_and_keeps_the_row(): void
    {
        $message = $this->message();
        $disk = Mockery::mock(Filesystem::class);
        // Only the stored file fails; both possible names are removed as well.
        $name = "{$message->organization_id}/voicemail/{$message->id}";
        $disk->shouldReceive('delete')->once()->with("{$name}.wav")->andReturnTrue();
        $disk->shouldReceive('delete')->once()->with("{$name}.mp3")->andReturnTrue();
        $disk->shouldReceive('delete')->once()->with($message->storage_path)->andReturnFalse();
        Storage::set('recordings', $disk);
        $this->signIn($this->user(UserRole::OWNER));

        $this->operate('delete', $message->id)->assertNoContent();

        // Soft deleted, so the row is still there for the cleanup.
        $this->assertSoftDeleted($message);
        $this->assertSame([], $this->listedIds());
        $this->operate('delete', $message->id)->assertNotFound();
    }
}
