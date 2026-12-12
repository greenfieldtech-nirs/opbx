<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\GrantableResource;
use App\Enums\UserRole;
use App\Models\CallOrigination;
use App\Models\Organization;
use App\Models\User;
use App\Services\EmbedTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\CallOrigination\Support\FakesCloudonixOrigination;
use Tests\TestCase;

final class OriginateCallAuthTest extends TestCase
{
    use FakesCloudonixOrigination;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrigination();
        $this->fakeProviderAccepts();
    }

    private function assertRefusedWithNoSideEffects(): void
    {
        $this->assertNoProviderRequest();
        $this->assertSame(0, CallOrigination::count());
    }

    public function test_a_key_without_the_grant_is_refused(): void
    {
        $token = $this->keyWith([['resource' => 'business-hours', 'level' => 'write']])[1];

        $this->originate($token)->assertForbidden();
        $this->assertRefusedWithNoSideEffects();
    }

    public function test_a_read_only_grant_is_refused(): void
    {
        $token = $this->keyWith([['resource' => 'call-originations', 'level' => 'read']])[1];

        $this->originate($token)->assertForbidden();
        $this->assertRefusedWithNoSideEffects();
    }

    public function test_a_key_created_before_this_release_is_refused(): void
    {
        $others = array_map(
            fn (string $slug) => ['resource' => $slug, 'level' => 'write'],
            array_diff(GrantableResource::slugs(), ['call-originations', 'call-originations-external']),
        );

        $this->originate($this->keyWith(array_values($others))[1])->assertForbidden();
        $this->assertRefusedWithNoSideEffects();
    }

    public function test_an_external_party_needs_the_external_write_grant(): void
    {
        $body = ['origin' => '101', 'destination' => '+12025550123'];
        $read = $this->keyWith([
            ['resource' => 'call-originations', 'level' => 'write'],
            ['resource' => 'call-originations-external', 'level' => 'read'],
        ])[1];
        $none = $this->grantedToken();

        $this->originate($read, $body)->assertForbidden()->assertJsonPath('error.code', 'external_origin_not_permitted');
        $this->originate($none, $body)->assertForbidden()->assertJsonPath('error.code', 'external_origin_not_permitted');
        $this->assertRefusedWithNoSideEffects();
    }

    public function test_an_owner_session_is_refused_with_api_key_required(): void
    {
        $owner = User::factory()->create(['organization_id' => $this->org->id, 'role' => UserRole::OWNER]);

        $this->actingAs($owner)->postJson('/api/v1/call-originations', ['origin' => '101', 'destination' => '102'])
            ->assertForbidden()
            ->assertJsonPath('error.code', 'api_key_required');
        $this->assertRefusedWithNoSideEffects();
    }

    public function test_an_embed_token_is_refused(): void
    {
        $user = User::factory()->create(['organization_id' => $this->org->id, 'role' => UserRole::PBX_USER]);
        $plaintext = app(EmbedTokenService::class)->generateFor($user);
        $plaintext = is_string($plaintext) ? $plaintext : ($plaintext['token'] ?? '');

        $status = $this->originate($plaintext)->status();

        $this->assertContains($status, [401, 403]);
        $this->assertRefusedWithNoSideEffects();
    }

    public function test_a_revoked_key_is_refused(): void
    {
        [$key, $token] = $this->keyWith([['resource' => 'call-originations', 'level' => 'write']]);
        $key->forceFill(['revoked_at' => now()])->save();

        $this->originate($token)->assertUnauthorized();
        $this->assertRefusedWithNoSideEffects();
    }

    public function test_a_key_of_a_suspended_organization_is_refused(): void
    {
        $token = $this->grantedToken();
        Organization::whereKey($this->org->id)->update(['status' => 'suspended']);

        $this->originate($token)->assertForbidden();
        $this->assertRefusedWithNoSideEffects();
    }

    public function test_operate_as_with_an_api_key_is_refused(): void
    {
        $this->withHeader('X-Operate-As-Organization', (string) $this->org->id)
            ->withToken($this->grantedToken())
            ->postJson('/api/v1/call-originations', ['origin' => '101', 'destination' => '102'])
            ->assertForbidden();
        $this->assertRefusedWithNoSideEffects();
    }

    public function test_a_request_without_authorization_is_unauthorized(): void
    {
        $this->postJson('/api/v1/call-originations', ['origin' => '101', 'destination' => '102'])->assertUnauthorized();
        Http::assertNothingSent();
    }
}
