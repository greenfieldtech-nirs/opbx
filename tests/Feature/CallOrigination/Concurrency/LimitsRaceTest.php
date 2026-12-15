<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination\Concurrency;

use App\Enums\CallOriginationStatus;
use App\Models\CallOrigination;
use App\Scopes\OrganizationScope;
use App\Services\ApiKeyService;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\CallOrigination\Concurrency\Support\OriginationRaceTestCase;
use Tests\Feature\CallOrigination\Support\BuildsOriginationCallbacks;

/** T-032 / S-008 criterion 3, S-009: the limits hold under parallel requests, and queued rows count. */
#[Group('concurrency')]
final class LimitsRaceTest extends OriginationRaceTestCase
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

    /** @param  list<string>  $states */
    private function seedRows(array $states, array $attributes = []): void
    {
        foreach ($states as $state) {
            $factory = $state === 'queued'
                ? CallOrigination::factory()->state(['status' => CallOriginationStatus::QUEUED])
                : CallOrigination::factory()->{$state}();
            $factory->create($attributes + ['organization_id' => $this->org->id, 'api_key_id' => $this->keyId]);
        }
    }

    private function wipeRows(): void
    {
        CallOrigination::withoutGlobalScope(OrganizationScope::class)->delete();
    }

    /** Two parallel requests with different keys; returns [statuses sorted, the refused body]. */
    private function twoRequests(array $children, int $round): array
    {
        $cmd = fn (string $k) => ['op' => 'http', 'token' => $this->token, 'key' => "{$k}-{$round}", 'body' => ['origin' => '101', 'destination' => '102']];
        $results = $this->race($children, [$cmd('a'), $cmd('b')]);
        $statuses = array_column($results, 'status');
        sort($statuses);
        $refused = array_values(array_filter($results, fn ($r) => $r['status'] === 429))[0]['body'] ?? null;

        return [$statuses, $refused];
    }

    public function test_with_nine_of_ten_in_progress_two_parallel_requests_give_one_202_one_429_and_ten_rows(): void
    {
        $children = $this->spawnChildren(2);

        for ($round = 1; $round <= self::ROUNDS; $round++) {
            $this->wipeRows();
            // Queued rows are in progress too (ADR-0005 decision 10).
            $this->seedRows(['queued', 'queued', 'queued'], []);
            $this->seedRows(['placing', 'originRinging', 'originRinging', 'connected', 'connected', 'connected']);

            [$statuses, $refused] = $this->twoRequests($children, $round);

            $this->assertSame([202, 429], $statuses, "round {$round}");
            $this->assertSame('concurrent_call_limit', $refused['error']['code']);
            $this->assertSame(10, $this->rowCount(), "round {$round}: exactly 10 rows");
        }
    }

    public function test_the_per_minute_window_holds_under_two_parallel_requests(): void
    {
        $children = $this->spawnChildren(2, ['CALL_ORIGINATION_MAX_CONCURRENT' => '1000']);

        for ($round = 1; $round <= self::ROUNDS; $round++) {
            $this->wipeRows();
            $this->seedRows(array_fill(0, 29, 'ended'), ['created_at' => now()->subSeconds(10)]);

            [$statuses, $refused] = $this->twoRequests($children, $round);

            $this->assertSame([202, 429], $statuses, "round {$round}");
            $this->assertSame('rate_limit', $refused['error']['code']);
            $this->assertSame(30, $this->rowCount(), "round {$round}: exactly 30 rows");
        }
    }

    /** The queued window is max_queue_seconds + 60: a row exactly on the edge counts, one second older does not. */
    public function test_a_queued_row_counts_until_exactly_max_queue_seconds_plus_60(): void
    {
        config(['call_origination.max_concurrent' => 1]);
        $edge = (int) config('call_origination.max_queue_seconds') + 60;
        Carbon::setTestNow(Carbon::parse('2026-03-02 12:00:00'));

        try {
            foreach ([$edge => 429, $edge + 1 => 202] as $age => $expected) {
                $this->wipeRows();
                $this->seedRows(['queued'], ['created_at' => now()->subSeconds($age)]);

                $response = $this->withToken($this->token)->postJson('/api/v1/call-originations', ['origin' => '101', 'destination' => '102']);

                $this->assertSame($expected, $response->status(), "queued row aged {$age} s");
                $this->app['auth']->forgetGuards();
            }
        } finally {
            Carbon::setTestNow();
        }
    }
}
