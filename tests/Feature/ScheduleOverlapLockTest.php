<?php

declare(strict_types=1);

namespace Tests\Feature;

use Cron\CronExpression;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Tests\TestCase;

class ScheduleOverlapLockTest extends TestCase
{
    public function test_frequent_jobs_do_not_keep_an_overlap_lock_for_long_after_a_crash(): void
    {
        $this->app->make(Kernel::class)->bootstrap();

        $checked = 0;
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            $cron = new CronExpression($event->expression);
            $first = $cron->getNextRunDate('2026-01-01 00:00:00', 0, true);
            $interval = intdiv($cron->getNextRunDate($first)->getTimestamp() - $first->getTimestamp(), 60);

            if (! $event->withoutOverlapping || $interval >= 1440) {
                continue;
            }

            // A killed run never releases its lock, so it may only outlive a few runs.
            $this->assertLessThanOrEqual(max(5, $interval), $event->expiresAt, (string) $event->command);
            $checked++;
        }

        $this->assertGreaterThanOrEqual(5, $checked);
    }
}
