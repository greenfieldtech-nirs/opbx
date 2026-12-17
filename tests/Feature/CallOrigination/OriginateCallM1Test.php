<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Jobs\PlaceCallOrigination;
use App\Models\CallOrigination;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Services\CallOrigination\OriginationUrlSigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\CallOrigination\Support\FakesCloudonixOrigination;
use Tests\TestCase;

final class OriginateCallM1Test extends TestCase
{
    use FakesCloudonixOrigination;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrigination();
    }

    /** @return array<string, mixed> */
    private function sentPayload(): array
    {
        $requests = $this->providerRequests();
        $this->assertCount(1, $requests);
        $this->assertStringEndsWith('/application', $requests[0]->url());

        return $requests[0]->data();
    }

    private function purposeOf(string $url): ?array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return app(OriginationUrlSigner::class)->verify(
            str_contains($url, 'status') ? OriginationUrlSigner::PURPOSE_STATUS : OriginationUrlSigner::PURPOSE_CONNECT,
            $query['sd'] ?? null,
            $query['sig'] ?? null,
        );
    }

    public function test_an_organization_with_many_calls_in_progress_still_gets_202(): void
    {
        $this->fakeProviderAccepts();
        CallOrigination::factory()->count(31)->connected()->create(['organization_id' => $this->org->id]);

        $this->originate($this->grantedToken())->assertStatus(202);

        $this->assertSame(32, CallOrigination::count());
    }

    public function test_a_granted_key_gets_202_and_the_origin_leg_is_placed(): void
    {
        $this->fakeProviderAccepts();

        $response = $this->originate($this->grantedToken());

        // The body is the row as admitted; the inline job then moves the row on.
        $response->assertStatus(202)->assertJsonPath('data.status', 'queued');
        $this->assertTrue(Str::isUuid($response->json('data.id')));
        $payload = $this->sentPayload();
        $this->assertSame('101', $payload['destination']);
        $this->assertSame('102', $payload['caller-id']);
        $this->assertSame(30, $payload['timeout']);
        $this->assertSame(14400, $payload['timeLimit']);
        $this->assertSame('connected', $payload['execute']);
        $this->assertArrayNotHasKey('trunk', $payload);
        $this->assertArrayNotHasKey('cxml', $payload);
        $call = CallOrigination::where('uuid', $response->json('data.id'))->firstOrFail();
        $this->assertSame(['call_origination_id' => $call->id, 'organization_id' => $this->org->id], $this->purposeOf($payload['url']));
        $this->assertSame(['call_origination_id' => $call->id, 'organization_id' => $this->org->id], $this->purposeOf($payload['callback']));
        $this->assertSame(self::PROVIDER_TOKEN, $call->session_token);
        $this->assertSame('origin_ringing', $call->status->value);
    }

    public function test_the_row_is_built_from_server_values_only(): void
    {
        $this->fakeProviderAccepts();
        [$key, $token] = $this->keyWith([['resource' => 'call-originations', 'level' => 'write']]);

        $this->originate($token, [
            'origin' => '101', 'destination' => '102',
            'status' => 'ended', 'outcome' => 'answered', 'session_token' => 'forged',
            'answered_at' => '2020-01-01 00:00:00', 'ended_at' => '2020-01-01 00:00:01',
            'organization_id' => 999999, 'api_key_id' => 999999, 'call_cap_seconds' => 99999,
        ])->assertStatus(202);

        $call = CallOrigination::firstOrFail();
        $this->assertSame($this->org->id, $call->organization_id);
        $this->assertSame($key->id, $call->api_key_id);
        $this->assertSame('origin_ringing', $call->status->value);
        $this->assertNull($call->outcome);
        $this->assertSame(self::PROVIDER_TOKEN, $call->session_token);
        $this->assertNull($call->answered_at);
        $this->assertNull($call->ended_at);
        $this->assertSame(14400, $call->call_cap_seconds);
    }

    public function test_a_zero_empty_or_non_numeric_config_never_produces_a_zero_limit(): void
    {
        $this->fakeProviderAccepts();
        config([
            'call_origination.max_call_seconds' => 0,
            'call_origination.ring_timeout' => '',
            'call_origination.provider_timeout' => 'abc',
        ]);

        $this->originate($this->grantedToken())->assertStatus(202);

        $payload = $this->sentPayload();
        $this->assertSame(1, $payload['timeLimit']);
        $this->assertSame(1, $payload['timeout']);
        $this->assertSame(1, CallOrigination::firstOrFail()->call_cap_seconds);
    }

    public function test_missing_fields_are_a_validation_error_with_no_provider_request(): void
    {
        $this->fakeProviderAccepts();

        $this->originate($this->grantedToken(), ['origin' => '101'])->assertStatus(422)->assertJsonValidationErrors('destination');
        $this->assertNoProviderRequest();
    }

    public function test_the_post_queues_the_call_and_places_nothing(): void
    {
        $this->fakeProviderAccepts();
        Queue::fake();

        $response = $this->originate($this->grantedToken());

        $response->assertStatus(202)->assertJsonPath('data.status', 'queued');
        $call = CallOrigination::firstOrFail();
        $this->assertSame('queued', $call->status->value);
        $this->assertSame($call->uuid, $response->json('data.id'));
        Queue::assertPushed(PlaceCallOrigination::class, 1);
        Queue::assertPushed(PlaceCallOrigination::class, fn (PlaceCallOrigination $job) => $job->callOriginationId === $call->id
            && $job->connection === 'redis'
            && $job->queue === PlaceCallOrigination::QUEUE
            && $job->afterCommit === true);
        $this->assertNoProviderRequest();
    }

    public function test_a_provider_refusal_fails_the_row_and_the_post_still_answers_202(): void
    {
        Http::fake(['*/calls/*/application' => Http::response(['error' => 'no'], 500)]);

        $response = $this->originate($this->grantedToken())->assertStatus(202);

        $call = CallOrigination::firstOrFail();
        $this->assertSame('failed', $call->status->value);
        $this->assertSame('provider_error', $call->outcome->value);
        $this->withToken($this->grantedToken())->getJson('/api/v1/call-originations/'.$response->json('data.id'))
            ->assertOk()->assertJsonPath('data.status', 'failed')->assertJsonPath('data.outcome', 'provider_error');
    }

    public function test_a_connection_timeout_leaves_the_row_placing_and_the_post_answers_202(): void
    {
        Http::fake(['*/calls/*/application' => fn () => throw new ConnectionException('timed out')]);

        $this->originate($this->grantedToken())->assertStatus(202);

        $this->assertSame('placing', CallOrigination::firstOrFail()->status->value);
    }

    public function test_any_other_throwable_is_unknown_and_logged_with_context_only(): void
    {
        Http::fake(['*/calls/*/application' => fn () => throw new RuntimeException('boom 101 +15550100123')]);
        Log::spy();

        $this->originate($this->grantedToken())->assertStatus(202);

        $call = CallOrigination::firstOrFail();
        $this->assertSame('placing', $call->status->value);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => $context === [
            'call_origination_id' => $call->id,
            'exception' => RuntimeException::class,
        ])->once();
    }

    public function test_settings_without_credentials_are_voice_not_configured_with_no_row_and_no_request(): void
    {
        $this->fakeProviderAccepts();
        $settings = CloudonixSettings::forOrganization($this->org->id);
        $settings->domain_api_key = null;
        $settings->save();

        $this->originate($this->grantedToken())
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'voice_not_configured')
            ->assertJsonPath('error.details.field', 'origin');

        $this->assertSame(0, CallOrigination::count());
        $this->assertNoProviderRequest();
    }

    public function test_full_width_digits_are_refused_with_no_provider_request(): void
    {
        $this->fakeProviderAccepts();

        $this->originate($this->grantedToken(), ['origin' => '１０１', 'destination' => '102'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_number')
            ->assertJsonPath('error.details.field', 'origin');

        $this->assertNoProviderRequest();
        $this->assertSame(0, CallOrigination::count());
    }

    public function test_stored_and_sent_numbers_are_the_extensions_own(): void
    {
        $this->fakeProviderAccepts();

        $this->originate($this->grantedToken())->assertStatus(202);

        $call = CallOrigination::firstOrFail();
        $extensions = Extension::withoutGlobalScopes()->where('organization_id', $this->org->id)->pluck('extension_number');
        $this->assertTrue($extensions->contains($call->origin));
        $this->assertTrue($extensions->contains($call->destination));
        $payload = $this->sentPayload();
        $this->assertSame($call->origin, $payload['destination']);
        $this->assertSame($call->destination, $payload['caller-id']);
    }

    public function test_a_configured_provider_timeout_above_five_still_sends_five(): void
    {
        $sent = null;
        Http::fake(['*/calls/*/application' => function ($request, array $options) use (&$sent) {
            $sent = $options['timeout'] ?? null;

            return Http::response(['token' => self::PROVIDER_TOKEN], 200);
        }]);
        config(['call_origination.provider_timeout' => 30]);

        $this->originate($this->grantedToken())->assertStatus(202);

        $this->assertEquals(5, $sent);
    }

    public function test_an_inactive_destination_extension_is_refused_with_no_provider_request(): void
    {
        $this->fakeProviderAccepts();
        $this->assertSame(1, Extension::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)->where('extension_number', '102')->update(['status' => 'inactive']));

        $this->originate($this->grantedToken())
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'unknown_extension')
            ->assertJsonPath('error.details', null);
        $this->assertNoProviderRequest();
        $this->assertSame(0, CallOrigination::count());
    }

    /** @return array<string, array{string, string|null}> */
    public static function recordingModesForAnExtensionOrigin(): array
    {
        return [
            'internal mode records' => ['internal', 'record-from-answer'],
            'outbound mode alone does not record' => ['outbound', null],
        ];
    }

    #[DataProvider('recordingModesForAnExtensionOrigin')]
    public function test_the_connect_recording_still_follows_the_internal_mode(string $mode, ?string $expected): void
    {
        $this->fakeProviderAccepts();
        CloudonixSettings::forOrganization($this->org->id)->update(['call_recording_mode' => $mode]);
        $this->originate($this->grantedToken())->assertStatus(202);

        $cxml = $this->postJson($this->sentPayload()['url'], ['Session' => self::PROVIDER_TOKEN])->assertOk()->getContent();

        $record = simplexml_load_string($cxml)->Dial['record'];
        $this->assertSame($expected, $record === null ? null : (string) $record);
    }
}
