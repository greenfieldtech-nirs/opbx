<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationStatus;
use App\Enums\GrantableResource;
use App\Enums\UserRole;
use App\Models\CallOrigination;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\CallOrigination\Support\FakesCloudonixOrigination;
use Tests\TestCase;

final class CallOriginationShowTest extends TestCase
{
    use FakesCloudonixOrigination;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrigination();
    }

    private function readToken(): string
    {
        return $this->keyWith([['resource' => 'call-originations', 'level' => 'read']])[1];
    }

    private function show(string $token, string $id): TestResponse
    {
        return $this->withToken($token)->getJson('/api/v1/call-originations/'.$id);
    }

    /** @return array<string, array{string}> */
    public static function lifecycleStates(): array
    {
        return [
            'origin ringing' => ['originRinging'],
            'connected' => ['connected'],
            'ended' => ['ended'],
        ];
    }

    #[DataProvider('lifecycleStates')]
    public function test_a_read_key_gets_the_record_in_each_lifecycle_state(string $state): void
    {
        $call = CallOrigination::factory()->{$state}()->create(['organization_id' => $this->org->id]);

        $response = $this->show($this->readToken(), $call->uuid)->assertOk();

        $response->assertJsonPath('data.id', $call->uuid)
            ->assertJsonPath('data.status', $call->status->value)
            ->assertJsonPath('data.outcome', $call->outcome?->value)
            ->assertJsonPath('data.created_at', $call->created_at->toIso8601String())
            ->assertJsonPath('data.answered_at', $call->answered_at?->toIso8601String())
            ->assertJsonPath('data.ended_at', $call->ended_at?->toIso8601String())
            ->assertJsonMissingPath('data.session_token');
    }

    public function test_a_queued_call_is_shown_with_no_outcome(): void
    {
        $call = CallOrigination::factory()->create(['organization_id' => $this->org->id, 'status' => CallOriginationStatus::QUEUED]);

        $this->show($this->readToken(), $call->uuid)->assertOk()
            ->assertJsonPath('data.status', 'queued')
            ->assertJsonPath('data.outcome', null);
    }

    public function test_a_call_refused_at_connect_time_is_shown_failed_with_its_outcome(): void
    {
        $call = CallOrigination::factory()->failed()->create([
            'organization_id' => $this->org->id,
            'outcome' => CallOriginationOutcome::DESTINATION_NOT_ALLOWED,
        ]);

        $this->show($this->readToken(), $call->uuid)->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.outcome', 'destination_not_allowed');
    }

    public function test_foreign_unknown_and_non_uuid_ids_answer_identical_404_bodies(): void
    {
        $foreign = CallOrigination::factory()->create(['organization_id' => Organization::factory()]);
        $token = $this->readToken();

        $bodies = [
            $this->show($token, $foreign->uuid)->assertNotFound()->getContent(),
            $this->show($token, '3f1c2d4e-0000-4000-8000-000000000000')->assertNotFound()->getContent(),
            $this->show($token, 'not-a-uuid')->assertNotFound()->getContent(),
        ];

        $this->assertCount(1, array_unique($bodies));
        $this->assertStringNotContainsString($foreign->uuid, $bodies[0]);
    }

    public function test_a_write_key_reads_the_record(): void
    {
        $call = CallOrigination::factory()->connected()->create(['organization_id' => $this->org->id]);

        $this->show($this->grantedToken(), $call->uuid)->assertOk()->assertJsonPath('data.id', $call->uuid);
    }

    public function test_a_key_without_the_grant_is_refused(): void
    {
        $this->assertShowRouteGrantsCallOriginations();
        $call = CallOrigination::factory()->create(['organization_id' => $this->org->id]);
        $token = $this->keyWith([['resource' => 'business-hours', 'level' => 'write']])[1];

        $this->show($token, $call->uuid)->assertForbidden();
    }

    public function test_a_key_without_the_grant_gets_identical_403_bodies_for_every_id(): void
    {
        $existing = CallOrigination::factory()->create(['organization_id' => $this->org->id]);
        $foreign = CallOrigination::factory()->create(['organization_id' => Organization::factory()]);
        $token = $this->keyWith([['resource' => 'business-hours', 'level' => 'write']])[1];

        $bodies = [
            $this->show($token, $existing->uuid)->assertForbidden()->getContent(),
            $this->show($token, '3f1c2d4e-0000-4000-8000-000000000000')->assertForbidden()->getContent(),
            $this->show($token, $foreign->uuid)->assertForbidden()->getContent(),
            $this->show($token, 'not-a-uuid')->assertForbidden()->getContent(),
        ];

        $this->assertCount(1, array_unique($bodies));
        $this->assertStringNotContainsString($existing->uuid, $bodies[0]);
    }

    /** Reads the registered route, so renaming it breaks the grant tests instead of leaving them green. */
    private function assertShowRouteGrantsCallOriginations(): void
    {
        $route = Route::getRoutes()->getByName('call-originations.show');

        $this->assertNotNull($route, 'route call-originations.show is not registered');
        $this->assertSame(GrantableResource::CALL_ORIGINATIONS, GrantableResource::fromRouteName($route->getName()));
    }

    public function test_a_user_token_is_refused_with_api_key_required(): void
    {
        $call = CallOrigination::factory()->create(['organization_id' => $this->org->id]);
        $owner = User::factory()->create(['organization_id' => $this->org->id, 'role' => UserRole::OWNER]);

        $this->actingAs($owner)->getJson('/api/v1/call-originations/'.$call->uuid)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'api_key_required');
    }

    public function test_a_request_without_authorization_is_unauthorized(): void
    {
        $call = CallOrigination::factory()->create(['organization_id' => $this->org->id]);

        $this->getJson('/api/v1/call-originations/'.$call->uuid)->assertUnauthorized();
    }

    public function test_the_show_route_maps_to_the_call_originations_resource(): void
    {
        $this->assertShowRouteGrantsCallOriginations();
    }
}
