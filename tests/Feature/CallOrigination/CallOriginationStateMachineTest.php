<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationStatus;
use App\Models\CallOrigination;
use App\Models\Organization;
use App\Services\CallOrigination\CallOriginationTransitions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\CallOrigination\Support\BuildsOriginationCallbacks;
use Tests\TestCase;

class CallOriginationStateMachineTest extends TestCase
{
    use BuildsOriginationCallbacks;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = $this->createOrganizationWithExtensions();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_connecting_twice_serves_the_destination_dial_exactly_once(): void
    {
        $call = $this->placingCall();

        $first = $this->postConnect($call)->getContent();
        $second = $this->postConnect($call)->getContent();

        $this->assertStringContainsString('<Dial', $first);
        $this->assertStringContainsString('<Hangup', $second);
        $this->assertStringNotContainsString('<Dial', $second);
    }

    public function test_the_guarded_connect_update_succeeds_for_one_caller_only(): void
    {
        $call = $this->placingCall();
        $transitions = app(CallOriginationTransitions::class);

        $this->assertTrue($transitions->connect($call->id));
        $this->assertFalse($transitions->connect($call->id));
    }

    public function test_connect_on_a_terminal_row_hangs_up_and_changes_nothing(): void
    {
        foreach (['ended', 'failed'] as $state) {
            $call = $this->placingCall(null, $state);
            $before = $call->fresh()->toArray();

            $response = $this->postConnect($call);

            $this->assertStringContainsString('<Hangup', $response->getContent());
            $this->assertStringNotContainsString('<Dial', $response->getContent());
            $this->assertSame($before, $call->fresh()->toArray());
        }
    }

    public function test_a_late_api_write_after_an_early_ended_status_changes_nothing(): void
    {
        $call = $this->placingCall();

        $this->postStatus($call, ['status' => 'busy'])->assertNoContent();
        $apiWrote = app(CallOriginationTransitions::class)->markOriginRinging($call->id);

        $call->refresh();
        $this->assertFalse($apiWrote);
        $this->assertSame(CallOriginationStatus::ENDED, $call->status);
        $this->assertSame(CallOriginationOutcome::BUSY, $call->outcome);
    }

    public function test_a_status_after_ended_answers_204_and_changes_nothing(): void
    {
        $call = $this->placingCall(null, 'ended');
        $before = $call->fresh()->toArray();

        $this->postStatus($call, ['status' => 'busy', 'token' => $call->session_token])->assertNoContent();
        $this->postStatus($call, ['status' => 'ringing', 'token' => $call->session_token])->assertNoContent();

        $this->assertSame($before, $call->fresh()->toArray());
    }

    public function test_a_status_with_another_session_token_is_refused_and_logged(): void
    {
        Log::spy();
        $call = $this->placingCall(null, 'originRinging');

        $this->postStatus($call, ['status' => 'busy', 'token' => 'someone-else'])->assertForbidden();

        $this->assertSame(CallOriginationStatus::ORIGIN_RINGING, $call->fresh()->status);
        Log::shouldHaveReceived('warning')->atLeast()->once();
    }

    public function test_a_connect_with_another_session_token_is_refused_and_does_not_connect(): void
    {
        $call = $this->placingCall(null, 'originRinging');

        $response = $this->postConnect($call, ['Session' => 'someone-else']);

        $response->assertOk();
        $this->assertStringContainsString('<Hangup', $response->getContent());
        $this->assertStringNotContainsString('<Dial', $response->getContent());
        $this->assertSame(CallOriginationStatus::ORIGIN_RINGING, $call->fresh()->status);
    }

    public function test_a_connect_reads_the_session_token_only_from_session_not_from_token(): void
    {
        $call = $this->placingCall(null, 'originRinging');

        // `token` is the status callback's field; at connect it must not stand in for a missing or different Session.
        foreach ([['token' => $call->session_token], ['token' => $call->session_token, 'Session' => 'someone-else']] as $body) {
            $response = $this->postConnect($call, $body);

            $response->assertOk();
            $this->assertStringContainsString('unavailable', strtolower($response->getContent()));
            $this->assertStringNotContainsString('<Dial', $response->getContent());
            $this->assertSame(CallOriginationStatus::ORIGIN_RINGING, $call->fresh()->status);
            $this->assertNull($call->fresh()->answered_at);
        }
    }

    /** @return array<string, array{mixed}> */
    public static function unusableTokens(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'array' => [['tok']],
            'number' => [12345],
        ];
    }

    #[DataProvider('unusableTokens')]
    public function test_a_row_with_a_stored_token_refuses_a_callback_without_a_usable_token(mixed $token): void
    {
        Log::spy();
        $statusRow = $this->placingCall(null, 'originRinging');
        $connectRow = $this->placingCall(null, 'originRinging');

        $this->postStatus($statusRow, ['status' => 'busy'] + ($token === null ? [] : ['token' => $token]))->assertForbidden();
        $connect = $this->postConnect($connectRow, $token === null ? [] : ['Session' => $token]);

        $this->assertStringNotContainsString('<Dial', $connect->getContent());
        $this->assertSame(CallOriginationStatus::ORIGIN_RINGING, $statusRow->fresh()->status);
        $this->assertSame(CallOriginationStatus::ORIGIN_RINGING, $connectRow->fresh()->status);
        $this->assertSame($statusRow->session_token, $statusRow->fresh()->session_token);
        Log::shouldHaveReceived('warning')->atLeast()->times(2);
    }

    public function test_a_tokenless_row_accepts_a_callback_that_carries_no_token(): void
    {
        $call = $this->placingCall();

        $this->postStatus($call, ['status' => 'ringing'])->assertNoContent();

        $call->refresh();
        $this->assertSame(CallOriginationStatus::ORIGIN_RINGING, $call->status);
        $this->assertNull($call->session_token);
    }

    public function test_the_first_status_callback_stores_the_token_on_a_tokenless_row_and_a_later_other_token_is_refused(): void
    {
        $call = $this->placingCall();

        $this->postStatus($call, ['status' => 'ringing', 'token' => 'tok-1'])->assertNoContent();
        $this->postStatus($call, ['status' => 'busy', 'token' => 'tok-2'])->assertForbidden();

        $call->refresh();
        $this->assertSame('tok-1', $call->session_token);
        $this->assertSame(CallOriginationStatus::ORIGIN_RINGING, $call->status);
    }

    public function test_the_connect_callback_stores_the_token_from_its_request_on_a_tokenless_row(): void
    {
        $call = $this->placingCall();

        $this->postConnect($call, ['Session' => 'tok-1']);

        $call->refresh();
        $this->assertSame('tok-1', $call->session_token);
        $this->assertSame(CallOriginationStatus::CONNECTED, $call->status);
    }

    public function test_a_failed_provider_status_ends_the_row_with_outcome_failed_and_never_sets_the_failed_status(): void
    {
        $call = $this->placingCall();

        $this->postStatus($call, ['status' => 'failed'])->assertNoContent();

        $call->refresh();
        $this->assertSame(CallOriginationStatus::ENDED, $call->status);
        $this->assertSame(CallOriginationOutcome::FAILED, $call->outcome);
    }

    /**
     * Provider status values come from CloudonixWebhookController::sessionUpdate's allowed list
     * ('busy', 'cancel'/'cancelled'/'canceled', 'failed', 'congestion') and from
     * ExtensionPresenceTracker::TERMINAL_STATUSES ('completed').
     *
     * @return array<string, array{string, string, CallOriginationOutcome}>
     */
    public static function endingStatuses(): array
    {
        return [
            'cancel while ringing is no answer' => ['originRinging', 'cancel', CallOriginationOutcome::NO_ANSWER],
            'cancelled while ringing is no answer' => ['originRinging', 'cancelled', CallOriginationOutcome::NO_ANSWER],
            'canceled while placing is no answer' => ['placing', 'canceled', CallOriginationOutcome::NO_ANSWER],
            'noanswer while ringing is no answer' => ['originRinging', 'noanswer', CallOriginationOutcome::NO_ANSWER],
            'busy is busy' => ['originRinging', 'busy', CallOriginationOutcome::BUSY],
            'completed after connect is answered' => ['connected', 'completed', CallOriginationOutcome::ANSWERED],
            'completed before connect is no answer' => ['originRinging', 'completed', CallOriginationOutcome::NO_ANSWER],
            'congestion is failed' => ['originRinging', 'congestion', CallOriginationOutcome::FAILED],
            'congested is failed' => ['originRinging', 'congested', CallOriginationOutcome::FAILED],
            'fail is failed' => ['originRinging', 'fail', CallOriginationOutcome::FAILED],
            'error is failed' => ['placing', 'error', CallOriginationOutcome::FAILED],
            'a deleted session before connect is no answer' => ['originRinging', 'connected', CallOriginationOutcome::NO_ANSWER, 'deleted'],
            'a deleted session after connect is answered' => ['connected', 'connected', CallOriginationOutcome::ANSWERED, 'deleted'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function ringingStatuses(): array
    {
        return ['ringing' => ['ringing'], 'ring' => ['ring'], 'progress' => ['progress']];
    }

    #[DataProvider('ringingStatuses')]
    public function test_each_ringing_status_moves_a_placing_row_to_origin_ringing(string $providerStatus): void
    {
        $call = $this->placingCall();

        $this->postStatus($call, ['status' => $providerStatus])->assertNoContent();

        $this->assertSame(CallOriginationStatus::ORIGIN_RINGING, $call->fresh()->status);
    }

    public function test_a_race_lost_token_claim_that_differs_only_in_case_is_refused(): void
    {
        $call = $this->placingCall();
        $staleCopy = $call->replicate();
        $staleCopy->id = $call->id;
        $call->forceFill(['session_token' => 'AbC'])->save();
        $transitions = app(CallOriginationTransitions::class);

        $this->assertFalse($transitions->acceptsSessionToken($staleCopy, 'abc'));
        $this->assertFalse($transitions->acceptsSessionToken($staleCopy, 'AbC '));
        $this->assertTrue($transitions->acceptsSessionToken($staleCopy, 'AbC'));
        $this->assertSame('AbC', $call->fresh()->session_token);
    }

    public function test_a_race_lost_token_claim_is_compared_exactly_not_as_a_number(): void
    {
        $call = $this->placingCall();
        $staleCopy = $call->replicate();
        $staleCopy->id = $call->id;
        $call->forceFill(['session_token' => '0e1'])->save();

        // "0e1" == "0e2" is true in PHP (both read as the number 0), so only an exact compare refuses it.
        $this->assertFalse(app(CallOriginationTransitions::class)->acceptsSessionToken($staleCopy, '0e2'));
        $this->assertSame('0e1', $call->fresh()->session_token);
    }

    #[DataProvider('endingStatuses')]
    public function test_a_terminal_provider_status_ends_the_row_with_its_outcome(string $state, string $providerStatus, CallOriginationOutcome $expected, ?string $action = null): void
    {
        $call = $this->placingCall(null, $state);

        $this->postStatus($call, ['status' => strtoupper($providerStatus), 'action' => $action, 'token' => $call->session_token])->assertNoContent();

        $call->refresh();
        $this->assertSame(CallOriginationStatus::ENDED, $call->status);
        $this->assertSame($expected, $call->outcome);
        $this->assertNotNull($call->ended_at);
    }

    /** Cloudonix puts the failure of one dialed phone (a ring group member) on the whole session, and the call goes on. */
    public function test_a_failed_phone_after_the_answer_does_not_end_the_call_but_the_deletion_does(): void
    {
        $call = $this->placingCall(null, 'connected');

        foreach (['congestion', 'error', 'busy', 'cancel'] as $status) {
            $this->postStatus($call, ['status' => $status, 'action' => 'updated', 'token' => $call->session_token])->assertNoContent();
            $this->assertSame(CallOriginationStatus::CONNECTED, $call->fresh()->status, $status);
        }

        $this->postStatus($call, ['status' => 'congestion', 'action' => 'deleted', 'token' => $call->session_token])->assertNoContent();
        $this->assertSame(CallOriginationStatus::ENDED, $call->fresh()->status);
        $this->assertSame(CallOriginationOutcome::ANSWERED, $call->fresh()->outcome);
    }

    public function test_a_ringing_status_moves_a_placing_row_forward_but_never_backwards(): void
    {
        $placing = $this->placingCall();
        $connected = $this->placingCall(null, 'connected');

        $this->postStatus($placing, ['status' => 'ringing'])->assertNoContent();
        $this->postStatus($connected, ['status' => 'ringing', 'token' => $connected->session_token])->assertNoContent();

        $this->assertSame(CallOriginationStatus::ORIGIN_RINGING, $placing->fresh()->status);
        $this->assertSame(CallOriginationStatus::CONNECTED, $connected->fresh()->status);
    }

    /** @return array<string, array{string}> */
    public static function nowValues(): array
    {
        return ['whole second' => ['2026-12-14 12:00:30'], 'fractional second' => ['2026-12-14 12:00:30.700']];
    }

    #[DataProvider('nowValues')]
    public function test_a_row_created_exactly_at_the_cutoff_is_claimed_and_not_expired(string $now): void
    {
        $cutoff = $this->freezeAndCutoff($now);
        $call = $this->queuedCallAt($cutoff);

        $this->assertSame(0, app(CallOriginationTransitions::class)->expireOlderThan($cutoff));
        $this->assertTrue(app(CallOriginationTransitions::class)->claim($call->id, $cutoff));
        $this->assertSame(CallOriginationStatus::PLACING, $call->fresh()->status);
    }

    #[DataProvider('nowValues')]
    public function test_a_row_one_second_older_than_the_cutoff_is_expired_and_not_claimed(string $now): void
    {
        $cutoff = $this->freezeAndCutoff($now);
        $call = $this->queuedCallAt($cutoff->copy()->subSecond());

        $this->assertFalse(app(CallOriginationTransitions::class)->claim($call->id, $cutoff));
        $this->assertSame(1, app(CallOriginationTransitions::class)->expireOlderThan($cutoff));
        $this->assertSame(CallOriginationStatus::FAILED, $call->fresh()->status);
        $this->assertSame(CallOriginationOutcome::EXPIRED, $call->fresh()->outcome);
        $this->assertNotNull($call->fresh()->ended_at);
        $this->assertFalse(app(CallOriginationTransitions::class)->claim($call->id, $cutoff));
    }

    public function test_a_claimed_row_is_not_swept_and_a_swept_row_is_not_claimed(): void
    {
        $cutoff = $this->freezeAndCutoff('2026-12-14 12:00:30');
        $transitions = app(CallOriginationTransitions::class);
        $claimed = $this->queuedCallAt($cutoff);
        $swept = $this->queuedCallAt($cutoff->copy()->subSecond());

        $this->assertTrue($transitions->claim($claimed->id, $cutoff));
        $this->assertSame(1, $transitions->expireOlderThan($cutoff));
        $this->assertFalse($transitions->claim($swept->id, $cutoff));
        $this->assertSame(CallOriginationStatus::PLACING, $claimed->fresh()->status);
    }

    public function test_the_sweep_expires_stale_queued_rows_of_every_organization_and_nothing_else(): void
    {
        $cutoff = $this->freezeAndCutoff('2026-12-14 12:00:30');
        $other = Organization::factory()->create();
        $stale = $cutoff->copy()->subMinute();
        $queuedHere = $this->queuedCallAt($stale);
        $queuedThere = $this->queuedCallAt($stale, $other);
        $placing = $this->placingCall();
        $placing->forceFill(['created_at' => $stale])->saveQuietly();

        $this->assertSame(2, app(CallOriginationTransitions::class)->expireOlderThan($cutoff));
        $this->assertSame(CallOriginationStatus::FAILED, $queuedHere->fresh()->status);
        $this->assertSame(CallOriginationStatus::FAILED, $queuedThere->fresh()->status);
        $this->assertSame(CallOriginationStatus::PLACING, $placing->fresh()->status);
    }

    public function test_expire_fails_a_queued_row_and_changes_nothing_on_any_other_status(): void
    {
        $transitions = app(CallOriginationTransitions::class);
        $queued = $this->queuedCallAt(now());

        $this->assertTrue($transitions->expire($queued->id));
        $this->assertSame(CallOriginationOutcome::EXPIRED, $queued->fresh()->outcome);

        foreach (['placing', 'originRinging', 'connected', 'ended', 'failed'] as $state) {
            $call = $this->placingCall(null, $state);
            $before = $call->fresh()->toArray();

            $this->assertFalse($transitions->expire($call->id), $state);
            $this->assertSame($before, $call->fresh()->toArray(), $state);
        }
    }

    public function test_claim_changes_nothing_on_a_row_that_is_not_queued(): void
    {
        $transitions = app(CallOriginationTransitions::class);

        foreach (['placing', 'originRinging', 'connected', 'ended', 'failed'] as $state) {
            $call = $this->placingCall(null, $state);
            $before = $call->fresh()->toArray();

            $this->assertFalse($transitions->claim($call->id, now()->subDay()), $state);
            $this->assertSame($before, $call->fresh()->toArray(), $state);
        }
    }

    public function test_fail_moves_a_placing_row_to_failed_with_the_given_outcome(): void
    {
        $call = $this->placingCall();

        $this->assertTrue(app(CallOriginationTransitions::class)->fail($call->id, CallOriginationOutcome::DESTINATION_BLOCKED));

        $call->refresh();
        $this->assertSame(CallOriginationStatus::FAILED, $call->status);
        $this->assertSame(CallOriginationOutcome::DESTINATION_BLOCKED, $call->outcome);
        $this->assertNotNull($call->ended_at);
    }

    /** @return array<string, array{CallOriginationOutcome, bool}> */
    public static function failOutcomes(): array
    {
        $allowed = [
            CallOriginationOutcome::PROVIDER_ERROR, CallOriginationOutcome::INTERNAL_ERROR, CallOriginationOutcome::CANCELLED,
            CallOriginationOutcome::DESTINATION_NOT_ALLOWED, CallOriginationOutcome::DESTINATION_BLOCKED,
            CallOriginationOutcome::OUTBOUND_ROUTE_MISCONFIGURED, CallOriginationOutcome::ORIGIN_NOT_ALLOWED,
            CallOriginationOutcome::ORIGIN_BLOCKED,
        ];

        return array_combine(
            array_map(fn ($o) => $o->value, CallOriginationOutcome::cases()),
            array_map(fn ($o) => [$o, in_array($o, $allowed, true)], CallOriginationOutcome::cases()),
        );
    }

    #[DataProvider('failOutcomes')]
    public function test_fail_accepts_only_failure_outcomes(CallOriginationOutcome $outcome, bool $allowed): void
    {
        $call = $this->placingCall();
        $before = $call->fresh()->toArray();
        $thrown = false;
        $result = false;

        try {
            $result = app(CallOriginationTransitions::class)->fail($call->id, $outcome);
        } catch (InvalidArgumentException) {
            $thrown = true;
        }

        $this->assertSame(! $allowed, $thrown);
        $this->assertSame($allowed, $result);
        if ($allowed) {
            $this->assertSame(CallOriginationStatus::FAILED, $call->fresh()->status);
            $this->assertSame($outcome, $call->fresh()->outcome);
        } else {
            $this->assertSame($before, $call->fresh()->toArray());
        }
    }

    public function test_fail_changes_nothing_on_a_row_that_is_not_placing(): void
    {
        $transitions = app(CallOriginationTransitions::class);
        $queued = $this->queuedCallAt(now());

        foreach ([$queued, ...array_map(fn ($s) => $this->placingCall(null, $s), ['originRinging', 'connected', 'ended', 'failed'])] as $call) {
            $before = $call->fresh()->toArray();

            $this->assertFalse($transitions->fail($call->id, CallOriginationOutcome::PROVIDER_ERROR));
            $this->assertSame($before, $call->fresh()->toArray());
        }
    }

    private function freezeAndCutoff(string $now): Carbon
    {
        Carbon::setTestNow(Carbon::parse($now));

        return now()->subSeconds(30);
    }

    private function queuedCallAt(Carbon $createdAt, ?Organization $org = null): CallOrigination
    {
        return CallOrigination::factory()->create([
            'organization_id' => ($org ?? $this->org)->id,
            'status' => CallOriginationStatus::QUEUED,
            'created_at' => $createdAt,
        ]);
    }
}
