<?php

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use App\Enums\UserRole;
use App\Models\CallDetailRecord;
use App\Models\CloudonixSettings;
use App\Models\Organization;
use App\Models\User;
use App\Models\VoicemailMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** T-114: a call record says it went to voicemail (S-021 criterion 4). */
class CdrVoicemailMarkTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'voicemail-mark-test-requests-api-key-123456';

    private const DOMAIN = 'voicemail-mark.example.com';

    private const TOKEN = 'vm-mark-session';

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();

        CloudonixSettings::factory()->create([
            'organization_id' => $this->organization->id,
            'domain_name' => self::DOMAIN,
            'domain_requests_api_key' => self::API_KEY,
        ]);
    }

    private function postCdr(array $session = ['token' => self::TOKEN]): CallDetailRecord
    {
        $this->postJson('/api/webhooks/cloudonix/cdr', [
            'timestamp' => time(),
            'domain' => self::DOMAIN,
            'from' => '+12025550100',
            'to' => '+12025550101',
            'disposition' => 'ANSWER',
            'duration' => 30,
            'billsec' => 25,
            'call_id' => 'vm-mark-call',
            'session' => $session,
        ], ['Authorization' => 'Bearer '.self::API_KEY])->assertOk();

        return CallDetailRecord::withoutGlobalScopes()->where('call_id', 'vm-mark-call')->sole();
    }

    private function voicemail(array $attributes = []): VoicemailMessage
    {
        return VoicemailMessage::factory()->create($attributes + [
            'organization_id' => $this->organization->id,
            'session_token' => self::TOKEN,
        ]);
    }

    public function test_call_record_after_a_voicemail_is_marked(): void
    {
        $this->voicemail();

        $this->assertTrue($this->postCdr()->went_to_voicemail);
    }

    public function test_call_record_without_a_voicemail_is_not_marked(): void
    {
        $this->voicemail(['session_token' => 'another-session']);

        $this->assertFalse($this->postCdr()->went_to_voicemail);
    }

    public function test_a_deleted_voicemail_still_marks_the_call_record(): void
    {
        $this->voicemail()->delete();

        $this->assertTrue($this->postCdr()->went_to_voicemail);
    }

    public function test_a_voicemail_still_recording_marks_the_call_record(): void
    {
        VoicemailMessage::factory()->recording()->create([
            'organization_id' => $this->organization->id,
            'session_token' => self::TOKEN,
        ]);

        $this->assertTrue($this->postCdr()->went_to_voicemail);
    }

    public function test_a_call_record_without_a_session_token_is_not_marked(): void
    {
        $this->voicemail();

        $this->assertFalse($this->postCdr(['id' => 7])->went_to_voicemail);
    }

    public function test_the_mark_set_by_the_webhook_is_read_through_the_api(): void
    {
        $this->voicemail();
        $id = $this->postCdr()->id;

        $this->actingAs(User::factory()->for($this->organization)->create(['role' => UserRole::OWNER->value]), 'sanctum')
            ->getJson("/api/v1/call-detail-records/{$id}")
            ->assertOk()
            ->assertJsonPath('data.went_to_voicemail', true);
    }

    public function test_the_same_token_in_another_organization_does_not_mark_the_call_record(): void
    {
        $this->voicemail(['organization_id' => Organization::factory()->create()->id]);

        $this->assertFalse($this->postCdr()->went_to_voicemail);
    }
}
