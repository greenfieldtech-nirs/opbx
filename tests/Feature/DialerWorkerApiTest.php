<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AiCallAttemptSource;
use App\Enums\CampaignStatus;
use App\Enums\DestinationStatus;
use App\Enums\ListStatus;
use App\Enums\UserRole;
use App\Models\AiAssistant;
use App\Models\AiCallAttempt;
use App\Models\AutoDialerCallSession;
use App\Models\AutoDialerCampaign;
use App\Models\AutoDialerDestination;
use App\Models\AutoDialerList;
use App\Models\CloudonixSettings;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Models\User;
use App\Scopes\OrganizationScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\TestCase;

/**
 * Dialer Worker API Feature Tests
 *
 * Tests the complete worker API for auto dialer campaign execution.
 * These endpoints are used by the Go-based worker service.
 */
class DialerWorkerApiTest extends TestCase
{
    use RefreshDatabase;

    private const WORKER_TOKEN = 'test-worker-token-123';

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('services.dialer_worker.token', self::WORKER_TOKEN);

        $this->organization = Organization::factory()->create();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    /**
     * Helper: Make authenticated request to worker API
     */
    private function workerRequest(string $method, string $uri, array $data = []): TestResponse
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.self::WORKER_TOKEN,
            'Accept' => 'application/json',
        ])->json($method, '/api/v1/dialer/worker'.$uri, $data);
    }

    /**
     * Helper: Create a campaign with an assigned list and destinations
     */
    private function createCampaignWithDestinations(
        array $campaignAttrs = [],
        int $destinationCount = 1,
        array $destinationAttrs = []
    ): array {
        $campaign = AutoDialerCampaign::factory()->create(array_merge([
            'organization_id' => $this->organization->id,
        ], $campaignAttrs));

        $list = AutoDialerList::factory()->create([
            'organization_id' => $this->organization->id,
            'campaign_id' => $campaign->id,
            'used_by_campaign_id' => $campaign->id,
            'status' => ListStatus::IN_USE,
            'used_at' => now(),
        ]);

        $destinations = [];
        foreach (range(1, $destinationCount) as $i) {
            $destinations[] = AutoDialerDestination::factory()->create(array_merge([
                'organization_id' => $this->organization->id,
                'list_id' => $list->id,
            ], $destinationAttrs));
        }

        return [$campaign, $list, $destinations];
    }

    // ═══════════════════════════════════════════════════════════
    // HEALTH CHECK TESTS
    // ═══════════════════════════════════════════════════════════

    public function test_health_check_returns_ok(): void
    {
        $response = $this->workerRequest('GET', '/health');

        $response->assertOk()
            ->assertJson([
                'status' => 'healthy',
            ]);
    }

    public function test_health_check_requires_authentication(): void
    {
        $response = $this->getJson('/api/v1/dialer/worker/health');

        $response->assertUnauthorized();
    }

    // ═══════════════════════════════════════════════════════════
    // ACTIVE CAMPAIGNS TESTS
    // ═══════════════════════════════════════════════════════════

    public function test_get_active_campaigns_returns_running_campaigns(): void
    {
        $today = strtolower(now()->format('l'));

        [$campaign] = $this->createCampaignWithDestinations([
            'status' => CampaignStatus::ACTIVE,
            'start_date' => now()->subDay(),
            'end_date' => now()->addDay(),
            'schedule' => [
                $today => [
                    'enabled' => true,
                    'time_ranges' => [
                        ['start_time' => '00:00', 'end_time' => '23:59'],
                    ],
                ],
            ],
        ]);

        $response = $this->workerRequest('GET', '/campaigns/active');

        $response->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_get_active_campaigns_excludes_paused_campaigns(): void
    {
        $this->createCampaignWithDestinations([
            'status' => CampaignStatus::PAUSED,
        ]);

        $response = $this->workerRequest('GET', '/campaigns/active');

        $response->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_get_active_campaigns_excludes_outside_schedule(): void
    {
        // Create campaign with schedule that doesn't include current time
        $this->createCampaignWithDestinations([
            'status' => CampaignStatus::ACTIVE,
            'start_date' => now()->subDay(),
            'end_date' => now()->addDay(),
            'schedule' => [
                'monday' => [
                    'enabled' => false,
                    'time_ranges' => [],
                ],
                'tuesday' => [
                    'enabled' => false,
                    'time_ranges' => [],
                ],
                'wednesday' => [
                    'enabled' => false,
                    'time_ranges' => [],
                ],
                'thursday' => [
                    'enabled' => false,
                    'time_ranges' => [],
                ],
                'friday' => [
                    'enabled' => false,
                    'time_ranges' => [],
                ],
                'saturday' => [
                    'enabled' => false,
                    'time_ranges' => [],
                ],
                'sunday' => [
                    'enabled' => false,
                    'time_ranges' => [],
                ],
            ],
        ]);

        $response = $this->workerRequest('GET', '/campaigns/active');

        $response->assertOk()
            ->assertJsonCount(0, 'data');
    }

    // ═══════════════════════════════════════════════════════════
    // PENDING DESTINATIONS TESTS
    // ═══════════════════════════════════════════════════════════

    public function test_get_pending_destinations_returns_pending_items(): void
    {
        [$campaign] = $this->createCampaignWithDestinations([
            'status' => CampaignStatus::ACTIVE,
            'max_dial_attempts' => 3,
        ], 2);

        // Get or create a list for this campaign
        $list = AutoDialerList::where('campaign_id', $campaign->id)->first()
            ?? AutoDialerList::factory()->create([
                'organization_id' => $this->organization->id,
                'campaign_id' => $campaign->id,
            ]);

        // Create destinations with different statuses
        AutoDialerDestination::factory()->create([
            'organization_id' => $this->organization->id,
            'list_id' => $list->id,
            'status' => DestinationStatus::PENDING,
            'phone_number' => '+1234567890',
        ]);

        $response = $this->workerRequest('GET', "/campaigns/{$campaign->id}/destinations/pending");

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [],
                'meta' => ['total', 'limit', 'offset'],
            ]);
    }

    public function test_get_pending_destinations_limits_count(): void
    {
        [$campaign] = $this->createCampaignWithDestinations([
            'status' => CampaignStatus::ACTIVE,
        ], 5, [
            'status' => DestinationStatus::PENDING,
        ]);

        $response = $this->workerRequest('GET', "/campaigns/{$campaign->id}/destinations/pending?limit=3");

        $response->assertOk();
        $data = $response->json('data');
        $this->assertLessThanOrEqual(3, count($data));
    }

    public function test_get_pending_destinations_for_campaign_without_lists(): void
    {
        $campaign = AutoDialerCampaign::factory()->create([
            'organization_id' => $this->organization->id,
            'status' => CampaignStatus::ACTIVE,
        ]);

        $response = $this->workerRequest('GET', "/campaigns/{$campaign->id}/destinations/pending");

        $response->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0);
    }

    // ═══════════════════════════════════════════════════════════
    // RETRY DESTINATIONS TESTS
    // ═══════════════════════════════════════════════════════════

    public function test_get_retry_destinations_returns_retry_eligible_items(): void
    {
        [$campaign, $list] = $this->createCampaignWithDestinations([
            'status' => CampaignStatus::ACTIVE,
            'max_dial_attempts' => 3,
        ], 1);

        // Create failed destination with past retry time
        AutoDialerDestination::factory()->create([
            'organization_id' => $this->organization->id,
            'list_id' => $list->id,
            'status' => DestinationStatus::FAILED,
            'phone_number' => '+1234567890',
            'last_disposition' => 'busy',
            'dial_attempts' => 1,
            'next_retry_at' => now()->subMinute(),
        ]);

        // Create failed destination with future retry time (should not be returned)
        AutoDialerDestination::factory()->create([
            'organization_id' => $this->organization->id,
            'list_id' => $list->id,
            'status' => DestinationStatus::FAILED,
            'phone_number' => '+1987654321',
            'last_disposition' => 'busy',
            'dial_attempts' => 1,
            'next_retry_at' => now()->addHour(),
        ]);

        $response = $this->workerRequest('GET', "/campaigns/{$campaign->id}/destinations/retry");

        $response->assertOk();
        $data = $response->json('data');
        $this->assertCount(1, $data);
        $this->assertEquals('+1234567890', $data[0]['phone_number']);
    }

    public function test_get_retry_destinations_exceeds_max_attempts(): void
    {
        [$campaign, $list] = $this->createCampaignWithDestinations([
            'status' => CampaignStatus::ACTIVE,
            'max_dial_attempts' => 2,
        ]);

        // Create destination that has exceeded max attempts
        AutoDialerDestination::factory()->create([
            'organization_id' => $this->organization->id,
            'list_id' => $list->id,
            'status' => DestinationStatus::FAILED,
            'last_disposition' => 'busy',
            'dial_attempts' => 3, // Exceeds max_dial_attempts of 2
            'next_retry_at' => now()->subMinute(),
        ]);

        $response = $this->workerRequest('GET', "/campaigns/{$campaign->id}/destinations/retry");

        $response->assertOk()
            ->assertJsonCount(0, 'data');
    }

    // ═══════════════════════════════════════════════════════════
    // CALL INITIATION TESTS
    // ═══════════════════════════════════════════════════════════

    public function test_initiate_call_creates_session(): void
    {
        [$campaign, $list, $destinations] = $this->createCampaignWithDestinations([
            'status' => CampaignStatus::ACTIVE,
            'caller_id' => '+15551234567',
            'routing_destination_type' => 'ai_assistant',
            'routing_destination_id' => 1,
        ], 1, [
            'status' => DestinationStatus::PENDING,
            'phone_number' => '+1234567890',
        ]);

        CloudonixSettings::factory()->create([
            'organization_id' => $this->organization->id,
        ]);

        config(['cloudonix.api.base_url' => 'https://api.cloudonix.io']);
        $this->allowDestinationsWithPrefix('+1');

        Http::fake([
            'api.cloudonix.io/*' => Http::response(['id' => 'call-test-123', 'token' => 'sess-test-123'], 200),
        ]);

        $destination = $destinations[0];

        $response = $this->workerRequest('POST', '/calls/initiate', [
            'destination_id' => $destination->id,
            'campaign_id' => $campaign->id,
            'phone_number' => $destination->phone_number,
            'worker_id' => 'worker-001',
            'initiated_at' => now()->toIso8601String(),
        ]);

        $response->assertCreated()
            ->assertJsonStructure([
                'message',
                'data' => [
                    'session_id',
                    'call_id',
                ],
            ]);

        // Verify destination status was updated (bypass scope)
        $destinationStatus = OrganizationScope::bypass(fn () => AutoDialerDestination::find($destination->id)?->status);
        $this->assertEquals(DestinationStatus::DIALING, $destinationStatus);

        // Verify session was created (bypass scope)
        $session = OrganizationScope::bypass(
            fn () => AutoDialerCallSession::where('destination_id', $destination->id)->first()
        );
        $this->assertNotNull($session);
        $this->assertEquals('worker-001', $session->worker_id);
    }

    public function test_initiate_records_the_ai_assistant_for_the_ai_monitor(): void
    {
        [$campaign, $destination] = $this->initiateFixture();
        $assistant = AiAssistant::factory()->create([
            'organization_id' => $this->organization->id,
            'provider' => 'retell',
            'protocol' => 'sip',
            'configuration' => ['phone_number' => '+12127773456'],
            'status' => 'active',
        ]);
        OrganizationScope::bypass(fn () => $campaign->update(['routing_destination_id' => $assistant->id]));
        Http::fake(['api.cloudonix.io/*' => Http::response(['id' => 'call-test-123', 'token' => 'sess-ai-1'], 200)]);

        $this->workerRequest('POST', '/calls/initiate', $this->initiatePayload($campaign, $destination))->assertCreated();

        $attempt = AiCallAttempt::withoutGlobalScope(OrganizationScope::class)->sole();
        $this->assertSame($assistant->id, $attempt->ai_assistant_id);
        $this->assertSame('sess-ai-1', $attempt->call_id);
        $this->assertSame(AiCallAttemptSource::AUTO_DIALER, $attempt->source);
    }

    /** @return array{0: AutoDialerCampaign, 1: AutoDialerDestination} */
    private function initiateFixture(): array
    {
        [$campaign, , $destinations] = $this->createCampaignWithDestinations([
            'status' => CampaignStatus::ACTIVE,
            'caller_id' => '+15551234567',
            'routing_destination_type' => 'ai_assistant',
            'routing_destination_id' => 1,
        ], 1, ['status' => DestinationStatus::PENDING, 'phone_number' => '+1234567890']);

        CloudonixSettings::factory()->create(['organization_id' => $this->organization->id]);
        config(['cloudonix.api.base_url' => 'https://api.cloudonix.io']);
        $this->allowDestinationsWithPrefix('+1');

        return [$campaign, $destinations[0]];
    }

    private function allowDestinationsWithPrefix(string $prefix, ?string $trunk = 'trunk-a'): OutboundWhitelist
    {
        return OutboundWhitelist::factory()->create([
            'organization_id' => $this->organization->id,
            'destination_country' => $prefix, // a calling-code rule such as '+1'
            'destination_prefix' => null,
            'outbound_trunk_name' => $trunk,
            'status' => 'active',
        ]);
    }

    public function test_unmatched_destination_is_not_dialed_and_is_marked_invalid(): void
    {
        [$campaign, $destination] = $this->initiateFixture();
        OrganizationScope::bypass(fn () => OutboundWhitelist::query()->delete());
        $this->allowDestinationsWithPrefix('+44');
        Http::fake();

        $response = $this->workerRequest('POST', '/calls/initiate', $this->initiatePayload($campaign, $destination));

        $response->assertStatus(409)->assertJsonPath('reason', 'not_whitelisted');
        Http::assertNothingSent();
        $fresh = OrganizationScope::bypass(fn () => AutoDialerDestination::find($destination->id));
        $this->assertSame(DestinationStatus::INVALID, $fresh->status);
        $this->assertSame('not_whitelisted', $fresh->last_error);
        $this->workerRequest('GET', "/campaigns/{$campaign->id}/destinations/pending")->assertJsonCount(0, 'data');
    }

    public function test_matched_destination_is_dialed_on_the_rule_trunk(): void
    {
        [$campaign, $destination] = $this->initiateFixture();
        Http::fake(['api.cloudonix.io/*' => Http::response(['id' => 'call-1', 'token' => 'sess-1'], 200)]);

        $this->workerRequest('POST', '/calls/initiate', $this->initiatePayload($campaign, $destination))->assertCreated();

        Http::assertSent(fn ($request) => ($request['trunk'] ?? null) === 'trunk-a');
    }

    public function test_rule_without_trunk_still_dials_on_default_routing(): void
    {
        [$campaign, $destination] = $this->initiateFixture();
        OrganizationScope::bypass(fn () => OutboundWhitelist::query()->update(['outbound_trunk_name' => '']));
        Http::fake(['api.cloudonix.io/*' => Http::response(['id' => 'call-1', 'token' => 'sess-1'], 200)]);

        $this->workerRequest('POST', '/calls/initiate', $this->initiatePayload($campaign, $destination))->assertCreated();

        Http::assertSent(fn ($request) => ! isset($request['trunk']));
    }

    public function test_rule_deactivated_between_destinations_stops_the_later_one(): void
    {
        [$campaign, $first] = $this->initiateFixture();
        $second = AutoDialerDestination::factory()->create([
            'organization_id' => $campaign->organization_id,
            'list_id' => $first->list_id,
            'status' => DestinationStatus::PENDING,
            'phone_number' => '+12025550123',
        ]);
        Http::fake(['api.cloudonix.io/*' => Http::response(['id' => 'call-1', 'token' => 'sess-1'], 200)]);

        $this->workerRequest('POST', '/calls/initiate', $this->initiatePayload($campaign, $first))->assertCreated();
        OrganizationScope::bypass(fn () => OutboundWhitelist::query()->update(['status' => 'inactive']));
        $this->workerRequest('POST', '/calls/initiate', $this->initiatePayload($campaign, $second))->assertStatus(409);

        Http::assertSentCount(1);
        $fresh = OrganizationScope::bypass(fn () => AutoDialerDestination::find($second->id));
        $this->assertSame(DestinationStatus::INVALID, $fresh->status);
    }

    public function test_refusal_log_carries_no_full_number(): void
    {
        [$campaign, $destination] = $this->initiateFixture();
        OrganizationScope::bypass(fn () => OutboundWhitelist::query()->delete());
        Http::fake();
        Log::spy();

        $this->workerRequest('POST', '/calls/initiate', $this->initiatePayload($campaign, $destination));

        Log::shouldHaveReceived('warning')->withArgs(
            fn ($message, $context = []) => str_contains($message, 'refused')
                && ! str_contains(json_encode($context), '1234567890')
                && ($context['destination'] ?? null) === '***7890'
        )->once();
        $this->addToAssertionCount(1); // the Mockery expectation above is the assertion
    }

    public function test_refused_destination_is_listed_as_invalid_with_its_reason(): void
    {
        [$campaign, $destination] = $this->initiateFixture();
        OrganizationScope::bypass(fn () => OutboundWhitelist::query()->delete());
        Http::fake();
        $this->workerRequest('POST', '/calls/initiate', $this->initiatePayload($campaign, $destination))->assertStatus(409);

        $owner = User::factory()->create(['organization_id' => $this->organization->id, 'role' => UserRole::OWNER]);
        $this->actingAs($owner)
            ->getJson("/api/v1/auto-dialer-campaigns/{$campaign->id}/destinations")
            ->assertOk()
            ->assertJsonPath('data.data.0.status', 'invalid')
            ->assertJsonPath('data.data.0.last_error', 'not_whitelisted');
    }

    public function test_distribution_list_destinations_show_the_refusal_reason(): void
    {
        [$campaign, $destination] = $this->initiateFixture();
        OrganizationScope::bypass(fn () => OutboundWhitelist::query()->delete());
        Http::fake();
        $this->workerRequest('POST', '/calls/initiate', $this->initiatePayload($campaign, $destination))->assertStatus(409);

        $owner = User::factory()->create(['organization_id' => $this->organization->id, 'role' => UserRole::OWNER]);
        $this->actingAs($owner)
            ->getJson("/api/v1/auto-dialer-campaigns/lists/{$destination->list_id}/destinations")
            ->assertOk()
            ->assertJsonPath('data.0.status', 'invalid')
            ->assertJsonPath('data.0.last_error', 'not_whitelisted');
    }

    public function test_destination_list_filters_by_status(): void
    {
        [$campaign, $destination] = $this->initiateFixture();
        OrganizationScope::bypass(fn () => AutoDialerDestination::whereKey($destination->id)->update(['status' => DestinationStatus::INVALID]));

        $owner = User::factory()->create(['organization_id' => $this->organization->id, 'role' => UserRole::OWNER]);
        $this->actingAs($owner)
            ->getJson("/api/v1/auto-dialer-campaigns/{$campaign->id}/destinations?status=invalid")
            ->assertOk()
            ->assertJsonCount(1, 'data.data');
    }

    public function test_destination_of_another_organization_is_not_dialed(): void
    {
        [$campaign] = $this->initiateFixture();
        $otherOrg = Organization::factory()->create();
        $otherList = AutoDialerList::factory()->create(['organization_id' => $otherOrg->id]);
        $foreign = AutoDialerDestination::factory()->create([
            'organization_id' => $otherOrg->id,
            'list_id' => $otherList->id,
            'status' => DestinationStatus::PENDING,
            'phone_number' => '+12025550123',
        ]);
        Http::fake();

        $this->workerRequest('POST', '/calls/initiate', $this->initiatePayload($campaign, $foreign))->assertNotFound();

        Http::assertNothingSent();
        $fresh = OrganizationScope::bypass(fn () => AutoDialerDestination::find($foreign->id));
        $this->assertSame(DestinationStatus::PENDING, $fresh->status);
    }

    public function test_destination_of_another_campaign_in_the_same_organization_is_not_dialed(): void
    {
        [$campaign] = $this->initiateFixture();
        [, , $others] = $this->createCampaignWithDestinations(['status' => CampaignStatus::ACTIVE], 1, ['status' => DestinationStatus::PENDING]);
        Http::fake();

        $this->workerRequest('POST', '/calls/initiate', $this->initiatePayload($campaign, $others[0]))->assertNotFound();

        Http::assertNothingSent();
    }

    private function initiatePayload(AutoDialerCampaign $campaign, AutoDialerDestination $destination): array
    {
        return [
            'destination_id' => $destination->id,
            'campaign_id' => $campaign->id,
            'phone_number' => $destination->phone_number,
            'worker_id' => 'worker-001',
            'initiated_at' => now()->toIso8601String(),
        ];
    }

    public function test_second_initiate_for_same_destination_gets_409_and_cloudonix_is_called_once(): void
    {
        [$campaign, $destination] = $this->initiateFixture();
        Http::fake(['api.cloudonix.io/*' => Http::response(['id' => 'call-1', 'token' => 'sess-1'], 200)]);

        $this->workerRequest('POST', '/calls/initiate', $this->initiatePayload($campaign, $destination))->assertCreated();
        $this->workerRequest('POST', '/calls/initiate', $this->initiatePayload($campaign, $destination))->assertStatus(409);

        Http::assertSentCount(1);
        $fresh = OrganizationScope::bypass(fn () => AutoDialerDestination::find($destination->id));
        $this->assertSame(1, $fresh->dial_attempts);
    }

    public function test_failed_cloudonix_call_reverts_destination_to_pending_with_attempt_counted(): void
    {
        [$campaign, $destination] = $this->initiateFixture();
        Http::fake(['api.cloudonix.io/*' => Http::response(['error' => 'boom'], 500)]);

        $this->workerRequest('POST', '/calls/initiate', $this->initiatePayload($campaign, $destination))->assertStatus(500);

        $fresh = OrganizationScope::bypass(fn () => AutoDialerDestination::find($destination->id));
        $this->assertSame(DestinationStatus::PENDING, $fresh->status);
        $this->assertSame(1, $fresh->dial_attempts);
        $this->assertNotNull($fresh->last_error);
    }

    public function test_destination_fails_after_consecutive_initiate_errors_and_is_excluded(): void
    {
        [$campaign, $destination] = $this->initiateFixture();
        Http::fake(['api.cloudonix.io/*' => Http::response(['error' => 'boom'], 500)]);

        foreach (range(1, 3) as $i) {
            $this->workerRequest('POST', '/calls/initiate', $this->initiatePayload($campaign, $destination))->assertStatus(500);
            // Skip the backoff wait between attempts.
            OrganizationScope::bypass(fn () => AutoDialerDestination::whereKey($destination->id)->update(['next_retry_at' => null]));
        }

        $fresh = OrganizationScope::bypass(fn () => AutoDialerDestination::find($destination->id));
        $this->assertSame(DestinationStatus::FAILED, $fresh->status);
        $this->assertSame(3, $fresh->consecutive_initiate_failures);
        $this->workerRequest('GET', "/campaigns/{$campaign->id}/destinations/pending")->assertJsonCount(0, 'data');
    }

    public function test_failed_initiate_backs_off_so_the_destination_is_not_pending_yet(): void
    {
        [$campaign, $destination] = $this->initiateFixture();
        Http::fake(['api.cloudonix.io/*' => Http::response(['error' => 'boom'], 500)]);

        $this->workerRequest('POST', '/calls/initiate', $this->initiatePayload($campaign, $destination))->assertStatus(500);

        $fresh = OrganizationScope::bypass(fn () => AutoDialerDestination::find($destination->id));
        $this->assertSame(DestinationStatus::PENDING, $fresh->status);
        $this->assertTrue($fresh->next_retry_at->isFuture());
        $this->workerRequest('GET', "/campaigns/{$campaign->id}/destinations/pending")->assertJsonCount(0, 'data');
    }

    public function test_replayed_idempotency_key_returns_original_response_without_dialling_again(): void
    {
        [$campaign, $destination] = $this->initiateFixture();
        Http::fake(['api.cloudonix.io/*' => Http::response(['id' => 'call-1', 'token' => 'sess-1'], 200)]);
        $headers = ['Idempotency-Key' => 'abc-123'];

        $first = $this->withHeaders($headers)->workerRequest('POST', '/calls/initiate', $this->initiatePayload($campaign, $destination));
        $second = $this->withHeaders($headers)->workerRequest('POST', '/calls/initiate', $this->initiatePayload($campaign, $destination));

        $first->assertCreated();
        $second->assertCreated();
        $this->assertSame($first->json('data.session_id'), $second->json('data.session_id'));
        Http::assertSentCount(1);
    }

    public function test_initiate_call_returns_404_for_invalid_destination(): void
    {
        [$campaign] = $this->createCampaignWithDestinations([
            'status' => CampaignStatus::ACTIVE,
        ]);

        $response = $this->workerRequest('POST', '/calls/initiate', [
            'destination_id' => 99999, // Non-existent
            'campaign_id' => $campaign->id,
            'phone_number' => '+1234567890',
            'worker_id' => 'worker-001',
            'initiated_at' => now()->toIso8601String(),
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['destination_id']);
    }

    public function test_initiate_call_validates_required_fields(): void
    {
        $response = $this->workerRequest('POST', '/calls/initiate', [
            // Missing required fields
            'campaign_id' => 1,
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['destination_id', 'phone_number', 'worker_id', 'initiated_at']);
    }

    // ═══════════════════════════════════════════════════════════
    // CALL STATUS UPDATE TESTS
    // ═══════════════════════════════════════════════════════════

    public function test_update_call_status_to_completed(): void
    {
        [$campaign] = $this->createCampaignWithDestinations([
            'status' => CampaignStatus::ACTIVE,
            'completed_calls' => 0,
        ], 1, [
            'status' => DestinationStatus::DIALING,
        ]);

        $destinationId = OrganizationScope::bypass(function () {
            return AutoDialerDestination::where('status', DestinationStatus::DIALING)->first()?->id;
        });
        $this->assertNotNull($destinationId, 'Destination should exist');

        $session = AutoDialerCallSession::factory()->create([
            'organization_id' => $this->organization->id,
            'campaign_id' => $campaign->id,
            'destination_id' => $destinationId,
            'status' => 'initiated',
        ]);

        $response = $this->workerRequest('PATCH', "/calls/{$session->id}/status", [
            'status' => 'completed',
            'disposition' => 'answered',
            'duration' => 120,
            'billsec' => 115,
            'recording_url' => 'https://recordings.example.com/call-123.mp3',
            'completed_at' => now()->toIso8601String(),
        ]);

        $response->assertOk();

        // Verify session was updated
        $sessionStatus = OrganizationScope::bypass(fn () => $session->fresh()?->status);
        $this->assertEquals('completed', $sessionStatus);

        // Verify destination was updated
        $destinationStatus = OrganizationScope::bypass(function () use ($destinationId) {
            return AutoDialerDestination::find($destinationId)?->status;
        });
        $this->assertEquals(DestinationStatus::COMPLETED, $destinationStatus);
    }

    public function test_update_call_status_to_failed_with_retryable_disposition(): void
    {
        [$campaign] = $this->createCampaignWithDestinations([
            'status' => CampaignStatus::ACTIVE,
            'max_dial_attempts' => 3,
            'retry_on_busy_no_answer' => true,
        ], 1, [
            'status' => DestinationStatus::DIALING,
            'dial_attempts' => 1,
        ]);

        $destinationId = OrganizationScope::bypass(function () {
            return AutoDialerDestination::where('status', DestinationStatus::DIALING)->first()?->id;
        });
        $this->assertNotNull($destinationId, 'Destination should exist');

        $session = AutoDialerCallSession::factory()->create([
            'organization_id' => $this->organization->id,
            'campaign_id' => $campaign->id,
            'destination_id' => $destinationId,
            'status' => 'initiated',
        ]);

        $response = $this->workerRequest('PATCH', "/calls/{$session->id}/status", [
            'status' => 'failed',
            'disposition' => 'busy',
            'duration' => 0,
            'completed_at' => now()->toIso8601String(),
        ]);

        $response->assertOk();

        // Verify destination is set for retry
        $nextRetry = OrganizationScope::bypass(function () use ($destinationId) {
            return AutoDialerDestination::find($destinationId)?->next_retry_at;
        });
        $this->assertNotNull($nextRetry);
    }

    public function test_update_call_status_to_failed_with_non_retryable_disposition(): void
    {
        [$campaign] = $this->createCampaignWithDestinations([
            'status' => CampaignStatus::ACTIVE,
        ], 1, [
            'status' => DestinationStatus::DIALING,
        ]);

        $destinationId = OrganizationScope::bypass(function () {
            return AutoDialerDestination::where('status', DestinationStatus::DIALING)->first()?->id;
        });
        $this->assertNotNull($destinationId, 'Destination should exist');

        $session = AutoDialerCallSession::factory()->create([
            'organization_id' => $this->organization->id,
            'campaign_id' => $campaign->id,
            'destination_id' => $destinationId,
            'status' => 'initiated',
        ]);

        $response = $this->workerRequest('PATCH', "/calls/{$session->id}/status", [
            'status' => 'failed',
            'disposition' => 'congestion',
            'duration' => 0,
            'completed_at' => now()->toIso8601String(),
        ]);

        $response->assertOk();

        // Verify destination is marked as failed (no retry scheduled)
        $destinationData = OrganizationScope::bypass(function () use ($destinationId) {
            $dest = AutoDialerDestination::find($destinationId);

            return [
                'status' => $dest?->status,
                'next_retry_at' => $dest?->next_retry_at,
            ];
        });
        $this->assertEquals(DestinationStatus::FAILED, $destinationData['status']);
        $this->assertNull($destinationData['next_retry_at']);
    }

    // ═══════════════════════════════════════════════════════════
    // PAUSE CAMPAIGN TESTS
    // ═══════════════════════════════════════════════════════════

    public function test_pause_campaign_sets_status_to_paused(): void
    {
        [$campaign] = $this->createCampaignWithDestinations([
            'status' => CampaignStatus::ACTIVE,
        ]);

        $response = $this->workerRequest('POST', "/campaigns/{$campaign->id}/pause", [
            'reason' => 'High failure rate detected',
            'paused_by' => 'worker-001',
        ]);

        $response->assertOk()
            ->assertJson([
                'message' => 'Campaign paused',
                'data' => [
                    'campaign_id' => $campaign->id,
                    'status' => 'paused',
                ],
            ]);

        $campaign->refresh();
        $this->assertEquals(CampaignStatus::PAUSED, $campaign->status);
    }

    public function test_pause_non_existent_campaign_returns_404(): void
    {
        $response = $this->workerRequest('POST', '/campaigns/99999/pause', [
            'reason' => 'Test',
            'paused_by' => 'worker-001',
        ]);

        $response->assertNotFound();
    }

    public function test_pause_campaign_validates_required_fields(): void
    {
        [$campaign] = $this->createCampaignWithDestinations([
            'status' => CampaignStatus::ACTIVE,
        ]);

        $response = $this->workerRequest('POST', "/campaigns/{$campaign->id}/pause", [
            // Missing reason and paused_by
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['reason', 'paused_by']);
    }

    // ═══════════════════════════════════════════════════════════
    // STATE PERSISTENCE TESTS
    // ═══════════════════════════════════════════════════════════

    public function test_persist_state_stores_in_cache(): void
    {
        $state = [
            'worker_id' => 'worker-001',
            'active_calls' => [
                ['destination_id' => 1, 'session_id' => 'sess-123'],
            ],
            'retry_queue' => [],
            'campaign_states' => [],
            'last_updated' => now()->toIso8601String(),
        ];

        $response = $this->workerRequest('POST', '/state/persist', $state);

        $response->assertOk()
            ->assertJson([
                'message' => 'State persisted successfully',
            ]);
    }

    public function test_get_state_retrieves_from_cache(): void
    {
        $state = [
            'worker_id' => 'worker-001',
            'active_calls' => [],
            'retry_queue' => [],
            'campaign_states' => [],
            'last_updated' => now()->toIso8601String(),
        ];

        // First persist the state
        $this->workerRequest('POST', '/state/persist', $state);

        // Then retrieve it
        $response = $this->workerRequest('GET', '/state/worker-001');

        $response->assertOk()
            ->assertJson([
                'data' => $state,
            ]);
    }

    public function test_get_state_returns_404_for_missing_state(): void
    {
        $response = $this->workerRequest('GET', '/state/non-existent-worker');

        $response->assertNotFound()
            ->assertJson([
                'error' => 'State not found',
            ]);
    }

    public function test_persist_state_validates_required_fields(): void
    {
        $response = $this->workerRequest('POST', '/state/persist', [
            // Missing required fields
            'worker_id' => 'worker-001',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['active_calls', 'retry_queue', 'campaign_states', 'last_updated']);
    }

    // ═══════════════════════════════════════════════════════════
    // AUTHENTICATION TESTS
    // ═══════════════════════════════════════════════════════════

    public function test_all_endpoints_require_valid_token(): void
    {
        [$campaign] = $this->createCampaignWithDestinations([
            'status' => CampaignStatus::ACTIVE,
        ]);

        $endpoints = [
            ['GET', '/health'],
            ['GET', '/campaigns/active'],
            ['GET', "/campaigns/{$campaign->id}/destinations/pending"],
            ['GET', "/campaigns/{$campaign->id}/destinations/retry"],
            ['POST', '/calls/initiate'],
            ['POST', "/campaigns/{$campaign->id}/pause"],
            ['POST', '/state/persist'],
            ['GET', '/state/worker-001'],
        ];

        foreach ($endpoints as [$method, $uri]) {
            // Test without token
            $response = $this->json($method, '/api/v1/dialer/worker'.$uri);
            $response->assertUnauthorized();

            // Test with invalid token
            $response = $this->withHeaders([
                'Authorization' => 'Bearer invalid-token',
            ])->json($method, '/api/v1/dialer/worker'.$uri);
            $response->assertUnauthorized();
        }
    }

    public function test_secondary_token_is_accepted(): void
    {
        // Set both tokens for rotation testing
        Config::set('services.dialer_worker.token', 'primary-token');
        Config::set('services.dialer_worker.token_secondary', 'secondary-token');

        $response = $this->withHeaders([
            'Authorization' => 'Bearer secondary-token',
            'Accept' => 'application/json',
        ])->getJson('/api/v1/dialer/worker/health');

        $response->assertOk();
    }

    public function test_update_call_status_without_disposition(): void
    {
        [$campaign] = $this->createCampaignWithDestinations([
            'status' => CampaignStatus::ACTIVE,
        ], 1, [
            'status' => DestinationStatus::DIALING,
        ]);

        $destinationId = OrganizationScope::bypass(
            fn () => AutoDialerDestination::where('status', DestinationStatus::DIALING)->first()?->id
        );

        $session = AutoDialerCallSession::factory()->create([
            'organization_id' => $this->organization->id,
            'campaign_id' => $campaign->id,
            'destination_id' => $destinationId,
            'status' => 'initiated',
            'disposition' => 'answered',
        ]);

        $this->workerRequest('PATCH', "/calls/{$session->id}/status", ['status' => 'ringing'])
            ->assertOk()
            ->assertJsonPath('data.destination_status', DestinationStatus::PENDING->value);

        $fresh = OrganizationScope::bypass(fn () => $session->fresh());
        $this->assertSame('ringing', $fresh->status);
        // An update without a disposition leaves the stored one alone.
        $this->assertSame('answered', $fresh->disposition);

        // ...and does not touch the destination.
        $this->assertEquals(
            DestinationStatus::DIALING,
            OrganizationScope::bypass(fn () => AutoDialerDestination::find($destinationId)?->status)
        );
    }
}
