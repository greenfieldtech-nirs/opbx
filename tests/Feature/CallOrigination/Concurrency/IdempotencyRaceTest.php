<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination\Concurrency;

use App\Services\ApiKeyService;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\CallOrigination\Concurrency\Support\OriginationRaceTestCase;
use Tests\Feature\CallOrigination\Support\BuildsOriginationCallbacks;

/** T-032 / S-009 criterion 1: identical parallel requests record one row, one provider request, one call id. */
#[Group('concurrency')]
final class IdempotencyRaceTest extends OriginationRaceTestCase
{
    use BuildsOriginationCallbacks;

    private const ROUNDS = 20;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = $this->createOrganizationWithExtensions();
        [, $this->token] = app(ApiKeyService::class)->create(
            organizationId: $this->org->id, name: 'crm', permissions: [['resource' => 'call-originations', 'level' => 'write']], createdBy: null,
        );
    }

    /** @return array<string, array{int}> */
    public static function parallelRequests(): array
    {
        return ['2 parallel requests' => [2], '5 parallel requests' => [5]];
    }

    #[DataProvider('parallelRequests')]
    public function test_identical_parallel_requests_make_one_row_one_provider_request_and_one_call_id(int $n): void
    {
        // Every round uses a new key, so the count of rows and provider requests must equal the round number.
        $children = $this->spawnChildren($n, ['CALL_ORIGINATION_MAX_CONCURRENT' => '1000', 'CALL_ORIGINATION_MAX_PER_MINUTE' => '1000']);
        for ($round = 1; $round <= self::ROUNDS; $round++) {
            // The route throttle is 60 requests a minute per organization (RateLimitPerOrganization), and 5 x 20 would hit it: reset its counters.
            Redis::connection('cache')->flushdb();
            $command = ['op' => 'http', 'token' => $this->token, 'body' => ['origin' => '101', 'destination' => '102']];
            $results = $this->race($children, array_fill(0, $n, $command + ['key' => "idem-{$n}-{$round}"]));

            $this->assertSame(array_fill(0, $n, 202), array_column($results, 'status'), json_encode($results));
            $ids = array_unique(array_map(fn (array $r) => $r['body']['data']['id'], $results));
            $this->assertCount(1, $ids, "round {$round}: every response carries the same call id");
            $this->assertCount(1, array_filter($results, fn (array $r) => $r['replayed'] === null), "round {$round}: exactly one request created the call");
            $this->assertSame($round, $this->rowCount(), "round {$round}: one row per key");

            $this->drainQueue();
            $this->assertSame($round, $this->providerRequestCount(), "round {$round}: one provider request per key");
        }
    }
}
