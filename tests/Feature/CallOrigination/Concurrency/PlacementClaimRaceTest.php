<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination\Concurrency;

use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationStatus;
use App\Jobs\PlaceCallOrigination;
use App\Models\CallOrigination;
use App\Scopes\OrganizationScope;
use App\Services\ApiKeyService;
use App\Services\CallOrigination\CallOriginationTransitions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\CallOrigination\Concurrency\Support\OriginationRaceTestCase;
use Tests\Feature\CallOrigination\Support\BuildsOriginationCallbacks;

/** T-032 (ADR-0005): the claim, the sweep, re-delivery, worker death and the real worker, against MySQL, Redis and a fake provider. */
#[Group('concurrency')]
final class PlacementClaimRaceTest extends OriginationRaceTestCase
{
    use BuildsOriginationCallbacks;

    private const ROUNDS = 20;

    private string $token;

    private int $keyId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = $this->createOrganizationWithExtensions();
        [$key, $this->token] = app(ApiKeyService::class)->create(
            organizationId: $this->org->id, name: 'crm', permissions: [['resource' => 'call-originations', 'level' => 'write']], createdBy: null,
        );
        $this->keyId = $key->id;
    }

    private function queued(array $attributes = []): CallOrigination
    {
        return CallOrigination::factory()->create($attributes + [
            'organization_id' => $this->org->id, 'api_key_id' => $this->keyId, 'status' => CallOriginationStatus::QUEUED,
        ]);
    }

    private function maxQueue(): int
    {
        return (int) config('call_origination.max_queue_seconds');
    }

    /** @return array<string, array{int}> */
    public static function workers(): array
    {
        return ['2 workers' => [2], '5 workers' => [5]];
    }

    #[DataProvider('workers')]
    public function test_parallel_jobs_for_one_queued_row_make_one_provider_request(int $n): void
    {
        $children = $this->spawnChildren($n);

        for ($round = 1; $round <= self::ROUNDS; $round++) {
            $call = $this->queued();
            $this->race($children, array_fill(0, $n, ['op' => 'place', 'id' => $call->id]));

            $this->assertSame($round, $this->providerRequestCount(), "round {$round}: one provider request");
            $row = $this->row($call->id);
            $this->assertSame(CallOriginationStatus::ORIGIN_RINGING, $row->status, "round {$round}: placed once, not expired by the losers");
            $this->assertNotNull($row->session_token);
        }
    }

    /** A job that starts after the first one finished must not place again: only the status guard stops it. */
    public function test_a_straggler_job_after_the_row_was_placed_makes_no_second_request(): void
    {
        $children = $this->spawnChildren(2);

        for ($round = 1; $round <= self::ROUNDS; $round++) {
            $call = $this->queued();
            $this->race($children, [['op' => 'place', 'id' => $call->id], ['op' => 'place', 'id' => $call->id, 'delay_ms' => 400]]);

            $this->assertSame($round, $this->providerRequestCount(), "round {$round}");
            $this->assertSame(CallOriginationStatus::ORIGIN_RINGING, $this->row($call->id)->status);
        }
    }

    public function test_a_job_run_after_max_queue_seconds_places_nothing_and_leaves_the_row_expired(): void
    {
        $children = $this->spawnChildren(2);
        $call = $this->queued(['created_at' => now()->subSeconds($this->maxQueue() + 5)]);

        $this->race($children, array_fill(0, 2, ['op' => 'place', 'id' => $call->id]));

        $this->assertSame(0, $this->providerRequestCount());
        $row = $this->row($call->id);
        $this->assertSame(CallOriginationStatus::FAILED, $row->status);
        $this->assertSame(CallOriginationOutcome::EXPIRED, $row->outcome);
    }

    /** ATP-3: a row at the cutoff, the claim and the sweep in parallel processes: exactly one wins. */
    public function test_claim_and_sweep_on_a_row_at_the_cutoff_have_exactly_one_winner(): void
    {
        $children = $this->spawnChildren(2);
        $wins = ['placed' => 0, 'expired' => 0];
        $deadlocks = ['sweep' => 0, 'place' => 0];

        for ($round = 1; $round <= self::ROUNDS; $round++) {
            $before = $this->providerRequestCount();
            $call = $this->queued(['created_at' => now()->subSeconds($this->maxQueue())]);

            $results = $this->race($children, [['op' => 'place', 'id' => $call->id], ['op' => 'sweep']]);

            // MySQL may pick either side as the deadlock victim. A sweep victim is rolled back (the claim wins); a claim victim
            // fails its job (tries = 1) and the failed() hook expires the still-queued row. Either way the invariants below hold.
            foreach ($results as $result) {
                if (isset($result['deadlock'])) {
                    $deadlocks[$result['deadlock']]++;
                }
            }
            if (! isset($results[1]['deadlock'])) {
                $this->assertSame(0, $results[1]['exit']);
            }
            $row = $this->row($call->id);
            $requests = $this->providerRequestCount() - $before;
            if ($row->status === CallOriginationStatus::ORIGIN_RINGING) {
                $this->assertSame(1, $requests, "round {$round}: placed, one request");
                $wins['placed']++;
            } else {
                $this->assertSame(CallOriginationStatus::FAILED, $row->status, "round {$round}");
                $this->assertSame(CallOriginationOutcome::EXPIRED, $row->outcome);
                $this->assertSame(0, $requests, "round {$round}: expired AND placed is the forbidden case");
                $wins['expired']++;
            }
        }
        $this->assertSame(self::ROUNDS, array_sum($wins));
        if (array_sum($deadlocks) > 0) {
            // FINDING (Minor, T-057): the sweep and the job's claim deadlock (SQLSTATE 40001); remove this tolerance with T-057.
            $this->markTestIncomplete('deadlock victims in '.self::ROUNDS." rounds: sweep {$deadlocks['sweep']}, claim {$deadlocks['place']} (invariants held in every round)");
        }
    }

    /** The sweep (created_at < cutoff) and the claim (created_at >= cutoff) are exact complements at every second around the cutoff. */
    public function test_sweep_and_claim_are_exact_complements_around_the_cutoff(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-02 12:00:00'));
        $transitions = app(CallOriginationTransitions::class);

        try {
            foreach ([-2, -1, 0, 1, 2] as $offset) {
                $age = $this->maxQueue() + $offset; // seconds the row has waited
                $claimed = $this->queued(['created_at' => now()->subSeconds($age)]);
                $claimable = $transitions->claim($claimed->id, now()->subSeconds($this->maxQueue()));
                CallOrigination::withoutGlobalScope(OrganizationScope::class)->delete();

                $swept = $this->queued(['created_at' => now()->subSeconds($age)]);
                Artisan::call('call-origination:expire-queued');
                $expirable = $this->row($swept->id)->status === CallOriginationStatus::FAILED;
                CallOrigination::withoutGlobalScope(OrganizationScope::class)->delete();

                $this->assertNotSame($claimable, $expirable, "age = max_queue_seconds {$offset}: exactly one of claim and sweep takes the row");
                $this->assertSame($age <= $this->maxQueue(), $claimable, "age {$age}");
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_the_same_job_pushed_twice_makes_one_provider_request(): void
    {
        $call = $this->queued();
        PlaceCallOrigination::dispatch($call->id);
        PlaceCallOrigination::dispatch($call->id);

        $this->drainQueue();

        $this->assertSame(1, $this->providerRequestCount());
        $this->assertSame(CallOriginationStatus::ORIGIN_RINGING, $this->row($call->id)->status);
    }

    /** Worker killed after the provider received the request, before the result was written. */
    public function test_worker_death_after_accept_then_retry_then_connect_callback_makes_no_second_leg(): void
    {
        $this->providerMode('hold');
        $call = $this->queued();
        $child = $this->spawnChild();
        $this->sendToChild($child, ['op' => 'place', 'id' => $call->id, 'barrier' => 'solo', 'parties' => 1]);
        $this->assertTrue($this->providerReceivedAHeldRequest(), 'the provider got the request');
        $this->killChild($child);
        $this->providerMode('accept');

        $row = $this->row($call->id);
        $this->assertSame(CallOriginationStatus::PLACING, $row->status);
        $this->assertNull($row->session_token);
        $this->assertSame(1, $this->providerRequestCount());

        // queue:retry after a job timeout: log a real pushed job as failed (the timeout kill itself is not driven), then retry it.
        PlaceCallOrigination::dispatch($call->id);
        $job = app('queue')->connection('redis')->pop(PlaceCallOrigination::QUEUE);
        app('queue.failer')->log('redis', PlaceCallOrigination::QUEUE, $job->getRawBody(), new \RuntimeException('timed out'));
        $job->delete();
        Artisan::call('queue:retry', ['id' => ['all']]);
        $this->drainQueue();

        $row = $this->row($call->id);
        $this->assertSame(1, $this->providerRequestCount(), 'the retry made no second leg');
        $this->assertSame(CallOriginationStatus::PLACING, $row->status);

        // A signed connect callback stores the token; 300 s is past the short window (no-token placing), so only the long window can count it.
        CallOrigination::withoutGlobalScope(OrganizationScope::class)->whereKey($call->id)->update(['created_at' => now()->subSeconds(300)]);
        $this->postConnect($this->row($call->id), ['Session' => 'late-token-1'])->assertOk();
        $row = $this->row($call->id);
        $this->assertSame('late-token-1', $row->session_token);

        config(['call_origination.max_concurrent' => 1]);
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token)->postJson('/api/v1/call-originations', ['origin' => '101', 'destination' => '102'])
            ->assertStatus(429)->assertJsonPath('error.code', 'concurrent_call_limit');
        $this->assertSame(1, $this->providerRequestCount());
    }

    /** ATP-4: a real queue:work process serves a real POST. */
    public function test_a_real_worker_places_a_posted_call_within_five_seconds(): void
    {
        $worker = $this->spawnChild('worker', [
            'DIALER_WORKER_API_TOKEN' => '', 'DIALER_WORKER_API_TOKEN_SECONDARY' => '', 'AMD_WORKER_API_TOKEN' => '', 'ACD_WORKER_API_TOKEN' => '',
        ]);

        $response = $this->withToken($this->token)->postJson('/api/v1/call-originations', ['origin' => '101', 'destination' => '102']);
        $response->assertStatus(202);
        $started = microtime(true);
        $id = CallOrigination::withoutGlobalScope(OrganizationScope::class)->where('uuid', $response->json('data.id'))->value('id');

        while ($this->row($id)->status !== CallOriginationStatus::ORIGIN_RINGING) {
            $this->assertLessThan(5.0, microtime(true) - $started, 'origin_ringing within 5 s');
            usleep(50_000);
        }

        $seen = json_decode($this->childLine($worker, 5), true)['worker_tokens'];
        $this->assertSame(['dialer', 'dialer_secondary', 'amd', 'acd'], array_keys($seen));
        foreach ($seen as $name => $value) {
            $this->assertEmpty($value, "SR-27: the origination worker holds no {$name} token");
        }
        $this->assertSame(1, $this->providerRequestCount());
    }
}
