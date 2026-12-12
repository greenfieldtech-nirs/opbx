<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationStatus;
use App\Models\CallOrigination;
use App\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;

/**
 * The state machine writes of ADR-0003 decision 6. Every write is one guarded conditional
 * UPDATE, so two concurrent callbacks cannot both win. Callers load the row under the
 * signed organization first; the id alone identifies the row here.
 */
final class CallOriginationTransitions
{
    /** The provider accepted the origin leg: placing to origin_ringing, unless a callback got there first. */
    public function markOriginRinging(int $id): bool
    {
        return $this->guarded($id, [CallOriginationStatus::PLACING])
            ->update(['status' => CallOriginationStatus::ORIGIN_RINGING->value]) === 1;
    }

    /** The provider refused the origin leg: placing to failed. Only `refused` sets failed (SR-09); an unknown answer leaves the row placing. */
    public function markFailed(int $id): bool
    {
        return $this->guarded($id, [CallOriginationStatus::PLACING])->update([
            'status' => CallOriginationStatus::FAILED->value,
            'outcome' => CallOriginationOutcome::FAILED->value,
            'ended_at' => now(),
        ]) === 1;
    }

    /** The origin answered. True for exactly one caller: the one whose update changed the row. */
    public function connect(int $id): bool
    {
        return $this->guarded($id, [CallOriginationStatus::PLACING, CallOriginationStatus::ORIGIN_RINGING])
            ->update(['status' => CallOriginationStatus::CONNECTED->value, 'answered_at' => now()]) === 1;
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
    public function acceptsSessionToken(CallOrigination $call, mixed $token): bool
    {
        if ($token === null || $token === '') {
            return $call->session_token === null;
        }

        return is_string($token) && $this->claimSessionToken($call, $token);
    }

    private function claimSessionToken(CallOrigination $call, string $token): bool
    {
        $stored = $call->session_token;

        if ($stored === null) {
            $this->query($call->id)->whereNull('session_token')->update(['session_token' => $token]);
            // Read back and compare in PHP: the column collation ignores case and trailing spaces.
            $stored = $this->query($call->id)->value('session_token');
        }

        return is_string($stored) && hash_equals($stored, $token);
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
