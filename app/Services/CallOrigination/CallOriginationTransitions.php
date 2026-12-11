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
            'outcome' => $outcome,
            'status' => CallOriginationStatus::ENDED->value,
            'ended_at' => now(),
        ]) === 1;
    }

    /**
     * The session token is set once, by the first callback (or the API answer) that carries it.
     *
     * @return bool true when the row's token now equals $token
     */
    public function claimSessionToken(CallOrigination $call, string $token): bool
    {
        if ($call->session_token !== null) {
            return hash_equals($call->session_token, $token);
        }

        $claimed = $this->query($call->id)->whereNull('session_token')->update(['session_token' => $token]) === 1;

        return $claimed || $this->query($call->id)->where('session_token', $token)->exists();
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
