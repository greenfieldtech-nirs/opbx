<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\ExtensionType;
use App\Models\CallOrigination;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\CallOrigination\Support\FakesCloudonixOrigination;
use Tests\TestCase;

/**
 * T-062: a refusal that depends on an extension answers one body whichever leg it is, and is decided after every
 * other refusal, so the POST is no extension oracle (SR-16).
 *
 * Extensions of the key's organization: 101 and 102 (from the setup, usable), 103 usable too, 201 inactive,
 * 301 a queue (cannot originate), 401 a forward (outward dialing), 999 and 998 exist nowhere.
 */
final class OriginateCallUniformUnknownExtensionTest extends TestCase
{
    use FakesCloudonixOrigination;
    use RefreshDatabase;

    private const EXTERNAL = '+12025550123';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-16 10:00:00');
        $this->setUpOrigination();
        $this->fakeProviderAccepts();
        $this->extension('103');
        $this->extension('201', ['status' => 'inactive']);
        $this->extension('301', ['type' => ExtensionType::QUEUE->value]);
        $this->extension('401', ['type' => ExtensionType::FORWARD->value]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $attributes */
    private function extension(string $number, array $attributes = [], ?Organization $org = null): void
    {
        Extension::factory()->create($attributes + ['organization_id' => ($org ?? $this->org)->id, 'extension_number' => $number, 'user_id' => null, 'type' => ExtensionType::USER->value]);
    }

    /** @return list<array{origin: string, destination: string}> unknown, inactive and usable destination from the usable origin 101 */
    private function destinationVariants(): array
    {
        return array_map(fn (string $d) => ['origin' => '101', 'destination' => $d], ['999', '201', '103']);
    }

    /** @return list<array{origin: string, destination: string}> unknown, inactive, wrong-type and usable origin to the usable destination 102 */
    private function originVariants(): array
    {
        return array_map(fn (string $o) => ['origin' => $o, 'destination' => '102'], ['999', '201', '301', '103']);
    }

    /**
     * Sends each request and asserts one status and code; returns the number of distinct (body, Retry-After) answers.
     *
     * @param  list<array<string, string>>  $requests
     */
    private function distinctAnswers(string $token, array $requests, int $status, string $code, ?string $idempotencyKey = null): int
    {
        $answers = [];
        foreach ($requests as $body) {
            $request = $idempotencyKey === null ? $this->withToken($token) : $this->withToken($token)->withHeader('Idempotency-Key', $idempotencyKey);
            $response = $request->postJson('/api/v1/call-originations', $body)->assertStatus($status)->assertJsonPath('error.code', $code);
            $answers[] = $response->getContent().'|'.$response->headers->get('Retry-After');
        }

        return count(array_unique($answers));
    }

    private function deactivate(string $number): void
    {
        $this->assertSame(1, Extension::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('extension_number', $number)->update(['status' => 'inactive']));
    }

    private function removeVoiceSettings(): void
    {
        CloudonixSettings::forOrganization($this->org->id)->delete();
    }

    public function test_every_unusable_destination_answers_the_bytes_of_an_unknown_number(): void
    {
        $this->extension('403', ['type' => ExtensionType::FORWARD->value, 'status' => 'inactive']);
        $this->extension('404', ['type' => ExtensionType::CUSTOM_LOGIC->value]);
        $this->extension('777', ['status' => 'inactive'], Organization::factory()->create());
        $this->extension('778', ['type' => ExtensionType::FORWARD->value], Organization::factory()->create());
        $requests = array_map(fn (string $d) => ['origin' => '101', 'destination' => $d], ['999', '201', '401', '403', '404', '777', '778']);

        $distinct = $this->distinctAnswers($this->grantedToken(), $requests, 422, 'unknown_extension');

        $this->assertSame(1, $distinct);
        $this->assertNoProviderRequest();
        $this->assertSame(0, CallOrigination::count());
    }

    public function test_every_unusable_origin_answers_the_bytes_of_an_unknown_number(): void
    {
        $this->extension('302', ['type' => ExtensionType::FORWARD->value]);
        $this->extension('303', ['type' => ExtensionType::CUSTOM_LOGIC->value, 'status' => 'inactive']);
        $this->extension('777', ['type' => ExtensionType::QUEUE->value], Organization::factory()->create());
        $requests = array_map(fn (string $o) => ['origin' => $o, 'destination' => '102'], ['999', '201', '301', '302', '303', '777']);

        $distinct = $this->distinctAnswers($this->grantedToken(), $requests, 422, 'unknown_extension');

        $this->assertSame(1, $distinct);
        $this->assertNoProviderRequest();
        $this->assertSame(0, CallOrigination::count());
    }

    /** "Identical" covers every response header, not only the body: only Date, Set-Cookie and the throttle's remaining counter and the CSP nonce may differ between requests. */
    public function test_every_unusable_leg_answers_the_same_headers_as_an_unknown_number(): void
    {
        $token = $this->grantedToken();
        $requests = [
            ['origin' => '101', 'destination' => '999'],
            ['origin' => '101', 'destination' => '201'],
            ['origin' => '101', 'destination' => '401'],
            ['origin' => '999', 'destination' => '102'],
            ['origin' => '301', 'destination' => '102'],
            ['origin' => '201', 'destination' => '999'],
        ];

        $answers = array_map(function (array $body) use ($token): string {
            $headers = $this->withToken($token)->postJson('/api/v1/call-originations', $body)->assertStatus(422)->headers->all();
            // x-ratelimit-remaining is the route throttle's per-request counter (60, 59, 58, ...): it counts requests, not extensions.
            unset($headers['date'], $headers['set-cookie'], $headers['x-ratelimit-remaining']);
            ksort($headers);

            // The CSP nonce is random for every response; the rest of the header is compared.
            return preg_replace("/'nonce-[^']*'/", "'nonce-X'", json_encode($headers, JSON_THROW_ON_ERROR));
        }, $requests);

        $this->assertSame(1, count(array_unique($answers)), implode("\n", $answers));
    }

    public function test_the_unknown_extension_answer_says_nothing_about_which_number_failed(): void
    {
        $response = $this->originate($this->grantedToken(), ['origin' => '999', 'destination' => '102'])->assertStatus(422);

        $this->assertNull($response->json('error.details'));
        $this->assertStringContainsString('"details":null', $response->getContent());
        $this->assertSame('The origin or the destination is not a usable extension.', $response->json('error.message'));
    }

    public function test_one_unusable_leg_and_both_unusable_legs_answer_the_same_body(): void
    {
        $token = $this->grantedToken();
        $requests = [
            ['origin' => '201', 'destination' => '999'],
            ['origin' => '999', 'destination' => '102'],
            ['origin' => '101', 'destination' => '999'],
            ['origin' => '301', 'destination' => '201'],
        ];

        $this->assertSame(1, $this->distinctAnswers($token, $requests, 422, 'unknown_extension'));
    }

    public function test_a_replayed_422_with_the_same_idempotency_key_answers_the_same_bytes_and_stores_nothing(): void
    {
        $token = $this->grantedToken();
        $requests = [
            ['origin' => '101', 'destination' => '401'],
            ['origin' => '101', 'destination' => '401'],
            ['origin' => '101', 'destination' => '999'],
        ];

        $distinct = $this->distinctAnswers($token, $requests, 422, 'unknown_extension', 'k-62');

        $this->assertSame(1, $distinct);
        $this->assertSame(0, CallOrigination::count());
        $this->assertNoProviderRequest();
    }

    public function test_the_error_codes_of_the_removed_cases_appear_nowhere_in_the_answer(): void
    {
        $token = $this->grantedToken();

        foreach ([['201', '102'], ['301', '102'], ['101', '201']] as [$o, $d]) {
            $content = $this->originate($token, ['origin' => $o, 'destination' => $d])->assertStatus(422)->getContent();
            $this->assertStringNotContainsString('inactive', $content);
            $this->assertStringNotContainsString('cannot_originate', $content);
            $this->assertStringNotContainsString('external_origin_not_permitted', $content);
        }
    }

    /** Test 1 (F-1): a reused key is refused by the key, not by the extensions, so it cannot probe them. */
    public function test_a_reused_idempotency_key_answers_409_whatever_the_extensions_are(): void
    {
        $token = $this->grantedToken();
        $this->withToken($token)->withHeader('Idempotency-Key', 'k1')
            ->postJson('/api/v1/call-originations', ['origin' => '101', 'destination' => '102'])->assertStatus(202);

        $distinct = $this->distinctAnswers($token, [...$this->destinationVariants(), ...$this->originVariants()], 409, 'idempotency_key_reused', 'k1');

        $this->assertSame(1, $distinct);
        $this->assertSame(1, CallOrigination::count());
        $this->assertCount(1, $this->providerRequests());
    }

    /** Test 2 (F-2): the voice check comes before the extension checks. */
    public function test_missing_voice_settings_answer_voice_not_configured_whatever_the_extensions_are(): void
    {
        $token = $this->grantedToken();
        $this->removeVoiceSettings();

        $distinct = $this->distinctAnswers($token, [...$this->destinationVariants(), ...$this->originVariants()], 422, 'voice_not_configured');

        $this->assertSame(1, $distinct);
        $this->assertSame(0, CallOrigination::count());
        $this->assertNoProviderRequest();
    }

    /** Test 3 (F-2): the limits come before the extension checks. */
    public function test_the_concurrent_limit_answers_429_whatever_the_extensions_are(): void
    {
        config(['call_origination.max_concurrent' => 2]);
        $token = $this->grantedToken();
        CallOrigination::factory()->count(2)->connected()->create(['organization_id' => $this->org->id]);

        $distinct = $this->distinctAnswers($token, [...$this->destinationVariants(), ...$this->originVariants()], 429, 'concurrent_call_limit');

        $this->assertSame(1, $distinct);
        $this->assertSame(2, CallOrigination::count());
        $this->assertNoProviderRequest();
    }

    public function test_the_per_minute_limit_answers_429_whatever_the_extensions_are(): void
    {
        config(['call_origination.max_concurrent' => 100, 'call_origination.max_per_minute' => 2]);
        $token = $this->grantedToken();
        CallOrigination::factory()->count(2)->ended()->create(['organization_id' => $this->org->id, 'created_at' => now()->subSeconds(20)]);

        $distinct = $this->distinctAnswers($token, [...$this->destinationVariants(), ...$this->originVariants()], 429, 'rate_limit');

        $this->assertSame(1, $distinct);
        $this->assertSame(2, CallOrigination::count());
        $this->assertNoProviderRequest();
    }

    public function test_a_held_limits_lock_answers_503_whatever_the_extensions_are(): void
    {
        // The clock is frozen, and Lock::block() measures its wait with it: only a zero wait ends.
        config(['call_origination.lock_wait_seconds' => 0]);
        $token = $this->grantedToken();
        $lock = Cache::lock("call-origination:limits:{$this->org->id}", 30);
        $this->assertTrue($lock->get());

        $distinct = $this->distinctAnswers($token, [...$this->destinationVariants(), ...$this->originVariants()], 503, 'service_busy');
        $lock->release();

        $this->assertSame(1, $distinct);
        $this->assertSame(0, CallOrigination::count());
        $this->assertNoProviderRequest();
    }

    public function test_an_unknown_extension_refusal_leaves_the_limits_lock_free_for_the_next_request(): void
    {
        $token = $this->grantedToken();
        $this->originate($token, ['origin' => '101', 'destination' => '999'])->assertStatus(422);

        $lock = Cache::lock("call-origination:limits:{$this->org->id}", 5);
        $this->assertTrue($lock->get());
        $lock->release();
        $this->originate($token)->assertStatus(202);
    }

    /** Test 4: a replay is answered before the extensions are read, so a later change cannot turn it into a refusal. */
    public function test_a_replay_is_still_202_after_the_destination_is_deactivated(): void
    {
        $this->assertReplayAfter(fn () => $this->deactivate('102'));
    }

    public function test_a_replay_is_still_202_after_the_origin_is_deactivated(): void
    {
        $this->assertReplayAfter(fn () => $this->deactivate('101'));
    }

    public function test_a_replay_is_still_202_after_the_voice_settings_are_deleted(): void
    {
        $this->assertReplayAfter(fn () => $this->removeVoiceSettings());
    }

    private function assertReplayAfter(callable $change): void
    {
        $token = $this->grantedToken();
        $body = ['origin' => '101', 'destination' => '102'];
        $send = fn (string $key) => $this->withToken($token)->withHeader('Idempotency-Key', $key)->postJson('/api/v1/call-originations', $body);
        $first = $send('k1')->assertStatus(202);

        $change();

        $replay = $send('k1')->assertStatus(202)->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json('data.id'), $replay->json('data.id'));
        $this->assertSame(1, CallOrigination::count());
        $this->assertCount(1, $this->providerRequests());

        $send('k2')->assertStatus(422);
        $this->assertSame(1, CallOrigination::count());
    }

    /** Test 5 (S-1): with one leg unknown, the other leg's state cannot be read from the answer. */
    public function test_with_an_unknown_destination_every_origin_state_answers_the_same_body(): void
    {
        $requests = array_map(fn (string $o) => ['origin' => $o, 'destination' => '999'], ['998', '201', '301', '101']);

        $this->assertSame(1, $this->distinctAnswers($this->grantedToken(), $requests, 422, 'unknown_extension'));
        $this->assertNoProviderRequest();
        $this->assertSame(0, CallOrigination::count());
    }

    public function test_with_an_unknown_origin_every_destination_state_answers_the_same_body_as_with_an_unknown_destination(): void
    {
        $token = $this->grantedToken();
        $originUnknown = array_map(fn (string $d) => ['origin' => '999', 'destination' => $d], ['998', '201', '401', '103']);
        $destinationUnknown = array_map(fn (string $o) => ['origin' => $o, 'destination' => '999'], ['998', '201', '301', '103']);

        $this->assertSame(1, $this->distinctAnswers($token, [...$originUnknown, ...$destinationUnknown], 422, 'unknown_extension'));
        $this->assertNoProviderRequest();
        $this->assertSame(0, CallOrigination::count());
    }

    /** Test 6: the external-origin refusals stay ahead of the extension checks (guard; green before and after). */
    public function test_a_refused_outside_origin_answers_the_same_whatever_the_destination_extension_is(): void
    {
        $token = $this->keyWith([
            ['resource' => 'call-originations', 'level' => 'write'],
            ['resource' => 'call-originations-external', 'level' => 'write'],
        ])[1];
        $requests = array_map(fn (string $d) => ['origin' => self::EXTERNAL, 'destination' => $d], ['999', '201', '103']);

        $this->assertSame(1, $this->distinctAnswers($token, $requests, 422, 'origin_not_allowed'));
        $this->assertNoProviderRequest();
        $this->assertSame(0, CallOrigination::count());
    }

    /** Test 7: the same number of extension reads for every combination, so the cost does not say which leg failed. */
    public function test_the_number_of_extension_lookups_does_not_depend_on_which_leg_is_unusable(): void
    {
        $token = $this->grantedToken();
        $combinations = [
            'unknown, unknown' => ['999', '998'],
            'inactive, unknown' => ['201', '999'],
            'usable, unknown' => ['103', '999'],
            'unknown, usable' => ['999', '103'],
        ];

        $counts = array_map(fn (array $pair) => $this->extensionQueriesOf($token, ['origin' => $pair[0], 'destination' => $pair[1]]), $combinations);

        $this->assertSame(1, count(array_unique($counts)), json_encode($counts, JSON_THROW_ON_ERROR));
        $this->assertGreaterThan(0, reset($counts));
    }

    /** @param  array<string, string>  $body */
    private function extensionQueriesOf(string $token, array $body): int
    {
        $count = 0;
        DB::listen(function ($query) use (&$count): void {
            $count += str_contains($query->sql, 'from `extensions`') ? 1 : 0;
        });

        $this->originate($token, $body)->assertStatus(422);

        return $count;
    }
}
