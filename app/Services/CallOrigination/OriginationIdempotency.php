<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Enums\CallOriginationErrorCode;
use App\Models\ApiKey;
use App\Models\CallOrigination;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Makes a retried origination place one call (ADR-0003 decisions 5 and 7, SR-18).
 * Keys are scoped to the organization and the API key; only a placed call and a provider timeout are remembered.
 */
class OriginationIdempotency
{
    private const LOCK_SECONDS = 15;

    /**
     * @param  Closure(): CallOrigination  $place  Places the call; runs at most once per key within the TTL.
     * @return array{0: CallOrigination, 1: bool} the call and whether it is a replay
     *
     * @throws CallOriginationException
     */
    public function replayOrPlace(ApiKey $apiKey, string $idempotencyKey, ClassifiedValue $origin, ClassifiedValue $destination, Closure $place): array
    {
        $scope = $apiKey->organization_id.':'.$apiKey->id.':'.hash('sha256', $idempotencyKey);
        $bodyHash = hash('sha256', json_encode([$origin->number, $destination->number], JSON_THROW_ON_ERROR));

        $lock = $this->acquire("call-origination:idem:{$scope}");

        try {
            return $this->replayOrPlaceLocked("idem:call-origination:{$scope}", $bodyHash, $apiKey, $place);
        } finally {
            $this->release($lock);
        }
    }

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
            throw $this->cacheFailure($e);
        }
    }

    private function release(Lock $lock): void
    {
        try {
            $lock->release();
        } catch (Throwable $e) {
            $this->logCacheFailure($e); // the lock expires on its own; the answer is already decided
        }
    }

    /** @return array{0: CallOrigination, 1: bool} */
    private function replayOrPlaceLocked(string $storeKey, string $bodyHash, ApiKey $apiKey, Closure $place): array
    {
        $stored = $this->lookup($storeKey);
        if ($stored !== null) {
            if ($stored['body_hash'] !== $bodyHash) {
                throw CallOriginationException::idempotencyKeyReused();
            }

            // The row's current state, not the first response: a timed-out call may have progressed since.
            $call = CallOrigination::where('organization_id', $apiKey->organization_id)
                ->where('uuid', $stored['call_origination_id'])
                ->first();
            if ($call !== null) {
                return [$call, true];
            }
            // Only a placed call and a timeout are stored, so a missing row was deleted: nothing is left to replay.
        }

        try {
            $call = $place();
        } catch (CallOriginationException $e) {
            if ($e->errorCode === CallOriginationErrorCode::VOICE_PROVIDER_TIMEOUT) {
                $this->remember($storeKey, $bodyHash, $e->details['call_origination_id']);
            }

            throw $e;
        }
        $this->remember($storeKey, $bodyHash, $call->uuid);

        return [$call, false];
    }

    /** @return array{body_hash: string, call_origination_id: string}|null */
    private function lookup(string $storeKey): ?array
    {
        try {
            return Cache::get($storeKey);
        } catch (Throwable $e) {
            throw $this->cacheFailure($e);
        }
    }

    /** The call already exists when this runs, so a failed write is logged and the answer stays 202 (or the timeout). */
    private function remember(string $storeKey, string $bodyHash, string $callOriginationId): void
    {
        try {
            Cache::put(
                $storeKey,
                ['body_hash' => $bodyHash, 'call_origination_id' => $callOriginationId],
                max(1, (int) config('call_origination.idempotency_ttl')),
            );
        } catch (Throwable $e) {
            $this->logCacheFailure($e);
        }
    }

    private function cacheFailure(Throwable $e): CallOriginationException
    {
        $this->logCacheFailure($e);

        return CallOriginationException::serviceBusy();
    }

    private function logCacheFailure(Throwable $e): void
    {
        Log::warning('OriginationIdempotency: cache failure', ['exception' => $e::class]);
    }
}
