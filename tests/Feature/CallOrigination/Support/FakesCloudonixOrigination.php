<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination\Support;

use App\Models\ApiKey;
use App\Services\ApiKeyService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/** An organization with extensions 101/102, API keys with chosen grants, and a faked Cloudonix application-call endpoint. */
trait FakesCloudonixOrigination
{
    use BuildsOriginationCallbacks;

    protected const PROVIDER_TOKEN = 'provider-session-token-1';

    protected function setUpOrigination(): void
    {
        $this->org = $this->createOrganizationWithExtensions();
        // The job pins the redis connection; run it inline so a POST ends end to end. Queue::fake() overrides this.
        // An exception escaping the inline job surfaces in the POST here, unlike with Redis: assert failure paths on Queue::fake() or ClaimThenThrowQueue.
        config(['queue.connections.redis' => ['driver' => 'sync']]);
    }

    /**
     * @param  list<array{resource: string, level: string}>  $permissions
     * @return array{0: ApiKey, 1: string} the key and its plaintext token
     */
    protected function keyWith(array $permissions): array
    {
        return app(ApiKeyService::class)->create(
            organizationId: $this->org->id, name: 'crm', permissions: $permissions, createdBy: null,
        );
    }

    protected function grantedToken(): string
    {
        return $this->keyWith([['resource' => 'call-originations', 'level' => 'write']])[1];
    }

    /** @param  array<string, mixed>  $body */
    protected function originate(string $token, array $body = ['origin' => '101', 'destination' => '102']): TestResponse
    {
        return $this->withToken($token)->postJson('/api/v1/call-originations', $body);
    }

    protected function fakeProviderAccepts(): void
    {
        Http::fake(['*/calls/*/application' => Http::response(['token' => self::PROVIDER_TOKEN], 200)]);
    }

    protected function assertNoProviderRequest(): void
    {
        Http::assertNothingSent();
    }

    /** @return list<Request> */
    protected function providerRequests(): array
    {
        return Http::recorded()->map(fn (array $pair) => $pair[0])->all();
    }
}
