<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Http\Controllers\Webhooks\CloudonixWebhookController;
use App\Models\AutoDialerCallSession;
use App\Models\AutoDialerCampaign;
use App\Models\CloudonixSettings;
use App\Models\Organization;
use App\Scopes\OrganizationScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AmdActionControllerTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'amd-test-token';

    private AutoDialerCallSession $session;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.amd_worker.api_token' => self::TOKEN]);
        Http::fake(['*' => Http::response([], 200)]);

        $org = Organization::factory()->create();
        CloudonixSettings::factory()->create(['organization_id' => $org->id]);
        // action_human is what an older campaign may still hold; it must have no effect.
        $campaign = AutoDialerCampaign::factory()->create([
            'organization_id' => $org->id,
            'action_voicemail' => 'HANGUP',
            'action_human' => 'HANGUP',
        ]);
        $this->session = AutoDialerCallSession::factory()->create([
            'organization_id' => $org->id,
            'campaign_id' => $campaign->id,
            'session_token' => 'sess-live-1',
            'status' => 'answered',
        ]);
    }

    private function postAction(array $overrides = []): TestResponse
    {
        return $this->postJson('/api/voice/amd-action', array_merge([
            'callSid' => 'call-1',
            'streamSid' => 'stream-1',
            'session' => 'sess-live-1',
            'result' => 'human',
        ], $overrides), ['Authorization' => 'Bearer '.self::TOKEN]);
    }

    public function test_session_check_accepts_only_active_sessions(): void
    {
        $auth = ['Authorization' => 'Bearer '.self::TOKEN];

        $this->postJson('/api/voice/amd-session', ['session' => 'sess-live-1'], $auth)
            ->assertOk()->assertJson(['active' => true]);
        $this->postJson('/api/voice/amd-session', ['session' => 'sess-unknown'], $auth)
            ->assertNotFound();

        OrganizationScope::bypass(fn () => $this->session->update(['status' => 'completed']));
        $this->postJson('/api/voice/amd-session', ['session' => 'sess-live-1'], $auth)
            ->assertNotFound();
    }

    public function test_session_check_requires_worker_token(): void
    {
        $this->postJson('/api/voice/amd-session', ['session' => 'sess-live-1'])->assertUnauthorized();

        config(['services.amd_worker.api_token' => '']);
        $this->postJson('/api/voice/amd-session', ['session' => 'sess-live-1'], ['Authorization' => 'Bearer '])
            ->assertStatus(503);
    }

    public function test_payload_action_is_ignored_in_favour_of_campaign_config(): void
    {
        $this->postAction(['result' => 'voicemail', 'action' => 'https://attacker.example/cxml'])
            ->assertOk()->assertJson(['action' => 'hangup']);

        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->body(), 'attacker.example'));
        $this->assertSame('voicemail', OrganizationScope::bypass(fn () => $this->session->fresh()->amd_result));
    }

    public function test_voicemail_hangup_disconnects_on_either_callback(): void
    {
        foreach ([false, true] as $beep) {
            $this->postAction(['result' => 'voicemail', 'beep' => $beep])
                ->assertOk()->assertJson(['action' => 'hangup']);
        }

        $this->assertCount(2, Http::recorded(fn (HttpRequest $r) => $this->isDisconnect($r)));
        $this->assertSame(0, $this->switches());
    }

    public function test_voicemail_continue_without_a_beep_only_records(): void
    {
        $this->campaignAction('action_voicemail', 'CONTINUE');

        $this->postAction(['result' => 'voicemail', 'beep' => false])
            ->assertOk()->assertJson(['action' => 'continue']);

        $this->assertSame(0, $this->switches());
        Http::assertNotSent(fn (HttpRequest $r) => $this->isDisconnect($r));
        $this->assertSame('voicemail', OrganizationScope::bypass(fn () => $this->session->fresh()->amd_result));
    }

    public function test_voicemail_continue_with_a_beep_reroutes_the_call_once(): void
    {
        $this->campaignAction('action_voicemail', 'CONTINUE');

        $this->postAction(['result' => 'voicemail', 'beep' => true])
            ->assertOk()->assertJson(['action' => 'reroute']);
        $this->postAction(['result' => 'voicemail', 'beep' => true])
            ->assertOk()->assertJson(['action' => 'reroute']);

        $this->assertSame(1, $this->switches());
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/sessions/sess-live-1/application')
            && str_contains($r['url'], '/api/callbacks/voice/campaign-reroute?')
            && str_contains($r['url'], 'signature='));
        Http::assertNotSent(fn (HttpRequest $r) => $this->isDisconnect($r));
    }

    public function test_the_call_is_switched_before_the_profile_update(): void
    {
        $this->campaignAction('action_voicemail', 'CONTINUE');

        $this->postAction(['result' => 'voicemail', 'beep' => true])->assertOk();

        $this->assertStringEndsWith('/application', Http::recorded()->first()[0]->url());
    }

    public function test_a_missing_beep_field_means_the_beep_was_heard(): void
    {
        $this->campaignAction('action_voicemail', 'CONTINUE');

        $this->postAction(['result' => 'voicemail'])->assertOk()->assertJson(['action' => 'reroute']);

        $this->assertSame(1, $this->switches());
    }

    public function test_a_failed_switch_is_retried_by_the_next_callback(): void
    {
        Http::swap(new Factory);
        Http::fake(['*/application' => Http::sequence()->push([], 500)->push([], 200), '*' => Http::response([], 200)]);
        $this->campaignAction('action_voicemail', 'CONTINUE');

        $this->postAction(['result' => 'voicemail', 'beep' => true])->assertStatus(502);
        $this->postAction(['result' => 'voicemail', 'beep' => true])->assertOk()->assertJson(['status' => 'ok']);

        $this->assertSame(2, $this->switches());
    }

    public function test_a_second_callback_during_the_switch_does_not_switch_again(): void
    {
        $this->campaignAction('action_voicemail', 'CONTINUE');
        $second = null;
        Http::swap(new Factory);
        Http::fake(function (HttpRequest $r) use (&$second) {
            if (str_ends_with($r->url(), '/application') && $second === null) {
                $second = false;
                $second = $this->postAction(['result' => 'voicemail', 'beep' => true]);
            }

            return Http::response([], 200);
        });

        $this->postAction(['result' => 'voicemail', 'beep' => true])->assertOk();

        $second->assertOk()->assertExactJson(['status' => 'ok', 'action' => 'reroute']);
        $this->assertSame(1, $this->switches());
    }

    public function test_the_session_deleted_webhook_stops_later_callbacks(): void
    {
        $this->campaignAction('action_voicemail', 'CONTINUE');
        $settings = CloudonixSettings::where('organization_id', $this->session->organization_id);
        OrganizationScope::bypass(fn () => $settings->first()->update([
            'domain_name' => 'amd-ended.cloudonix.net',
            'domain_requests_api_key' => 'amd-ended-requests-api-key-1234567890',
        ]));

        $this->postJson('/api/webhooks/cloudonix/session-update', [
            'id' => 777002, 'token' => 'sess-live-1', 'eventId' => 'evt-end', 'domainId' => 1, 'domain' => 'amd-ended.cloudonix.net',
            'subscriberId' => 1, 'callerId' => '+15550001111', 'destination' => '+15550002222', 'direction' => 'outgoing',
            'status' => 'connected', 'createdAt' => '2026-10-11T10:00:00Z', 'modifiedAt' => '2026-10-11T10:00:05Z', 'action' => 'deleted', 'reason' => 'ok',
        ], ['Authorization' => 'Bearer amd-ended-requests-api-key-1234567890'])->assertOk();
        Http::swap(new Factory);
        Http::fake(['*' => Http::response([], 200)]);

        $this->postAction(['result' => 'voicemail', 'beep' => true])->assertOk()->assertExactJson(['status' => 'ok']);

        Http::assertNothingSent();
    }

    public function test_an_empty_action_hangs_up(): void
    {
        // The campaign sets no Unclear action: an empty action at call time means HANGUP (what the form shows).
        $this->postAction(['result' => 'unknown', 'beep' => false])
            ->assertOk()->assertJson(['action' => 'hangup']);
    }

    public function test_unknown_continue_keeps_the_call(): void
    {
        $this->campaignAction('action_unknown', 'CONTINUE');

        $this->postAction(['result' => 'unknown', 'beep' => false])
            ->assertOk()->assertJson(['action' => 'continue']);

        $this->assertSame(0, $this->switches());
        Http::assertNotSent(fn (HttpRequest $r) => $this->isDisconnect($r));
    }

    public function test_a_human_result_is_never_acted_on(): void
    {
        $this->postAction(['result' => 'human', 'beep' => false])
            ->assertOk()->assertJson(['action' => 'continue']);

        $this->assertSame(0, $this->switches());
        Http::assertNotSent(fn (HttpRequest $r) => $this->isDisconnect($r));
    }

    public static function endedCallActions(): array
    {
        return ['hang up' => ['HANGUP'], 're-route' => ['CONTINUE']];
    }

    #[DataProvider('endedCallActions')]
    public function test_an_ended_call_is_recorded_and_gets_no_further_updates(string $action): void
    {
        $this->campaignAction('action_voicemail', $action);
        Cache::put(CloudonixWebhookController::deletedSessionKey($this->session->organization_id, 'sess-live-1'), true, 60);

        $this->postAction(['result' => 'voicemail', 'beep' => true])->assertOk()->assertExactJson(['status' => 'ok']);

        Http::assertNothingSent();
        $this->assertSame('voicemail', OrganizationScope::bypass(fn () => $this->session->fresh()->amd_result));
    }

    public function test_a_late_no_beep_callback_does_not_overwrite_the_beep_result(): void
    {
        $this->postAction(['result' => 'voicemail', 'beep' => true, 'confidence' => 0.9])->assertOk();
        $this->postAction(['result' => 'voicemail', 'beep' => false, 'confidence' => 0.4])->assertOk();

        $stored = OrganizationScope::bypass(fn () => $this->session->fresh()->amd_confidence);
        $this->assertEqualsWithDelta(0.9, (float) $stored, 0.001);
    }

    public function test_unknown_session_is_rejected(): void
    {
        $this->postAction(['session' => 'sess-unknown'])->assertNotFound();
    }

    private function campaignAction(string $column, string $value): void
    {
        OrganizationScope::bypass(fn () => AutoDialerCampaign::whereKey($this->session->campaign_id)->update([$column => $value]));
    }

    private function switches(): int
    {
        return Http::recorded(fn (HttpRequest $r) => str_ends_with($r->url(), '/application'))->count();
    }

    private function isDisconnect(HttpRequest $request): bool
    {
        return $request->method() === 'DELETE';
    }
}
