<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Enums\CallOriginationStatus;
use App\Models\CallOrigination;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Per-organization concurrent and per-minute limits, counted from `call_originations` and
 * enforced together with the insert under one lock (ADR-0003 decisions 3, 4 and 7; SR-09, SR-19).
 */
class OriginationLimiter
{
    private const LOCK_SECONDS = 5;

    private const WINDOW_SECONDS = 60;

    /** Margin every in-progress window carries past the call's own end, for the sweep that closes stale rows (ADR-0005 decision 10). */
    private const SWEEP_SLACK_SECONDS = 60;

    private const CONCURRENT_RETRY_AFTER_SECONDS = 30;

    /**
     * Inserts the row as `placing` unless the organization is at a limit. Callers hold the idempotency lock
     * already: the lock order is fixed, idempotency first, then limits.
     *
     * @param  Closure(): CallOrigination  $insert  Creates the row; runs under the lock, after the limit checks.
     *
     * @throws CallOriginationException
     */
    public function admit(int $organizationId, Closure $insert): CallOrigination
    {
        $lock = $this->acquire("call-origination:limits:{$organizationId}");

        try {
            $this->assertWithinLimits($organizationId);

            return $insert();
        } finally {
            $this->release($lock);
        }
    }

    // shortcut: lock acquire/release duplicates OriginationIdempotency (ADR-0003 decision 7), extract when a third lock site appears.
    /** ADR-0003 decision 7: no lock in time, or a cache error, fails closed. */
    private function acquire(string $lockKey): Lock
    {
        try {
            $lock = Cache::lock($lockKey, self::LOCK_SECONDS);
            $lock->block(max(0, (int) config('call_origination.lock_wait_seconds')));

            return $lock;
        } catch (LockTimeoutException) {
            throw CallOriginationException::serviceBusy();
        } catch (Throwable $e) {
            Log::warning('OriginationLimiter: cache failure', ['exception' => $e::class]);

            throw CallOriginationException::serviceBusy();
        }
    }

    private function release(Lock $lock): void
    {
        try {
            $lock->release();
        } catch (Throwable $e) {
            Log::warning('OriginationLimiter: cache failure', ['exception' => $e::class]); // the lock expires on its own
        }
    }

    private function assertWithinLimits(int $organizationId): void
    {
        if ($this->inProgress($organizationId)->count() >= OriginationConfig::atLeastOne('max_concurrent')) {
            throw CallOriginationException::concurrentCallLimit(self::CONCURRENT_RETRY_AFTER_SECONDS);
        }

        $window = $this->lastMinute($organizationId)->selectRaw('count(*) as placed, min(created_at) as oldest')->first();
        if ((int) $window->placed >= OriginationConfig::atLeastOne('max_per_minute')) {
            throw CallOriginationException::rateLimit($this->secondsUntilOldestLeaves(Carbon::parse($window->oldest)));
        }
    }

    /** Rows still inside their window with no linked CDR (SR-19); the window is per row (ADR-0003 decision 3). */
    private function inProgress(int $organizationId): Builder
    {
        $ring = OriginationConfig::atLeastOne('ring_timeout');
        $now = now();
        $slackSeconds = OriginationConfig::atLeastOne('max_queue_seconds') + self::SWEEP_SLACK_SECONDS;
        $slotStatuses = [CallOriginationStatus::QUEUED, CallOriginationStatus::PLACING, CallOriginationStatus::ORIGIN_RINGING, CallOriginationStatus::CONNECTED];
        $shortWindow = $ring + OriginationConfig::providerTimeoutSeconds() + $slackSeconds;
        // shortcut: the bound uses today's configured caps, so a row inserted under a larger cap and kept after the
        // config was lowered may fall outside it; upgrade if caps become per-organization.
        $longestCap = max(OriginationConfig::atLeastOne('max_call_seconds'), OriginationConfig::atLeastOne('max_external_call_seconds'));
        $longestWindow = max($shortWindow, $longestCap + $ring + $slackSeconds);

        return CallOrigination::where('organization_id', $organizationId)
            // Sargable lower bound for the (organization_id, created_at, status) index; the per-row window below stays exact.
            ->where('created_at', '>=', $now->copy()->subSeconds($longestWindow))
            ->whereIn('status', array_map(fn (CallOriginationStatus $status) => $status->value, $slotStatuses))
            ->whereNotExists(fn ($cdr) => $cdr->from('call_detail_records')
                ->whereColumn('call_detail_records.session_token', 'call_originations.session_token')
                ->whereColumn('call_detail_records.organization_id', 'call_originations.organization_id'))
            ->where(function (Builder $window) use ($ring, $now, $shortWindow, $slackSeconds): void {
                // A queued row is not placed yet: it counts for the queue wait only.
                $window->where(fn (Builder $queued) => $queued
                    ->where('status', CallOriginationStatus::QUEUED->value)
                    ->where('created_at', '>=', $now->copy()->subSeconds($slackSeconds)))
                    // Only a placing row with no token (an `unknown` placement) uses the short window.
                    ->orWhere(fn (Builder $short) => $short
                        ->where('status', CallOriginationStatus::PLACING->value)
                        ->whereNull('session_token')
                        ->where('created_at', '>=', $now->copy()->subSeconds($shortWindow)))
                    ->orWhere(fn (Builder $long) => $long
                        ->where('status', '<>', CallOriginationStatus::QUEUED->value)
                        ->where(fn (Builder $proof) => $proof
                            ->where('status', '<>', CallOriginationStatus::PLACING->value)
                            ->orWhereNotNull('session_token'))
                        ->whereRaw('created_at >= DATE_SUB(?, INTERVAL (call_cap_seconds + ?) SECOND)', [$now->toDateTimeString(), $ring + $slackSeconds]));
            });
    }

    /** A negation, never an IN-list: the index is (organization_id, created_at, status) (architecture.md section 8). */
    private function lastMinute(int $organizationId): Builder
    {
        return CallOrigination::where('organization_id', $organizationId)
            ->where('created_at', '>=', now()->subSeconds(self::WINDOW_SECONDS))
            ->where('status', '<>', CallOriginationStatus::FAILED->value);
    }

    private function secondsUntilOldestLeaves(Carbon $oldest): int
    {
        return max(1, self::WINDOW_SECONDS - (int) $oldest->diffInSeconds(now(), true));
    }
}
