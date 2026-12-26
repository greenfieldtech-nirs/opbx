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
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The greeting reads the extension under an exclusive row lock. Needs committed rows and a second
 * connection, so it truncates instead of wrapping the test in a transaction.
 */
final class MissedCallLockTest extends TestCase
{
    use DatabaseTruncation;

    protected function tearDown(): void
    {
        DB::connection('holder')->rollBack();
        DB::purge('holder');
        DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
        // Leave no committed rows for later tests.
        $this->truncateDatabaseTables();

        parent::tearDown();
    }

    public function test_no_row_is_written_while_another_connection_holds_the_extension(): void
    {
        $org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create(['organization_id' => $org->id, 'webhook_base_url' => 'https://opbx.example.com']);
        $extension = Extension::factory()->create([
            'organization_id' => $org->id,
            'user_id' => User::factory()->create(['organization_id' => $org->id])->id,
            'type' => ExtensionType::USER,
            'status' => 'active',
            'extension_number' => '1005',
            'voicemail_enabled' => true,
            'configuration' => [],
        ]);
        $url = app(VoicemailCallbackUrl::class)->dialResult($extension, 'session-lock-1');

        // A shared lock: a plain read and the foreign key check pass it, FOR UPDATE does not.
        config(['database.connections.holder' => config('database.connections.'.config('database.default'))]);
        DB::connection('holder')->beginTransaction();
        DB::connection('holder')->table('extensions')->where('id', $extension->id)->sharedLock()->get();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        $content = $this->postJson(substr($url, strlen('https://opbx.example.com')), ['From' => '+12025550100'])
            ->assertOk()->getContent();

        $this->assertStringContainsString('<Hangup/>', $content);
        $this->assertStringNotContainsString('<Record', $content);
        $this->assertSame(0, VoicemailMessage::withoutGlobalScopes()->count());
    }
}
