<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationStatus;
use App\Models\CallOrigination;
use App\Scopes\OrganizationScope;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

/**
 * The state machine writes of ADR-0003 decision 6. Every write is one guarded conditional
 * UPDATE, so two concurrent callbacks cannot both win. Callers load the row under the
 * signed organization first; the id alone identifies the row here.
 */
final class CallOriginationTransitions
{
    private const SWEEP_ATTEMPTS = 3;

    /** The provider accepted the origin leg: placing to origin_ringing, unless a callback got there first. */
    public function markOriginRinging(int $id): bool
    {
        return $this->guarded($id, [CallOriginationStatus::PLACING])
            ->update(['status' => CallOriginationStatus::ORIGIN_RINGING->value]) === 1;
    }

    /**
     * The provider accepted the origin leg: placing to origin_ringing and the session token, in ONE update
     * (ADR-0005 decision 8), so a fault can never leave the row ringing without its token. The token is set
     * once: the row matches only when it holds no token yet, or already holds exactly this one (an early status
     * callback may have stored it; the comparison is BINARY because the column collation ignores case and
     * trailing spaces). A different stored token matches no row: the row stays placing for its callbacks and a
     * warning with the row id is logged. A fault logs codes only and throws a message without the token (SR-12);
     * the row then stays placing, which the connect callback accepts.
     */
    public function acceptOrigin(int $id, #[\SensitiveParameter] ?string $token): bool
    {
        $attributes = ['status' => CallOriginationStatus::ORIGIN_RINGING->value];
        $query = $this->guarded($id, [CallOriginationStatus::PLACING]);
        $hasToken = $token !== null && $token !== '';

        if ($hasToken) {
            $attributes['session_token'] = $token;
            $query->where(fn (Builder $stored) => $stored->whereNull('session_token')->orWhereRaw('session_token = BINARY ?', [$token]));
        }

        try {
            $accepted = $query->update($attributes) === 1;
        } catch (QueryException $e) {
            $this->logWriteFault('accept origin', $id, $e);

            throw new RuntimeException('Accepting the origin leg failed for call origination '.$id);
        }

        if (! $accepted && $hasToken) {
            $this->warnWhenTokenDiffers($id);
        }

        return $accepted;
    }

    private function warnWhenTokenDiffers(int $id): void
    {
        $row = $this->query($id)->first(['status', 'session_token']);

        if ($row?->status === CallOriginationStatus::PLACING && $row->session_token !== null) {
            Log::warning('Call origination accept left the row placing: it holds a different session reference', ['call_origination_id' => $id]);
        }
    }

    /** A worker takes a queued call, unless it waited past the cutoff (computed in PHP by the caller). Whole-second comparison: the bound cutoff and created_at are both 'Y-m-d H:i:s'. */
    public function claim(int $id, CarbonInterface $cutoff): bool
    {
        return $this->guarded($id, [CallOriginationStatus::QUEUED])
            ->where('created_at', '>=', $cutoff)
            ->update(['status' => CallOriginationStatus::PLACING->value]) === 1;
    }

    /** A queued call that waited too long ends as failed / expired. */
    public function expire(int $id): bool
    {
        return $this->guarded($id, [CallOriginationStatus::QUEUED])
            ->update($this->failedAttributes(CallOriginationOutcome::EXPIRED)) === 1;
    }

    /**
     * The sweep: every queued call, in every organization, created before the cutoff. Returns the count. Whole-second comparison, as in claim().
     * The caller computes the cutoff once, so every attempt of the retried update uses the same one (ADR-0005). The update can deadlock
     * with a job's claim (SQLSTATE 40001); the transaction wrapper retries it, up to SWEEP_ATTEMPTS, then rethrows.
     * (Laravel retries only at the outermost transaction level: inside an outer transaction the error propagates.)
     */
    public function expireOlderThan(CarbonInterface $cutoff): int
    {
        return DB::transaction(fn (): int => CallOrigination::withoutGlobalScope(OrganizationScope::class)
            ->where('status', CallOriginationStatus::QUEUED->value)
            ->where('created_at', '<', $cutoff)
            ->update($this->failedAttributes(CallOriginationOutcome::EXPIRED)), self::SWEEP_ATTEMPTS);
    }

    /** @var list<CallOriginationOutcome> */
    private const FAILURE_OUTCOMES = [
        CallOriginationOutcome::PROVIDER_ERROR,
        CallOriginationOutcome::INTERNAL_ERROR,
        CallOriginationOutcome::CANCELLED,
        CallOriginationOutcome::DESTINATION_NOT_ALLOWED,
        CallOriginationOutcome::DESTINATION_BLOCKED,
        CallOriginationOutcome::OUTBOUND_ROUTE_MISCONFIGURED,
        CallOriginationOutcome::ORIGIN_NOT_ALLOWED,
        CallOriginationOutcome::ORIGIN_BLOCKED,
    ];

    /**
     * A call being placed ends as failed with the given outcome.
     *
     * @throws InvalidArgumentException when the outcome is not a failure one; nothing is written
     */
    public function fail(int $id, CallOriginationOutcome $outcome): bool
    {
        if (! in_array($outcome, self::FAILURE_OUTCOMES, true)) {
            throw new InvalidArgumentException("{$outcome->value} is not a failure outcome");
        }

        return $this->guarded($id, [CallOriginationStatus::PLACING])->update($this->failedAttributes($outcome)) === 1;
    }

    /** The origin answered. True for exactly one caller: the one whose update changed the row. */
    public function connect(int $id): bool
    {
        return $this->guarded($id, [CallOriginationStatus::PLACING, CallOriginationStatus::ORIGIN_RINGING])
            ->update(['status' => CallOriginationStatus::CONNECTED->value, 'answered_at' => now()]) === 1;
    }

    /** @var list<CallOriginationOutcome> */
    private const CONNECT_REFUSAL_OUTCOMES = [
        CallOriginationOutcome::CANCELLED,
        CallOriginationOutcome::DESTINATION_NOT_ALLOWED,
        CallOriginationOutcome::DESTINATION_BLOCKED,
        CallOriginationOutcome::OUTBOUND_ROUTE_MISCONFIGURED,
        CallOriginationOutcome::INTERNAL_ERROR,
    ];

    /**
     * The connect step refused the origin's answered call: connected to ended with the refusal as outcome.
     *
     * @throws InvalidArgumentException when the reason is not a connect refusal; nothing is written
     */
    public function refuseDestination(int $id, CallOriginationOutcome $reason): bool
    {
        if (! in_array($reason, self::CONNECT_REFUSAL_OUTCOMES, true)) {
            throw new InvalidArgumentException("{$reason->value} is not a connect refusal outcome");
        }

        return $this->guarded($id, [CallOriginationStatus::CONNECTED])->update([
            'status' => CallOriginationStatus::ENDED->value,
            'outcome' => $reason->value,
            'ended_at' => now(),
        ]) === 1;
    }

    /**
     * The call is over. A row that was already connected ends as answered whatever the
     * provider status said; the CASE reads the old status because MySQL assigns SET
     * columns left to right, so `outcome` stays before `status`.
     */
    public function end(int $id, CallOriginationOutcome $unansweredOutcome): bool
    {
        $outcome = new Expression(sprintf(
            "CASE WHEN status = '%s' THEN '%s' ELSE '%s' END",
            CallOriginationStatus::CONNECTED->value,
            CallOriginationOutcome::ANSWERED->value,
            $unansweredOutcome->value,
        ));

        return $this->guarded($id, [
            CallOriginationStatus::PLACING,
            CallOriginationStatus::ORIGIN_RINGING,
            CallOriginationStatus::CONNECTED,
        ])->update([
            // `outcome` must stay before `status`: MySQL assigns SET columns left to right, so the CASE reads the old status.
            'outcome' => $outcome,
            'status' => CallOriginationStatus::ENDED->value,
            'ended_at' => now(),
        ]) === 1;
    }

    /**
     * ADR-0003 decision 6 (token set once). A row with no stored token accepts a callback with no
     * token, and the first token a callback carries is stored. Once a token is stored, a missing,
     * empty or non-string token, or a different one, is a mismatch.
     */
    public function acceptsSessionToken(CallOrigination $call, #[\SensitiveParameter] mixed $token): bool
    {
        if ($token === null || $token === '') {
            return $call->session_token === null;
        }

        return is_string($token) && $this->claimSessionToken($call, $token);
    }

    private function claimSessionToken(CallOrigination $call, #[\SensitiveParameter] string $token): bool
    {
        $stored = $call->session_token;

        if ($stored === null) {
            $this->storeSessionToken($call->id, $token);
            // Read back and compare in PHP: the column collation ignores case and trailing spaces.
            $stored = $this->query($call->id)->value('session_token');
        }

        return is_string($stored) && hash_equals($stored, $token);
    }

    /** A failed write's QueryException message holds the token as a SQL binding (SR-12): log codes only and throw a message without it. */
    private function storeSessionToken(int $id, #[\SensitiveParameter] string $token): void
    {
        try {
            $this->query($id)->whereNull('session_token')->update(['session_token' => $token]);
        } catch (QueryException $e) {
            $this->logWriteFault('store session token', $id, $e);

            throw new RuntimeException('Storing the session reference failed for call origination '.$id);
        }
    }

    private function logWriteFault(string $operation, int $id, QueryException $e): void
    {
        Log::warning('Call origination session reference write failed', [
            'operation' => $operation,
            'call_origination_id' => $id,
            'exception' => $e::class,
            'sqlstate' => $e->getCode(),
            'driver_code' => $e->errorInfo[1] ?? null,
        ]);
    }

    /** @return array<string, mixed> */
    private function failedAttributes(CallOriginationOutcome $outcome): array
    {
        return [
            'status' => CallOriginationStatus::FAILED->value,
            'outcome' => $outcome->value,
            'ended_at' => now(),
        ];
    }

    /** @param  list<CallOriginationStatus>  $from */
    private function guarded(int $id, array $from): Builder
    {
        return $this->query($id)->whereIn('status', array_map(fn (CallOriginationStatus $s) => $s->value, $from));
    }

    private function query(int $id): Builder
    {
        return CallOrigination::withoutGlobalScope(OrganizationScope::class)->whereKey($id);
    }
}
