<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\CallOriginationStatus;
use App\Jobs\PlaceCallOrigination;
use App\Models\CallOrigination;
use App\Services\CallOrigination\CallOriginationTransitions;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\Feature\CallOrigination\Support\FakesCloudonixOrigination;
use Tests\TestCase;

/**
 * A real MySQL fault on the session token write: a CHECK constraint rejects any token (the test user cannot create triggers under binary logging).
 * The failure must carry no token. Truncation, not a rollback: ALTER TABLE commits the open transaction.
 */
final class SessionTokenWriteFaultTest extends TestCase
{
    use DatabaseTruncation;
    use FakesCloudonixOrigination;

    private const FAULT = 'block_session_token_write';

    private const CONNECT_TOKEN = 'connect-session-token-2';

    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrigination();
        Log::listen(function (MessageLogged $event): void {
            $this->logged[] = $event;
        });
        $this->dropFault();
        DB::unprepared('ALTER TABLE call_originations ADD CONSTRAINT '.self::FAULT.' CHECK (session_token IS NULL)');
    }

    protected function tearDown(): void
    {
        $this->dropFault();
        parent::tearDown();
    }

    private function dropFault(): void
    {
        $present = DB::selectOne('SELECT 1 AS present FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND constraint_name = ?', [self::FAULT]);

        if ($present !== null) {
            DB::unprepared('ALTER TABLE call_originations DROP CHECK '.self::FAULT);
        }
    }

    private function assertTokenAbsent(string $token, string $where): void
    {
        $prefix = substr($token, 0, 15);
        $this->assertStringNotContainsString($token, $where);
        $this->assertStringNotContainsString($prefix, $where);
        foreach ($this->logged as $event) {
            // The voice middleware's own request log carries the inbound payload whatever the write does: not part of this fault.
            if (str_starts_with($event->message, 'Voice app request received')) {
                continue;
            }

            // The voice request's shared call-flow context adds `session_token` to every line of that request: also not part of this fault.
            $logged = $event->message.json_encode(array_diff_key($event->context, ['session_token' => true]));
            $this->assertStringNotContainsString($token, $logged);
            $this->assertStringNotContainsString($prefix, $logged);
        }
    }

    private function writeFaultWarnings(): array
    {
        return array_values(array_filter($this->logged, fn (MessageLogged $e) => str_starts_with($e->message, 'Call origination session reference write failed')));
    }

    public function test_a_failed_token_write_in_the_job_carries_no_token_and_leaves_the_row_without_one(): void
    {
        $this->fakeProviderAccepts();
        $key = $this->keyWith([['resource' => 'call-originations', 'level' => 'write']])[0];
        $call = CallOrigination::factory()->create([
            'organization_id' => $this->org->id, 'api_key_id' => $key->id, 'status' => CallOriginationStatus::QUEUED,
        ]);

        try {
            app()->call([new PlaceCallOrigination($call->id), 'handle']);
            $this->fail('The failed write must reach the queue as an exception.');
        } catch (RuntimeException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertTokenAbsent(self::PROVIDER_TOKEN, (string) $e);
        }

        $call->refresh();
        $this->assertNull($call->session_token);
        $this->assertSame(CallOriginationStatus::PLACING, $call->status);
        $warnings = $this->writeFaultWarnings();
        $this->assertCount(1, $warnings);
        $this->assertSame(QueryException::class, $warnings[0]->context['exception']);
        $this->assertSame('HY000', $warnings[0]->context['sqlstate']);
        $this->assertSame('accept origin', $warnings[0]->context['operation']);
        $this->assertSame($call->id, $warnings[0]->context['call_origination_id']);
    }

    public function test_a_row_left_placing_by_the_fault_is_connected_by_a_later_signed_callback_which_stores_the_token(): void
    {
        $this->fakeProviderAccepts();
        $key = $this->keyWith([['resource' => 'call-originations', 'level' => 'write']])[0];
        $call = CallOrigination::factory()->create([
            'organization_id' => $this->org->id, 'api_key_id' => $key->id, 'status' => CallOriginationStatus::QUEUED,
        ]);

        try {
            app()->call([new PlaceCallOrigination($call->id), 'handle']);
        } catch (RuntimeException) {
        }
        $this->dropFault();

        $this->postConnect($call, ['Session' => self::PROVIDER_TOKEN]);

        $call->refresh();
        $this->assertSame(CallOriginationStatus::CONNECTED, $call->status);
        $this->assertSame(self::PROVIDER_TOKEN, $call->session_token);
    }

    public function test_a_status_callback_on_the_row_left_placing_by_the_fault_ends_it(): void
    {
        $this->fakeProviderAccepts();
        $key = $this->keyWith([['resource' => 'call-originations', 'level' => 'write']])[0];
        $call = CallOrigination::factory()->create([
            'organization_id' => $this->org->id, 'api_key_id' => $key->id, 'status' => CallOriginationStatus::QUEUED,
        ]);

        try {
            app()->call([new PlaceCallOrigination($call->id), 'handle']);
        } catch (RuntimeException) {
        }
        $this->dropFault();

        $this->postStatus($call, ['status' => 'busy'])->assertNoContent();

        $this->assertSame(CallOriginationStatus::ENDED, $call->refresh()->status);
    }

    public function test_a_failed_token_write_in_the_callback_carries_no_token_in_the_response_or_logs(): void
    {
        $call = $this->placingCall();

        $response = $this->postConnect($call, ['Session' => self::CONNECT_TOKEN]);

        $this->assertTokenAbsent(self::CONNECT_TOKEN, (string) $response->getContent());
        $this->assertNull($call->refresh()->session_token);
        $this->assertCount(1, $this->writeFaultWarnings());
    }

    public function test_the_transition_throws_a_message_with_the_row_id_only(): void
    {
        $call = $this->placingCall();

        try {
            app(CallOriginationTransitions::class)->acceptsSessionToken($call, self::CONNECT_TOKEN);
            $this->fail('The failed write must throw.');
        } catch (RuntimeException $e) {
            $this->assertNull($e->getPrevious());
            $this->assertStringContainsString((string) $call->id, $e->getMessage());
            $this->assertTokenAbsent(self::CONNECT_TOKEN, (string) $e);
        }
    }
}
