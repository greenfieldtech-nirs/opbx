<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Enums\CallOriginationErrorCode;
use App\Models\ApiKey;
use App\Models\CallOrigination;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;

/**
 * Makes a retried origination place one call (ADR-0003 decisions 5 and 7, SR-18).
 * Keys are scoped to the organization and the API key; only a placed call and a provider timeout are remembered.
 */
class OriginationIdempotency
{
    private const LOCK_SECONDS = 10;

    /**
     * @param  Closure(): CallOrigination  $place  Places the call; runs at most once per key within the TTL.
     * @return array{0: CallOrigination, 1: bool} the call and whether it is a replay
     *
     * @throws CallOriginationException
     */
    public function run(ApiKey $apiKey, string $idempotencyKey, ClassifiedValue $origin, ClassifiedValue $destination, Closure $place): array
    {
        $scope = $apiKey->organization_id.':'.$apiKey->id.':'.hash('sha256', $idempotencyKey);
        $bodyHash = hash('sha256', json_encode([$origin->number, $destination->number], JSON_THROW_ON_ERROR));

        try {
            return Cache::lock("call-origination:idem:{$scope}", self::LOCK_SECONDS)->block(
                max(0, (int) config('call_origination.lock_wait_seconds')),
                fn () => $this->locked("idem:call-origination:{$scope}", $bodyHash, $apiKey, $place),
            );
        } catch (LockTimeoutException) {
            throw CallOriginationException::serviceBusy();
        }
    }

    /** @return array{0: CallOrigination, 1: bool} */
    private function locked(string $storeKey, string $bodyHash, ApiKey $apiKey, Closure $place): array
    {
        $stored = Cache::get($storeKey);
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

    private function remember(string $storeKey, string $bodyHash, string $callOriginationId): void
    {
        Cache::put(
            $storeKey,
            ['body_hash' => $bodyHash, 'call_origination_id' => $callOriginationId],
            max(1, (int) config('call_origination.idempotency_ttl')),
        );
    }
}
