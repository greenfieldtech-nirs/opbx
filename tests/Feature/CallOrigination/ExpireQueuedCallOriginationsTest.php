<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationStatus;
use App\Models\CallOrigination;
use App\Models\Organization;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** ATP-3: a queued call never stays queued past max_queue_seconds + 1 min, with or without its job. */
final class ExpireQueuedCallOriginationsTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-12-14 12:00:00';

    private const MAX_QUEUE_SECONDS = 30;

    protected function setUp(): void
    {
        parent::setUp();
        config(['call_origination.max_queue_seconds' => self::MAX_QUEUE_SECONDS]);
        Carbon::setTestNow(self::NOW);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function rowCreated(int $secondsAgo, CallOriginationStatus $status = CallOriginationStatus::QUEUED, ?Organization $org = null): CallOrigination
    {
        $call = CallOrigination::factory()->create([
            'organization_id' => ($org ?? Organization::factory()->create())->id,
            'status' => $status,
            'created_at' => now()->subSeconds($secondsAgo),
        ]);

        return $call;
    }

    private function sweep(): void
    {
        $this->artisan('call-origination:expire-queued')->assertSuccessful();
    }

    public function test_a_queued_row_one_second_before_the_cutoff_becomes_failed_expired(): void
    {
        $call = $this->rowCreated(self::MAX_QUEUE_SECONDS + 1);

        $this->sweep();

        $call->refresh();
        $this->assertSame(CallOriginationStatus::FAILED, $call->status);
        $this->assertSame(CallOriginationOutcome::EXPIRED, $call->outcome);
        $this->assertNotNull($call->ended_at);
    }

    public function test_a_queued_row_created_exactly_at_the_cutoff_is_not_expired(): void
    {
        $call = $this->rowCreated(self::MAX_QUEUE_SECONDS);

        $this->sweep();

        $this->assertSame(CallOriginationStatus::QUEUED, $call->fresh()->status);
    }

    public function test_a_placing_row_is_never_touched_however_old(): void
    {
        $call = $this->rowCreated(86400, CallOriginationStatus::PLACING);

        $this->sweep();

        $call->refresh();
        $this->assertSame(CallOriginationStatus::PLACING, $call->status);
        $this->assertNull($call->outcome);
    }

    public function test_stale_queued_rows_of_two_organizations_are_both_expired(): void
    {
        $first = $this->rowCreated(120);
        $second = $this->rowCreated(120);

        $this->sweep();

        $this->assertSame(CallOriginationStatus::FAILED, $first->fresh()->status);
        $this->assertSame(CallOriginationStatus::FAILED, $second->fresh()->status);
        $this->assertNotSame($first->organization_id, $second->organization_id);
    }

    public function test_a_row_whose_job_was_lost_is_expired_by_the_sweep_alone(): void
    {
        $lost = $this->rowCreated(3600);

        $this->sweep();

        $this->assertSame(CallOriginationOutcome::EXPIRED, $lost->fresh()->outcome);
    }

    public function test_the_command_is_scheduled_every_minute_without_overlap_on_one_server(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($e) => str_contains($e->command, 'call-origination:expire-queued'));

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(5, $event->expiresAt);
        $this->assertTrue($event->onOneServer);
    }

    public static function rowsTheSweepLeavesAlone(): array
    {
        return [
            'origin ringing' => [CallOriginationStatus::ORIGIN_RINGING],
            'connected' => [CallOriginationStatus::CONNECTED],
            'ended' => [CallOriginationStatus::ENDED],
        ];
    }

    #[DataProvider('rowsTheSweepLeavesAlone')]
    public function test_an_old_row_in_any_other_state_is_left_untouched(CallOriginationStatus $status): void
    {
        $call = $this->rowCreated(86400, $status);

        $this->sweep();

        $this->assertSame($status, $call->fresh()->status);
        $this->assertNull($call->fresh()->outcome);
    }
}
