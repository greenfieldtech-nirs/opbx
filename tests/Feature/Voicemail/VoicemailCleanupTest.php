<?php

declare(strict_types=1);

namespace Tests\Feature\Voicemail;

use App\Enums\ExtensionType;
use App\Enums\UserRole;
use App\Jobs\DownloadVoicemailJob;
use App\Jobs\SendVoicemailEmailJob;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\PlatformAuditLog;
use App\Models\User;
use App\Models\VoicemailMessage;
use App\Services\Email\Contracts\TransactionalEmailInterface;
use App\Services\Email\DTOs\EmailSendResult;
use App\Services\Email\Validation\ProviderConfigurationValidator;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * voicemail:cleanup and deletion with an extension or organization (SR-41 to SR-43).
 */
class VoicemailCleanupTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private Extension $extension;

    private FilesystemAdapter $disk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->disk = Storage::fake('recordings');
        Queue::fake();
        config(['retention.voicemail_days' => null]);
        $this->organization = Organization::factory()->create();
        $this->extension = Extension::factory()->create(['organization_id' => $this->organization->id]);
    }

    private function message(array $attributes = [], array $states = []): VoicemailMessage
    {
        $factory = VoicemailMessage::factory();
        foreach ($states as $state) {
            $factory = $factory->{$state}();
        }

        $message = $factory->create($attributes + [
            'organization_id' => $this->organization->id,
            'extension_id' => $this->extension->id,
            'email_settled_at' => now(),
        ]);

        if ($message->storage_path !== null) {
            $this->disk->put($message->storage_path, 'ID3-audio');
        }

        return $message;
    }

    private function cleanup(): void
    {
        $this->artisan('voicemail:cleanup')->assertSuccessful();
    }

    /** The real disk returns false on failure, it does not throw. */
    private function breakStorage(): void
    {
        $broken = Mockery::mock($this->disk)->makePartial();
        $broken->shouldReceive('delete', 'deleteDirectory')->andReturnFalse();
        Storage::set('recordings', $broken);
    }

    private function repairStorage(): void
    {
        Storage::set('recordings', $this->disk);
    }

    private function assertRemoved(VoicemailMessage $message): void
    {
        $this->assertDatabaseMissing('voicemail_messages', ['id' => $message->id]);
        if ($message->storage_path !== null) {
            $this->disk->assertMissing($message->storage_path);
        }
    }

    private function assertKept(VoicemailMessage $message): void
    {
        $this->assertDatabaseHas('voicemail_messages', ['id' => $message->id, 'deleted_at' => null]);
        if ($message->storage_path !== null) {
            $this->disk->assertExists($message->storage_path);
        }
    }

    private function recordDeletion(int $organizationId): void
    {
        PlatformAuditLog::factory()->create([
            'action' => 'organization.deleted',
            'target_organization_id' => null,
            'target_entity_type' => 'Organization',
            'target_entity_id' => $organizationId,
        ]);
    }

    public function test_default_settings_delete_nothing_however_old(): void
    {
        $message = $this->message(['created_at' => now()->subYears(20)]);

        $this->cleanup();

        $this->assertKept($message);
    }

    public function test_retention_deletes_only_expired_messages(): void
    {
        config(['retention.voicemail_days' => '30']);
        $expired = $this->message(['created_at' => now()->subDays(31), 'updated_at' => now()]);
        $recent = $this->message(['created_at' => now()->subDays(29), 'updated_at' => now()->subDays(40)]);

        $this->cleanup();

        $this->assertRemoved($expired);
        $this->assertKept($recent);
    }

    /** @return array<string, array{mixed}> */
    public static function invalidSettings(): array
    {
        return ['text' => ['abc'], 'zero' => ['0'], 'negative' => ['-5'], 'fraction' => ['1.5'], 'boolean' => [true], 'huge' => ['99999999999999999999']];
    }

    #[DataProvider('invalidSettings')]
    public function test_an_invalid_setting_deletes_nothing_and_warns(mixed $setting): void
    {
        config(['retention.voicemail_days' => $setting]);
        $message = $this->message(['created_at' => now()->subYears(20)]);
        Log::spy();

        $this->cleanup();

        $this->assertKept($message);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_a_storage_failure_keeps_the_row_and_the_next_run_finishes(): void
    {
        config(['retention.voicemail_days' => '30']);
        $message = $this->message(['created_at' => now()->subDays(31)]);
        $this->breakStorage();
        Log::spy();

        $this->cleanup();

        $this->assertDatabaseHas('voicemail_messages', ['id' => $message->id]);
        $this->disk->assertExists($message->storage_path);
        Log::shouldHaveReceived('warning')->atLeast()->once();

        $this->repairStorage();
        $this->cleanup();

        $this->assertRemoved($message);
    }

    public function test_files_the_row_does_not_name_are_removed_with_it(): void
    {
        $message = $this->message(['deleted_at' => now(), 'storage_path' => null]);
        $name = "{$this->organization->id}/voicemail/{$message->id}";
        $this->disk->put("{$name}.wav", 'audio');
        $this->disk->put("{$name}.mp3", 'audio');

        $this->cleanup();

        $this->assertRemoved($message);
        $this->disk->assertMissing(["{$name}.wav", "{$name}.mp3"]);
    }

    public function test_messages_without_an_extension_are_removed(): void
    {
        $message = $this->message(['extension_id' => null]);

        $this->cleanup();

        $this->assertRemoved($message);
    }

    public function test_a_deleted_pending_message_waits_an_hour_for_its_download(): void
    {
        $message = $this->message(['deleted_at' => now(), 'created_at' => now()->subDay()], ['pending']);

        $this->cleanup();

        $this->assertDatabaseHas('voicemail_messages', ['id' => $message->id]);

        $this->travel(61)->minutes();
        $this->cleanup();

        $this->assertRemoved($message);
        Queue::assertNothingPushed();
    }

    public function test_deleting_an_extension_removes_messages_of_earlier_users_after_one_run(): void
    {
        $earlier = $this->message(['left_for_user_id' => 999999]);
        $current = $this->message();

        $this->extension->delete();

        $this->assertSoftDeleted('voicemail_messages', ['id' => $earlier->id]);

        $this->cleanup();

        $this->assertRemoved($earlier);
        $this->assertRemoved($current);
    }

    public function test_recording_rows_older_than_two_days_are_removed(): void
    {
        $abandoned = $this->message(['created_at' => now()->subDays(3)], ['recording']);
        $running = $this->message(['created_at' => now()->subDay()], ['recording']);

        $this->cleanup();

        $this->assertRemoved($abandoned);
        $this->assertKept($running);
    }

    public function test_a_stuck_download_is_restarted_once_per_hour(): void
    {
        $stuck = $this->message(['created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)], ['pending']);
        $this->message(['created_at' => now()->subMinutes(30)], ['pending']);

        $this->cleanup();
        $this->cleanup();

        Queue::assertPushed(DownloadVoicemailJob::class, 1);
        $this->assertKept($stuck);
    }

    public function test_a_lost_email_is_queued_again_from_one_hour_to_one_day(): void
    {
        $this->freezeSecond();
        // Untouched for long enough, so that each row is in or out for its own reason.
        $unsent = ['email_settled_at' => null, 'updated_at' => now()->subHours(2)];
        $this->message($unsent + ['created_at' => now()->subHour()]);
        $first = $this->message($unsent + ['created_at' => now()->subHour()->subSecond()]);
        $last = $this->message(['created_at' => now()->subDay()->addSecond()] + $unsent, ['unavailable']);
        $this->message($unsent + ['created_at' => now()->subHours(2), 'deleted_at' => now()]);
        $this->message(['created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);
        $this->message($unsent + ['created_at' => now()->subHours(2)], ['recording']);
        $this->message($unsent + ['created_at' => now()->subHours(2)], ['pending']);

        $this->cleanup();

        Queue::assertPushed(SendVoicemailEmailJob::class, 2);
        foreach ([$first, $last] as $message) {
            Queue::assertPushed(fn (SendVoicemailEmailJob $job): bool => str_contains(serialize($job), "messageId\";i:{$message->id};"));
            $this->assertNull($message->fresh()->email_settled_at);
        }
    }

    /** Its job sends or waits: a copy now could use up the remaining attempts within minutes. */
    public function test_a_recently_updated_message_is_not_queued_again(): void
    {
        $this->message([
            'email_settled_at' => null,
            'created_at' => now()->subHours(2),
            'updated_at' => now()->subMinutes(10),
        ]);

        $this->cleanup();

        Queue::assertNotPushed(SendVoicemailEmailJob::class);
    }

    public function test_a_message_unsettled_after_a_day_gets_no_email_and_one_log_line(): void
    {
        $this->freezeSecond();
        // Recently updated: that delays a new copy, never the giving up.
        $message = $this->message(['email_settled_at' => null, 'created_at' => now()->subDay(), 'updated_at' => now()->subMinute()]);
        Log::spy();

        $this->cleanup();
        $this->cleanup();

        Queue::assertNotPushed(SendVoicemailEmailJob::class);
        $this->assertNotNull($message->fresh()->email_settled_at);
        Log::shouldHaveReceived('warning')->once()
            ->with('voicemail:cleanup: email given up', ['voicemail_message_id' => $message->id]);
    }

    public function test_a_lost_email_queued_twice_is_sent_once(): void
    {
        $user = User::factory()->create(['organization_id' => $this->organization->id]);
        $this->extension->update(['user_id' => $user->id, 'type' => ExtensionType::USER]);
        $message = $this->message([
            'left_for_user_id' => $user->id,
            'email_settled_at' => null,
            'created_at' => now()->subHours(2),
            'updated_at' => now()->subHours(2),
        ]);
        $this->mock(ProviderConfigurationValidator::class)->shouldReceive('hasAnyProvider')->andReturnTrue();
        $email = $this->mock(TransactionalEmailInterface::class);
        $email->shouldReceive('supportsAttachments')->andReturnTrue();
        $email->shouldReceive('send')->once()->andReturn(EmailSendResult::success('mailgun', 'id'));

        // A job that is only waiting, for the rate limit say, leaves the message unsettled too.
        $this->cleanup();
        $this->cleanup();

        $jobs = Queue::pushed(SendVoicemailEmailJob::class);
        $this->assertCount(2, $jobs);
        $jobs->each(fn (SendVoicemailEmailJob $job) => app()->call([$job, 'handle']));
        $this->assertNotNull($message->fresh()->email_settled_at);
    }

    public function test_an_organization_deleted_while_storage_fails_leaves_no_file_after_one_good_run(): void
    {
        $manager = User::factory()->create(['organization_id' => Organization::factory()->create()->id, 'role' => UserRole::OWNER]);
        $manager->forceFill(['is_platform_manager' => true])->save();
        $message = $this->message();
        $callRecording = "{$this->organization->id}/call-recordings/call.mp3";
        $this->disk->put($callRecording, 'audio');
        $this->breakStorage();

        $this->withToken($manager->createToken('test')->plainTextToken)
            ->patchJson("/api/v1/platform/organizations/{$this->organization->id}/status", ['status' => 'deleted'])
            ->assertOk();
        $this->cleanup();

        $this->disk->assertExists($message->storage_path);

        $this->repairStorage();
        $this->cleanup();

        $this->disk->assertMissing($message->storage_path);
        $this->disk->assertExists($callRecording);

        // A file that arrives late, such as from a download that was still running.
        $this->disk->put($message->storage_path, 'late');
        $this->cleanup();

        $this->disk->assertMissing($message->storage_path);
    }

    public function test_folders_without_proof_of_deletion_are_untouched(): void
    {
        $suspended = Organization::factory()->create(['status' => 'suspended']);
        $softDeleted = Organization::factory()->create();
        $softDeleted->delete();
        // A record alone is not enough while the row exists.
        $this->recordDeletion($this->organization->id);
        $this->recordDeletion($suspended->id);
        $this->recordDeletion($softDeleted->id);
        $unknown = 999999;
        $files = array_map(
            fn (int $id): string => "{$id}/voicemail/1.mp3",
            [$this->organization->id, $suspended->id, $softDeleted->id, $unknown]
        );
        foreach ($files as $file) {
            $this->disk->put($file, 'audio');
        }

        $this->cleanup();

        $this->disk->assertExists($files);
    }

    public function test_a_deleted_organization_does_not_take_one_whose_id_starts_with_its_id(): void
    {
        $live = Organization::factory()->create(['id' => 9000011]);
        $this->recordDeletion(900001);
        $this->disk->put('900001/voicemail/1.mp3', 'audio');
        $this->disk->put("{$live->id}/voicemail/1.mp3", 'audio');

        $this->cleanup();

        $this->disk->assertMissing('900001/voicemail/1.mp3');
        $this->disk->assertExists("{$live->id}/voicemail/1.mp3");
    }

    public function test_a_failed_query_removes_no_folder(): void
    {
        $this->recordDeletion(999999);
        $this->disk->put('999999/voicemail/1.mp3', 'audio');
        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'from `organizations`')) {
                throw new QueryException('mysql', $query->sql, [], new \Exception('gone'));
            }
        });

        try {
            $this->artisan('voicemail:cleanup')->run();
            $this->fail('The query was expected to fail.');
        } catch (QueryException) {
        }

        $this->disk->assertExists('999999/voicemail/1.mp3');
    }

    public function test_recording_expiry_leaves_voicemail_alone(): void
    {
        config(['retention.recording_retention_months' => 1]);
        $message = $this->message(['created_at' => now()->subYears(20)]);

        $this->artisan('recordings:expire')->assertSuccessful();

        $this->assertKept($message);
    }

    public function test_the_cleanup_runs_hourly_and_a_crash_blocks_it_for_an_hour_at_most(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'voicemail:cleanup'));

        $this->assertNotNull($event);
        $this->assertSame('0 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(60, $event->expiresAt);
    }
}
