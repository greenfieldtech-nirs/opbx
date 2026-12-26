<?php

declare(strict_types=1);

namespace Tests\Feature\Voicemail;

use App\Enums\ExtensionType;
use App\Enums\UserRole;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\User;
use App\Models\VoicemailMessage;
use App\Services\Voicemail\VoicemailAccess;
use App\Services\VoiceRouting\VoiceRoutingCacheService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Who may hear a voicemail message (S-017, ADR-0007, SR-28). Nobody signs in here, so the query
 * has to work from the user it is given, not from the request.
 */
class VoicemailAccessTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Extension $extension;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
        $this->extension = Extension::factory()->create(['organization_id' => $this->organization->id]);
    }

    private function user(UserRole $role = UserRole::PBX_USER): User
    {
        return User::factory()->create(['organization_id' => $this->organization->id, 'role' => $role]);
    }

    private function message(?User $leftFor = null, array $attributes = []): VoicemailMessage
    {
        return VoicemailMessage::factory()->create($attributes + [
            'organization_id' => $this->organization->id,
            'extension_id' => $this->extension->id,
            'left_for_user_id' => $leftFor?->id,
        ]);
    }

    private function assign(?User $user): void
    {
        $this->extension->update(['user_id' => $user?->id]);
    }

    /** @param  list<VoicemailMessage>  $messages */
    private function assertReaches(User $user, array $messages): void
    {
        $this->assertEqualsCanonicalizing(
            array_map(fn (VoicemailMessage $message): int => $message->id, $messages),
            app(VoicemailAccess::class)->query($user)->pluck('id')->all(),
        );
    }

    public static function everyRole(): array
    {
        return array_combine(
            array_column(UserRole::cases(), 'value'),
            array_map(fn (UserRole $role): array => [$role], UserRole::cases()),
        );
    }

    #[DataProvider('everyRole')]
    public function test_the_extension_user_reaches_their_messages_in_any_role(UserRole $role): void
    {
        $user = $this->user($role);
        $this->assign($user);
        $message = $this->message($user);

        $this->assertReaches($user, [$message]);
    }

    #[DataProvider('everyRole')]
    public function test_another_user_reaches_nothing_whatever_their_role(UserRole $role): void
    {
        $user = $this->user();
        $this->assign($user);
        $this->message($user);

        $this->assertReaches($this->user($role), []);
    }

    #[DataProvider('everyRole')]
    public function test_an_extension_without_a_user_is_for_owner_and_pbx_admin_only(UserRole $role): void
    {
        $message = $this->message();

        $expected = in_array($role, [UserRole::OWNER, UserRole::PBX_ADMIN], true) ? [$message] : [];

        $this->assertReaches($this->user($role), $expected);
    }

    public function test_messages_stay_with_their_user_as_the_extension_changes_hands(): void
    {
        $owner = $this->user(UserRole::OWNER);
        [$u, $v] = [$this->user(), $this->user()];
        $this->assign($u);
        $forU = $this->message($u);

        $this->assign($v);
        $forV = $this->message($v);
        $this->assertReaches($u, []);
        $this->assertReaches($v, [$forV]);
        $this->assertReaches($owner, []);

        $this->assign(null);
        $this->assertReaches($owner, [$forU, $forV]);
        $this->assertReaches($u, []);
        $this->assertReaches($v, []);

        $this->assign($u);
        $this->assertReaches($u, [$forU]);
        $this->assertReaches($owner, []);
    }

    public function test_a_new_user_claims_only_the_unowned_messages_of_that_extension(): void
    {
        [$v, $w] = [$this->user(), $this->user()];
        $unowned = $this->message();
        $elsewhere = $this->message(null, ['extension_id' => Extension::factory()->create([
            'organization_id' => $this->organization->id,
        ])->id]);

        $this->assign($v);
        $this->assertReaches($v, [$unowned]);
        $this->assertNull($elsewhere->fresh()->left_for_user_id);

        $this->assign($w);
        $this->assertReaches($w, []);
        $this->assertSame($v->id, $unowned->fresh()->left_for_user_id);
    }

    public function test_changing_the_type_back_to_user_claims_for_the_user_on_the_row(): void
    {
        $user = $this->user();
        $this->extension->update(['type' => ExtensionType::CONFERENCE, 'user_id' => $user->id]);
        $message = $this->message();

        $this->extension->update(['type' => ExtensionType::USER]);

        $this->assertReaches($user, [$message]);
    }

    public function test_a_deleted_users_messages_go_to_administrators_and_never_to_the_next_user(): void
    {
        $owner = $this->user(UserRole::OWNER);
        $u = $this->user();
        $this->assign($u);
        $message = $this->message($u);

        $u->delete();
        $this->assertReaches($owner, [$message]);

        $v = $this->user();
        $this->extension->refresh();
        $this->assign($v);
        $this->assertReaches($v, []);
    }

    public function test_an_old_row_of_another_type_with_a_user_counts_as_having_no_user(): void
    {
        $user = $this->user();
        $this->assign($user);
        $message = $this->message($user);
        $this->extension->update(['type' => ExtensionType::CONFERENCE]);

        $this->assertNull($this->extension->mailboxUserId());
        $this->assertReaches($user, []);
        $this->assertReaches($this->user(UserRole::OWNER), [$message]);
    }

    public function test_the_mailbox_user_is_the_user_of_a_user_extension(): void
    {
        $user = $this->user();
        $this->assign($user);

        $this->assertSame($user->id, $this->extension->mailboxUserId());
    }

    public function test_a_message_without_an_extension_is_hidden_from_the_owner(): void
    {
        $this->message(null, ['extension_id' => null]);

        $this->assertReaches($this->user(UserRole::OWNER), []);
    }

    public function test_only_finished_messages_that_are_not_deleted_are_reachable(): void
    {
        $available = $this->message();
        $unavailable = VoicemailMessage::factory()->unavailable()->create([
            'organization_id' => $this->organization->id,
            'extension_id' => $this->extension->id,
        ]);
        foreach (['recording', 'pending'] as $state) {
            VoicemailMessage::factory()->{$state}()->create([
                'organization_id' => $this->organization->id,
                'extension_id' => $this->extension->id,
            ]);
        }
        $this->message()->delete();

        $this->assertReaches($this->user(UserRole::OWNER), [$available, $unavailable]);
    }

    public function test_another_organizations_message_is_not_reachable_by_its_id(): void
    {
        $foreign = VoicemailMessage::factory()->create();
        $owner = $this->user(UserRole::OWNER);

        $this->assertNull(app(VoicemailAccess::class)->query($owner)->find($foreign->id));
    }

    /** Rows that disagree on the organization must not happen; both conditions of the query hold alone. */
    public function test_a_row_whose_organization_differs_from_its_extensions_is_reachable_by_neither_side(): void
    {
        $foreignExtension = Extension::factory()->create();
        $this->message(null, ['extension_id' => $foreignExtension->id]);
        VoicemailMessage::factory()->create([
            'organization_id' => $foreignExtension->organization_id,
            'extension_id' => $this->extension->id,
        ]);

        $this->assertReaches($this->user(UserRole::OWNER), []);
        $this->assertReaches(User::factory()->create([
            'organization_id' => $foreignExtension->organization_id,
            'role' => UserRole::OWNER,
        ]), []);
    }

    public function test_the_database_decides_while_the_routing_cache_holds_the_old_extension(): void
    {
        [$u, $v] = [$this->user(), $this->user()];
        $this->assign($u);
        $message = $this->message($u);
        $cache = app(VoiceRoutingCacheService::class);
        $cache->getExtension($this->organization->id, (string) $this->extension->extension_number);

        // Around the model events, so that nothing invalidates the cache.
        Extension::withoutGlobalScopes()->whereKey($this->extension->id)->update(['user_id' => $v->id]);

        $cached = $cache->getExtension($this->organization->id, (string) $this->extension->extension_number);
        $this->assertSame($u->id, $cached->user_id);
        $this->assertReaches($u, []);
        $this->assertReaches($v, []);
        $this->assertNotNull($message->fresh());
    }
}
