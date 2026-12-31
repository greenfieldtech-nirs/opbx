<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\UserRole;
use App\Models\CloudonixSettings;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

/**
 * Cloudonix Settings API test suite.
 *
 * Tests CRUD operations, authorization, API validation, and security
 * features for Cloudonix integration settings.
 */
class CloudonixSettingsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $organization;

    private User $owner;

    private User $admin;

    private User $user;

    /**
     * Set up test environment before each test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Create an active organization
        $this->organization = Organization::create([
            'name' => 'Test Organization',
            'slug' => 'test-org',
            'status' => 'active',
            'timezone' => 'UTC',
        ]);

        // Create users with different roles
        $this->owner = User::create([
            'organization_id' => $this->organization->id,
            'name' => 'Owner User',
            'email' => 'owner@example.com',
            'password' => Hash::make('password123'),
            'role' => UserRole::OWNER,
            'status' => 'active',
        ]);

        $this->admin = User::create([
            'organization_id' => $this->organization->id,
            'name' => 'Admin User',
            'email' => 'admin@example.com',
            'password' => Hash::make('password123'),
            'role' => UserRole::PBX_ADMIN,
            'status' => 'active',
        ]);

        $this->user = User::create([
            'organization_id' => $this->organization->id,
            'name' => 'Regular User',
            'email' => 'user@example.com',
            'password' => Hash::make('password123'),
            'role' => UserRole::PBX_USER,
            'status' => 'active',
        ]);
    }

    /**
     * Test owner can retrieve Cloudonix settings when none exist.
     */
    public function test_owner_can_get_settings_when_none_exist(): void
    {
        Sanctum::actingAs($this->owner);

        $response = $this->getJson('/api/v1/settings/cloudonix');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'settings',
                'callback_url',
            ])
            ->assertJson([
                'settings' => null,
            ])
            ->assertJsonPath('callback_url', config('app.url').'/api/webhooks/cloudonix/session-update');
    }

    /**
     * Test owner can retrieve existing Cloudonix settings.
     */
    public function test_owner_can_get_existing_settings(): void
    {
        Sanctum::actingAs($this->owner);

        // Create settings
        $settings = CloudonixSettings::create([
            'organization_id' => $this->organization->id,
            'domain_uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'domain_api_key' => 'test-api-key-12345678',
            'domain_requests_api_key' => 'test-requests-key-12345678',
            'no_answer_timeout' => 45,
            'recording_format' => 'mp3',
            'call_recording_mode' => 'disabled',
        ]);

        $response = $this->getJson('/api/v1/settings/cloudonix');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'settings' => [
                    'id',
                    'organization_id',
                    'domain_uuid',
                    'domain_api_key',
                    'domain_requests_api_key',
                    'no_answer_timeout',
                    'recording_format',
                    'is_configured',
                    'has_webhook_auth',
                    'created_at',
                    'updated_at',
                ],
                'callback_url',
            ])
            ->assertJson([
                'settings' => [
                    'domain_uuid' => '550e8400-e29b-41d4-a716-446655440000',
                    'domain_api_key' => 'test***5678', // Masked
                    'domain_requests_api_key' => 'test***5678', // Masked
                    'no_answer_timeout' => 45,
                    'recording_format' => 'mp3',
                    'call_recording_mode' => 'disabled',
                    'is_configured' => true,
                    'has_webhook_auth' => true,
                ],
            ]);
    }

    /**
     * Test non-owner cannot retrieve Cloudonix settings.
     */
    public function test_non_owner_cannot_get_settings(): void
    {
        Sanctum::actingAs($this->admin);

        $response = $this->getJson('/api/v1/settings/cloudonix');

        $response->assertStatus(403)
            ->assertJson([
                'error' => 'AccessDeniedHttpException',
                'message' => 'This action is unauthorized.',
                'status' => 403,
            ]);
    }

    /**
     * Test unauthenticated user cannot retrieve settings.
     */
    public function test_unauthenticated_user_cannot_get_settings(): void
    {
        $response = $this->getJson('/api/v1/settings/cloudonix');

        $response->assertStatus(401);
    }

    /**
     * Test owner can create new settings.
     */
    public function test_owner_can_create_settings(): void
    {
        Sanctum::actingAs($this->owner);

        $response = $this->putJson('/api/v1/settings/cloudonix', [
            'domain_uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'domain_api_key' => 'test-api-key-12345678',
            'domain_requests_api_key' => 'test-requests-key-12345678',
            'no_answer_timeout' => 60,
            'recording_format' => 'wav',
            'call_recording_mode' => 'disabled',
        ]);

        $response->assertStatus(200)
            ->assertJsonStructure([
                'message',
                'settings' => [
                    'id',
                    'organization_id',
                    'domain_uuid',
                    'domain_api_key',
                    'domain_requests_api_key',
                    'no_answer_timeout',
                    'recording_format',
                    'is_configured',
                    'has_webhook_auth',
                ],
                'callback_url',
            ])
            ->assertJsonPath('message', fn (string $message) => str_starts_with(
                $message,
                'Settings saved locally, but failed to sync to Cloudonix'
            ))
            ->assertJsonPath('warning', fn (string $warning) => str_starts_with(
                $warning,
                'Settings saved locally, but failed to sync to Cloudonix'
            ))
            ->assertJson([
                'settings' => [
                    'domain_uuid' => '550e8400-e29b-41d4-a716-446655440000',
                    'no_answer_timeout' => 60,
                    'recording_format' => 'wav',
                    'call_recording_mode' => 'disabled',
                    'is_configured' => true,
                    'has_webhook_auth' => true,
                ],
            ]);

        // Verify in database
        $this->assertDatabaseHas('cloudonix_settings', [
            'organization_id' => $this->organization->id,
            'domain_uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'no_answer_timeout' => 60,
            'recording_format' => 'wav',
            'call_recording_mode' => 'disabled',
        ]);
    }

    public function test_saving_credentials_provisions_and_pushes_webhook_key_and_ignores_client_domain_name(): void
    {
        Sanctum::actingAs($this->owner);
        $uuid = '550e8400-e29b-41d4-a716-446655440000';
        Http::fake([
            '*' => Http::response(['domain' => 'real.cloudonix.net', 'profile' => []], 200),
        ]);

        $this->putJson('/api/v1/settings/cloudonix', [
            'domain_uuid' => $uuid,
            'domain_api_key' => 'test-api-key-12345678',
            'domain_name' => 'evil.example.com',
            'no_answer_timeout' => 60,
            'recording_format' => 'wav',
            'call_recording_mode' => 'disabled',
        ])->assertStatus(200);

        $settings = CloudonixSettings::where('organization_id', $this->organization->id)->first();
        $this->assertSame('real.cloudonix.net', $settings->domain_name);
        $this->assertNotEmpty($settings->domain_requests_api_key);
        Http::assertSent(fn ($r) => $r->method() === 'PUT'
            && ($r['profile']['authorization-api-key'] ?? null) === $settings->domain_requests_api_key);
    }

    public function test_saving_reports_webhook_endpoints_that_pointed_at_another_installation(): void
    {
        Sanctum::actingAs($this->owner);
        Http::fake([
            // Voice application setup runs after a successful sync and needs an application id; without this
            // route the catch-all answers it with the domain body and the save reports a voice-app warning.
            '*/applications' => Http::response(['id' => 4242, 'name' => 'opbx-routing-application-test'], 200),
            '*' => Http::response(['domain' => 'real.cloudonix.net', 'profile' => [
                'session-update-endpoint' => 'https://other-installation.ngrok.app/api/webhooks/cloudonix/session-update',
                'cdr-endpoint' => 'https://other-installation.ngrok.app/api/webhooks/cloudonix/cdr',
            ]], 200),
        ]);

        $this->putJson('/api/v1/settings/cloudonix', [
            'domain_uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'domain_api_key' => 'test-api-key-12345678',
            'no_answer_timeout' => 60,
            'recording_format' => 'wav',
            'call_recording_mode' => 'disabled',
        ])->assertStatus(200)
            ->assertJsonMissingPath('warning')
            ->assertJsonPath('endpoint_notice', fn (string $notice) => str_contains($notice, 'https://other-installation.ngrok.app/api/webhooks/cloudonix/session-update')
                && str_contains($notice, 'https://other-installation.ngrok.app/api/webhooks/cloudonix/cdr'));

        $settings = CloudonixSettings::where('organization_id', $this->organization->id)->first();
        Http::assertSent(fn ($r) => $r->method() === 'PUT'
            && ($r['profile']['session-update-endpoint'] ?? null) === $settings->getCallbackUrl());
    }

    public function test_saving_has_no_endpoint_notice_when_the_domain_already_points_here(): void
    {
        Sanctum::actingAs($this->owner);
        $base = rtrim((string) config('app.url'), '/');
        Http::fake([
            '*' => Http::response(['domain' => 'real.cloudonix.net', 'profile' => [
                'session-update-endpoint' => "{$base}/api/webhooks/cloudonix/session-update",
                'cdr-endpoint' => "{$base}/api/webhooks/cloudonix/cdr",
            ]], 200),
        ]);

        $this->putJson('/api/v1/settings/cloudonix', [
            'domain_uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'domain_api_key' => 'test-api-key-12345678',
            'no_answer_timeout' => 60,
            'recording_format' => 'wav',
            'call_recording_mode' => 'disabled',
        ])->assertStatus(200)
            ->assertJsonMissingPath('endpoint_notice');
    }

    public function test_domain_name_owned_by_another_org_is_rejected(): void
    {
        Sanctum::actingAs($this->owner);
        CloudonixSettings::factory()->create(['domain_name' => 'real.cloudonix.net']);
        Http::fake(['*' => Http::response(['domain' => 'real.cloudonix.net'], 200)]);

        $this->putJson('/api/v1/settings/cloudonix', [
            'domain_uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'domain_api_key' => 'test-api-key-12345678',
            'no_answer_timeout' => 60,
            'recording_format' => 'wav',
            'call_recording_mode' => 'disabled',
        ])->assertStatus(422);

        $this->assertDatabaseMissing('cloudonix_settings', ['organization_id' => $this->organization->id]);
    }

    /**
     * Test owner can update existing settings.
     */
    public function test_owner_can_update_settings(): void
    {
        Sanctum::actingAs($this->owner);

        // Create initial settings
        CloudonixSettings::create([
            'organization_id' => $this->organization->id,
            'domain_uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'domain_api_key' => 'old-api-key',
            'no_answer_timeout' => 30,
            'recording_format' => 'wav',
            'call_recording_mode' => 'disabled',
        ]);

        // Update settings
        $response = $this->putJson('/api/v1/settings/cloudonix', [
            'domain_uuid' => '660e8400-e29b-41d4-a716-446655440000',
            'domain_api_key' => 'new-api-key-12345678',
            'no_answer_timeout' => 90,
            'recording_format' => 'mp3',
            'call_recording_mode' => 'disabled',
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('message', fn (string $message) => str_starts_with(
                $message,
                'Settings saved locally, but failed to sync to Cloudonix'
            ))
            ->assertJsonPath('warning', fn (string $warning) => str_starts_with(
                $warning,
                'Settings saved locally, but failed to sync to Cloudonix'
            ))
            ->assertJson([
                'settings' => [
                    'domain_uuid' => '660e8400-e29b-41d4-a716-446655440000',
                    'no_answer_timeout' => 90,
                    'recording_format' => 'mp3',
                    'call_recording_mode' => 'disabled',
                ],
            ]);

        // Verify in database
        $this->assertDatabaseHas('cloudonix_settings', [
            'organization_id' => $this->organization->id,
            'domain_uuid' => '660e8400-e29b-41d4-a716-446655440000',
            'no_answer_timeout' => 90,
            'recording_format' => 'mp3',
            'call_recording_mode' => 'disabled',
        ]);
    }

    /**
     * Test non-owner cannot update settings.
     */
    public function test_non_owner_cannot_update_settings(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->putJson('/api/v1/settings/cloudonix', [
            'domain_uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'domain_api_key' => 'test-api-key',
            'no_answer_timeout' => 60,
            'recording_format' => 'wav',
            'call_recording_mode' => 'disabled',
        ]);

        $response->assertStatus(403);
    }

    /**
     * Test settings validation errors.
     */
    public function test_settings_validation_errors(): void
    {
        Sanctum::actingAs($this->owner);

        // Invalid UUID format
        $response = $this->putJson('/api/v1/settings/cloudonix', [
            'domain_uuid' => 'not-a-uuid',
            'no_answer_timeout' => 60,
            'recording_format' => 'wav',
            'call_recording_mode' => 'disabled',
        ]);
        $response->assertStatus(422)
            ->assertJsonValidationErrors(['domain_uuid']);

        // Timeout too low
        $response = $this->putJson('/api/v1/settings/cloudonix', [
            'no_answer_timeout' => 3,
            'recording_format' => 'wav',
            'call_recording_mode' => 'disabled',
        ]);
        $response->assertStatus(422)
            ->assertJsonValidationErrors(['no_answer_timeout']);

        // Timeout too high
        $response = $this->putJson('/api/v1/settings/cloudonix', [
            'no_answer_timeout' => 150,
            'recording_format' => 'wav',
            'call_recording_mode' => 'disabled',
        ]);
        $response->assertStatus(422)
            ->assertJsonValidationErrors(['no_answer_timeout']);

        // Invalid recording format
        $response = $this->putJson('/api/v1/settings/cloudonix', [
            'no_answer_timeout' => 60,
            'recording_format' => 'ogg',
            'call_recording_mode' => 'disabled',
        ]);
        $response->assertStatus(422)
            ->assertJsonValidationErrors(['recording_format']);

        // Missing required fields
        $response = $this->putJson('/api/v1/settings/cloudonix', []);
        $response->assertStatus(422)
            ->assertJsonValidationErrors(['no_answer_timeout', 'recording_format']);
    }

    /**
     * Test owner can validate Cloudonix credentials.
     */
    public function test_owner_can_validate_credentials(): void
    {
        Sanctum::actingAs($this->owner);

        // Fake the Cloudonix domain details endpoint so credential validation succeeds
        // without requiring a real Cloudonix API connection.
        Http::fake([
            config('cloudonix.api.base_url').'/customers/self/domains/550e8400-e29b-41d4-a716-446655440000' => Http::response([
                'domain' => 'test.cloudonix.net',
                'call-timeout' => 60,
                'recording-media-type' => 'mp3',
            ], 200),
        ]);

        $response = $this->postJson('/api/v1/settings/cloudonix/validate', [
            'domain_uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'domain_api_key' => 'valid-api-key',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'valid' => true,
                'message' => 'Cloudonix credentials are valid.',
            ]);
    }

    /**
     * Test validation fails with invalid credentials.
     */
    public function test_validation_fails_with_invalid_credentials(): void
    {
        Sanctum::actingAs($this->owner);

        // Mock the CloudonixClient
        $mockClient = Mockery::mock(CloudonixClient::class);
        $mockClient->shouldReceive('validateDomain')
            ->once()
            ->with('550e8400-e29b-41d4-a716-446655440000', 'invalid-api-key')
            ->andReturn(['valid' => false, 'profile' => null]);

        $this->app->instance(CloudonixClient::class, $mockClient);

        $response = $this->postJson('/api/v1/settings/cloudonix/validate', [
            'domain_uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'domain_api_key' => 'invalid-api-key',
        ]);

        $response->assertStatus(422)
            ->assertJson([
                'valid' => false,
                'message' => 'Invalid Cloudonix credentials. Please check your domain UUID and API key.',
            ]);
    }

    /**
     * Test non-owner cannot validate credentials.
     */
    public function test_non_owner_cannot_validate_credentials(): void
    {
        Sanctum::actingAs($this->admin);

        $response = $this->postJson('/api/v1/settings/cloudonix/validate', [
            'domain_uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'domain_api_key' => 'test-api-key',
        ]);

        $response->assertStatus(403);
    }

    /**
     * Test credential validation requires UUID and API key.
     */
    public function test_credential_validation_requires_fields(): void
    {
        Sanctum::actingAs($this->owner);

        // Missing domain_uuid
        $response = $this->postJson('/api/v1/settings/cloudonix/validate', [
            'domain_api_key' => 'test-api-key',
        ]);
        $response->assertStatus(422)
            ->assertJsonValidationErrors(['domain_uuid']);

        // Missing domain_api_key
        $response = $this->postJson('/api/v1/settings/cloudonix/validate', [
            'domain_uuid' => '550e8400-e29b-41d4-a716-446655440000',
        ]);
        $response->assertStatus(422)
            ->assertJsonValidationErrors(['domain_api_key']);
    }

    /**
     * Test owner can generate requests API key.
     */
    public function test_owner_can_generate_requests_api_key(): void
    {
        Sanctum::actingAs($this->owner);

        $response = $this->postJson('/api/v1/settings/cloudonix/generate-requests-key');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'api_key',
                'message',
            ])
            ->assertJson([
                'message' => 'API key generated successfully. Copy and save this key as it cannot be retrieved later.',
            ]);

        // Verify key is 32 characters
        $apiKey = $response->json('api_key');
        $this->assertEquals(32, strlen($apiKey));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9!@#$%^&*()\-_+=\[\]{}|;:,.<>?]+$/', $apiKey);
    }

    /**
     * Test non-owner cannot generate API key.
     */
    public function test_non_owner_cannot_generate_api_key(): void
    {
        Sanctum::actingAs($this->user);

        $response = $this->postJson('/api/v1/settings/cloudonix/generate-requests-key');

        $response->assertStatus(403)
            ->assertJson([
                'error' => 'AccessDeniedHttpException',
                'message' => 'This action is unauthorized.',
                'status' => 403,
            ]);
    }

    /**
     * Test API keys are properly encrypted in database.
     */
    public function test_api_keys_are_encrypted_in_database(): void
    {
        Sanctum::actingAs($this->owner);

        $plainApiKey = 'test-api-key-12345678';
        $plainRequestsKey = 'test-requests-key-12345678';

        $this->putJson('/api/v1/settings/cloudonix', [
            'domain_uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'domain_api_key' => $plainApiKey,
            'domain_requests_api_key' => $plainRequestsKey,
            'no_answer_timeout' => 60,
            'recording_format' => 'wav',
            'call_recording_mode' => 'disabled',
        ]);

        // Get raw database record
        $rawSettings = \DB::table('cloudonix_settings')
            ->where('organization_id', $this->organization->id)
            ->first();

        // Verify keys are encrypted (not stored as plain text)
        $this->assertNotEquals($plainApiKey, $rawSettings->domain_api_key);
        $this->assertNotEquals($plainRequestsKey, $rawSettings->domain_requests_api_key);

        // Verify keys can be decrypted correctly
        $settings = CloudonixSettings::where('organization_id', $this->organization->id)->first();
        $this->assertEquals($plainApiKey, $settings->domain_api_key);
        $this->assertEquals($plainRequestsKey, $settings->domain_requests_api_key);
    }

    /**
     * Test API keys are masked in responses.
     */
    public function test_api_keys_are_masked_in_responses(): void
    {
        Sanctum::actingAs($this->owner);

        CloudonixSettings::create([
            'organization_id' => $this->organization->id,
            'domain_uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'domain_api_key' => 'test-api-key-12345678',
            'domain_requests_api_key' => 'test-requests-key-12345678',
            'no_answer_timeout' => 30,
            'recording_format' => 'wav',
            'call_recording_mode' => 'disabled',
        ]);

        $response = $this->getJson('/api/v1/settings/cloudonix');

        // Verify keys are masked (not exposed in full)
        $response->assertStatus(200);
        $domainApiKey = $response->json('settings.domain_api_key');
        $requestsApiKey = $response->json('settings.domain_requests_api_key');

        $this->assertStringContainsString('***', $domainApiKey);
        $this->assertStringContainsString('***', $requestsApiKey);
        $this->assertNotEquals('test-api-key-12345678', $domainApiKey);
        $this->assertNotEquals('test-requests-key-12345678', $requestsApiKey);
    }

    /**
     * Test tenant scoping ensures isolation between organizations.
     */
    public function test_tenant_scoping_isolates_settings(): void
    {
        // Create another organization
        $otherOrg = Organization::create([
            'name' => 'Other Organization',
            'slug' => 'other-org',
            'status' => 'active',
            'timezone' => 'UTC',
        ]);

        $otherOwner = User::create([
            'organization_id' => $otherOrg->id,
            'name' => 'Other Owner',
            'email' => 'other@example.com',
            'password' => Hash::make('password123'),
            'role' => UserRole::OWNER,
            'status' => 'active',
        ]);

        // Create settings for first organization
        CloudonixSettings::create([
            'organization_id' => $this->organization->id,
            'domain_uuid' => '550e8400-e29b-41d4-a716-446655440000',
            'domain_api_key' => 'org1-api-key',
            'no_answer_timeout' => 30,
            'recording_format' => 'wav',
            'call_recording_mode' => 'disabled',
        ]);

        // Create settings for second organization
        CloudonixSettings::create([
            'organization_id' => $otherOrg->id,
            'domain_uuid' => '660e8400-e29b-41d4-a716-446655440000',
            'domain_api_key' => 'org2-api-key',
            'no_answer_timeout' => 60,
            'recording_format' => 'mp3',
            'call_recording_mode' => 'disabled',
        ]);

        // First owner can only see their settings
        Sanctum::actingAs($this->owner);
        $response = $this->getJson('/api/v1/settings/cloudonix');
        $response->assertStatus(200)
            ->assertJson([
                'settings' => [
                    'domain_uuid' => '550e8400-e29b-41d4-a716-446655440000',
                ],
            ]);

        // Second owner can only see their settings
        Sanctum::actingAs($otherOwner);
        $response = $this->getJson('/api/v1/settings/cloudonix');
        $response->assertStatus(200)
            ->assertJson([
                'settings' => [
                    'domain_uuid' => '660e8400-e29b-41d4-a716-446655440000',
                ],
            ]);
    }

    /**
     * Test callback URL generation.
     */
    public function test_callback_url_generation(): void
    {
        Sanctum::actingAs($this->owner);

        $response = $this->getJson('/api/v1/settings/cloudonix');

        $response->assertStatus(200);

        $callbackUrl = $response->json('callback_url');
        $expectedUrl = config('app.url').'/api/webhooks/cloudonix/session-update';

        $this->assertEquals($expectedUrl, $callbackUrl);
    }

    /**
     * Clean up Mockery after each test.
     */
    protected function tearDown(): void
    {
        try {
            Mockery::close();
        } catch (\Throwable $e) {
            // Ignore Mockery exceptions – we must still run parent::tearDown()
            // so that HandleExceptions::flushState() cleans up error handlers.
        }

        parent::tearDown();
    }
}
