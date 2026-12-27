<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CloudonixSettings;
use App\Models\Organization;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Webhook authentication test suite.
 *
 * Exercises the VerifyCloudonixSignature middleware (alias `webhook.signature`).
 *
 * The current authentication contract is:
 *   1. The payload MUST carry a domain (top-level `domain`, or CDR
 *      `owner.domain.name` / `owner.domain.uuid`). Missing → 400.
 *   2. The domain MUST resolve to a CloudonixSettings record via `domain_name`
 *      or `domain_uuid`. Unknown → 401.
 *   3. If that organization has a `domain_requests_api_key`, a matching Bearer
 *      token is required. Missing/invalid → 401. If no key is configured, the
 *      request is allowed without a token.
 *
 * The legacy HMAC-signature / timestamp / IP-allowlist behaviour tested here
 * previously no longer exists in the middleware and has been removed from the
 * suite accordingly.
 */
class WebhookSignatureTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_WEBHOOK_URL = '/api/webhooks/cloudonix/call-initiated';

    private const DOMAIN = 'signature-test.cloudonix.net';

    private const API_KEY = 'signature-test-requests-api-key-1234567890';

    private const OTHER_DOMAIN = 'other-org.example.test';

    private Organization $organization;

    private CloudonixSettings $settings;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::factory()->create();
        $this->settings = CloudonixSettings::factory()->create([
            'organization_id' => $this->organization->id,
            'domain_name' => self::DOMAIN,
            'domain_uuid' => 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            'domain_requests_api_key' => self::API_KEY,
        ]);
    }

    /**
     * A minimal payload that satisfies the CallInitiatedRequest validation rules
     * so requests that pass the middleware reach the controller (200).
     *
     * @return array<string, mixed>
     */
    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'domain' => self::DOMAIN,
            'call_id' => 'test-123',
            'from' => '+12025551234',
            'to' => '+13105559999',
            'did' => '+13105559999',
            'status' => 'initiated',
        ], $overrides);
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(?string $token = self::API_KEY): array
    {
        return $token === null ? [] : ['Authorization' => 'Bearer '.$token];
    }

    public function test_missing_domain_returns_400(): void
    {
        // No domain anywhere in the payload.
        $response = $this->postJson(self::TEST_WEBHOOK_URL, [
            'call_id' => 'test-123',
            'status' => 'initiated',
        ], $this->authHeaders());

        $response->assertStatus(400);
        $response->assertJson(['error' => 'Bad Request - Missing domain parameter']);
    }

    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function nonStringDomains(): array
    {
        return [
            'query array' => ['?domain[]=x', []],
            'body number' => ['', ['domain' => 123]],
            'body array does not fall through' => ['', ['domain' => ['x'], 'owner' => ['domain' => ['name' => self::DOMAIN]]]],
            'owner name array' => ['', ['owner' => ['domain' => ['name' => ['x']]]]],
            'owner uuid array' => ['', ['owner' => ['domain' => ['uuid' => ['x']]]]],
        ];
    }

    /** @param  array<string, mixed>  $body */
    #[DataProvider('nonStringDomains')]
    public function test_non_string_domain_returns_400(string $query, array $body): void
    {
        $this->postJson(self::TEST_WEBHOOK_URL.$query, $body, $this->authHeaders())
            ->assertStatus(400)
            ->assertJson(['error' => 'Bad Request - Missing domain parameter']);
    }

    public function test_unknown_domain_with_non_string_owner_uuid_returns_401(): void
    {
        $this->postJson(self::TEST_WEBHOOK_URL, [
            'domain' => 'unknown.example.test',
            'owner' => ['domain' => ['uuid' => ['x']]],
        ], $this->authHeaders())->assertStatus(401);
    }

    public function test_unknown_domain_returns_401(): void
    {
        $response = $this->postJson(self::TEST_WEBHOOK_URL, $this->validPayload([
            'domain' => 'not-a-known-domain.cloudonix.net',
        ]), $this->authHeaders());

        $response->assertStatus(401);
        $response->assertJson(['error' => 'Unauthorized - Unknown domain']);
    }

    public function test_missing_bearer_token_when_auth_configured_returns_401(): void
    {
        // Domain resolves, org has an api key, but no Authorization header sent.
        $response = $this->postJson(self::TEST_WEBHOOK_URL, $this->validPayload(), $this->authHeaders(null));

        $response->assertStatus(401);
        $response->assertJson(['error' => 'Unauthorized - Bearer token required']);
    }

    public function test_invalid_bearer_token_returns_401(): void
    {
        $response = $this->postJson(
            self::TEST_WEBHOOK_URL,
            $this->validPayload(),
            $this->authHeaders('completely-wrong-token')
        );

        $response->assertStatus(401);
        $response->assertJson(['error' => 'Unauthorized - Invalid Bearer token']);
    }

    public function test_valid_bearer_token_reaches_controller(): void
    {
        $response = $this->postJson(self::TEST_WEBHOOK_URL, $this->validPayload(), $this->authHeaders());

        // Passed auth → controller acknowledges receipt.
        $response->assertStatus(200);
        $response->assertJson(['status' => 'accepted']);
    }

    public function test_no_auth_configured_allows_request_without_token(): void
    {
        // Organization without a domain_requests_api_key: token is optional.
        $org = Organization::factory()->create();
        CloudonixSettings::factory()->create([
            'organization_id' => $org->id,
            'domain_name' => 'no-auth.cloudonix.net',
            'domain_requests_api_key' => null,
        ]);

        $response = $this->postJson(self::TEST_WEBHOOK_URL, $this->validPayload([
            'domain' => 'no-auth.cloudonix.net',
        ]), $this->authHeaders(null));

        $response->assertStatus(200);
        $response->assertJson(['status' => 'accepted']);
    }

    public function test_no_key_returns_401_when_require_auth_enabled(): void
    {
        config(['cloudonix.webhooks.require_auth' => true]);
        $this->keylessOrg();

        $this->postJson(self::TEST_WEBHOOK_URL, $this->validPayload(['domain' => 'no-auth.cloudonix.net']))
            ->assertStatus(401);
    }

    public function test_no_key_is_allowed_with_warning_when_require_auth_disabled(): void
    {
        config(['cloudonix.webhooks.require_auth' => false]);
        $org = $this->keylessOrg();
        Log::spy();

        $this->postJson(self::TEST_WEBHOOK_URL, $this->validPayload(['domain' => 'no-auth.cloudonix.net']))
            ->assertStatus(200);

        Log::shouldHaveReceived('warning')
            ->with('webhook.unauthenticated', \Mockery::on(fn ($c) => $c['organization_id'] === $org->id))
            ->once();
    }

    public function test_duplicate_domain_name_is_rejected_by_database(): void
    {
        $this->expectException(QueryException::class);

        CloudonixSettings::factory()->create(['domain_name' => self::DOMAIN]);
    }

    private function keylessOrg(): Organization
    {
        $org = Organization::factory()->create();
        CloudonixSettings::factory()->create([
            'organization_id' => $org->id,
            'domain_name' => 'no-auth.cloudonix.net',
            'domain_requests_api_key' => null,
        ]);

        return $org;
    }

    public function test_domain_resolved_by_uuid_top_level(): void
    {
        // Domain provided as the settings' UUID resolves via domain_uuid.
        $response = $this->postJson(self::TEST_WEBHOOK_URL, $this->validPayload([
            'domain' => $this->settings->domain_uuid,
        ]), $this->authHeaders());

        $response->assertStatus(200);
        $response->assertJson(['status' => 'accepted']);
    }

    public function test_domain_resolved_from_cdr_owner_domain_name(): void
    {
        // CDR-style payload carries the domain under owner.domain.name.
        $response = $this->postJson(self::TEST_WEBHOOK_URL, [
            'call_id' => 'test-123',
            'from' => '+12025551234',
            'to' => '+13105559999',
            'did' => '+13105559999',
            'status' => 'initiated',
            'owner' => ['domain' => ['name' => self::DOMAIN]],
        ], $this->authHeaders());

        $response->assertStatus(200);
        $response->assertJson(['status' => 'accepted']);
    }

    /**
     * Every route behind `webhook.signature`.
     *
     * @return array<string, array{string}>
     */
    public static function signedRoutes(): array
    {
        return [
            'call-initiated' => ['/api/webhooks/cloudonix/call-initiated'],
            'call-status' => ['/api/webhooks/cloudonix/call-status'],
            'cdr' => ['/api/webhooks/cloudonix/cdr'],
            'session-update' => ['/api/webhooks/cloudonix/session-update'],
            'auto-dialer call-status' => ['/api/webhooks/auto-dialer/call-status'],
            'auto-dialer amd-result' => ['/api/webhooks/auto-dialer/amd-result'],
            'dialer proxy' => ['/api/webhooks/cloudonix/dialer'],
        ];
    }

    #[DataProvider('signedRoutes')]
    public function test_json_request_is_accepted_as_the_body_organization(string $url): void
    {
        $this->otherKeyedOrg();

        $this->assertSame($this->organization->id, $this->acceptedAs($url, $this->identity()));
    }

    #[DataProvider('signedRoutes')]
    public function test_json_body_domain_wins_over_query_domain(string $url): void
    {
        $this->otherKeyedOrg();

        $this->assertSame($this->organization->id, $this->acceptedAs($url.'?domain='.self::OTHER_DOMAIN, $this->identity()));
    }

    #[DataProvider('signedRoutes')]
    public function test_query_domain_the_handlers_would_read_is_the_one_authenticated(string $url): void
    {
        $this->otherKeyedOrg();
        $body = ['owner' => ['domain' => ['name' => self::DOMAIN]]] + array_diff_key($this->identity(), ['domain' => 1]);

        $this->assertNull($this->acceptedAs($url.'?domain='.self::OTHER_DOMAIN, $body, expectedStatus: 401));
    }

    #[DataProvider('signedRoutes')]
    public function test_non_json_request_is_authenticated_on_the_query_not_the_raw_body(string $url): void
    {
        $this->otherKeyedOrg();

        $this->assertNull($this->acceptedAs($url.'?domain='.self::OTHER_DOMAIN, $this->identity(), 'text/plain', 401));
        $this->assertNull($this->acceptedAs($url, $this->identity(), 'text/plain', 400));
    }

    #[DataProvider('signedRoutes')]
    public function test_form_request_is_authenticated_on_the_form_body(string $url): void
    {
        $this->otherKeyedOrg();
        $form = 'application/x-www-form-urlencoded';

        $this->assertSame($this->organization->id, $this->acceptedAs($url.'?domain='.self::OTHER_DOMAIN, $this->identity(), $form));
        $this->assertNull($this->acceptedAs($url, ['domain' => self::OTHER_DOMAIN] + $this->identity(), $form, 401));
    }

    /** @return array<string, string> */
    private function identity(): array
    {
        return ['domain' => self::DOMAIN, 'session_token' => 'unknown-session'];
    }

    private function otherKeyedOrg(): void
    {
        CloudonixSettings::factory()->create([
            'organization_id' => Organization::factory()->create()->id,
            'domain_name' => self::OTHER_DOMAIN,
            'domain_requests_api_key' => 'other-requests-api-key-1234567890',
        ]);
    }

    /**
     * Sends the first organization's key and returns the organization the request
     * was accepted for, or null when the middleware rejected it.
     *
     * @param  array<string, mixed>  $body
     */
    private function acceptedAs(string $url, array $body, string $contentType = 'application/json', ?int $expectedStatus = null): ?int
    {
        $acceptedAs = null;
        Event::listen(function (RequestHandled $event) use (&$acceptedAs): void {
            $acceptedAs = $event->request->input('_organization_id');
        });

        $isForm = $contentType === 'application/x-www-form-urlencoded';
        $response = $this->call('POST', $url, $isForm ? $body : [], [], [], [
            'CONTENT_TYPE' => $contentType,
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.self::API_KEY,
        ], $isForm ? http_build_query($body) : json_encode($body));

        // Handlers may answer 404/422 to this minimal payload; only auth is under test.
        if ($expectedStatus === null) {
            $this->assertNotContains($response->status(), [400, 401]);
            $this->assertLessThan(500, $response->status());
        } else {
            $response->assertStatus($expectedStatus);
        }

        return $acceptedAs === null ? null : (int) $acceptedAs;
    }

    public function test_wrong_token_is_not_accepted_for_valid_domain(): void
    {
        // Regression guard: a valid domain must not bypass token validation.
        $response = $this->postJson(
            self::TEST_WEBHOOK_URL,
            $this->validPayload(),
            $this->authHeaders(substr(self::API_KEY, 0, -1)) // one char off
        );

        $response->assertStatus(401);
        $response->assertJson(['error' => 'Unauthorized - Invalid Bearer token']);
    }
}
