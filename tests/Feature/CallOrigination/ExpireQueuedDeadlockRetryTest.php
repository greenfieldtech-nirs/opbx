<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationStatus;
use App\Models\CallOrigination;
use App\Models\Organization;
use App\Scopes\OrganizationScope;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\TestCase;

/**
 * T-057: the sweep retries a MySQL deadlock (SQLSTATE 40001). Laravel retries only the outermost
 * transaction, so this test commits for real (no wrapping transaction) and cleans up after itself.
 */
final class ExpireQueuedDeadlockRetryTest extends TestCase
{
    use RefreshDatabase;

    protected array $connectionsToTransact = [];

    private const NOW = '2026-12-14 12:00:00';

    private const MAX_QUEUE_SECONDS = 30;

    /** @var list<array<int, mixed>> bindings of every sweep UPDATE the database was asked to run */
    private array $sweepBindings = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['call_origination.max_queue_seconds' => self::MAX_QUEUE_SECONDS]);
        Carbon::setTestNow(self::NOW);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CallOrigination::withoutGlobalScope(OrganizationScope::class)->delete();
        Organization::query()->delete();
        parent::tearDown();
    }

    private function staleQueuedRow(): CallOrigination
    {
        return CallOrigination::factory()->create([
            'organization_id' => Organization::factory()->create()->id,
            'status' => CallOriginationStatus::QUEUED,
            'created_at' => now()->subSeconds(self::MAX_QUEUE_SECONDS + 1),
        ]);
    }

    /** The first $deadlocks sweep UPDATEs fail with the deadlock MySQL raises; time moves on after each, so a recomputed cutoff would differ. */
    private function deadlockTheSweep(int $deadlocks): void
    {
        DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($deadlocks): void {
            if (! str_starts_with($query, 'update `call_originations`')) {
                return;
            }
            $this->sweepBindings[] = $bindings;
            if (count($this->sweepBindings) > $deadlocks) {
                return;
            }
            Carbon::setTestNow(now()->addSeconds(5));

            throw new QueryException(
                'mysql',
                $query,
                $bindings,
                new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', 40001),
            );
        });
    }

    private function cutoffBinding(array $bindings): mixed
    {
        return end($bindings);
    }

    public function test_the_sweep_retries_after_a_first_attempt_deadlock_and_expires_the_same_rows(): void
    {
        $call = $this->staleQueuedRow();
        $this->deadlockTheSweep(1);

        $this->artisan('call-origination:expire-queued')->assertSuccessful();

        $call->refresh();
        $this->assertSame(CallOriginationStatus::FAILED, $call->status);
        $this->assertSame(CallOriginationOutcome::EXPIRED, $call->outcome);
        $this->assertCount(2, $this->sweepBindings, 'one deadlocked attempt, one retry');
    }

    public function test_every_attempt_uses_the_cutoff_computed_once(): void
    {
        $this->staleQueuedRow();
        $this->deadlockTheSweep(2);

        $this->artisan('call-origination:expire-queued')->assertSuccessful();

        $this->assertCount(3, $this->sweepBindings);
        $cutoffs = array_map($this->cutoffBinding(...), $this->sweepBindings);
        $this->assertCount(1, array_unique($cutoffs), 'the cutoff does not move between attempts');
    }

    public function test_three_deadlocks_still_fail_the_command_and_leave_the_row_queued(): void
    {
        $call = $this->staleQueuedRow();
        $this->deadlockTheSweep(3);

        try {
            $this->artisan('call-origination:expire-queued')->run();
            $this->fail('the third deadlock must reach the caller');
        } catch (QueryException $e) {
            $this->assertStringContainsString('SQLSTATE[40001]', $e->getMessage());
        }

        $this->assertCount(3, $this->sweepBindings, 'attempts are bounded at three');
        $this->assertSame(CallOriginationStatus::QUEUED, $call->fresh()->status);
    }
}
