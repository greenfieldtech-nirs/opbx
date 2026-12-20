<?php

declare(strict_types=1);

namespace Tests\Unit\Services\VoiceRouting;

use App\Services\VoiceRouting\RingGroupSwitchCap;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** T-076: one call may switch between ring groups only a few times, counted per organization and call. */
class RingGroupSwitchCapTest extends TestCase
{
    public function test_the_first_five_switches_are_allowed_and_the_sixth_is_refused(): void
    {
        $cap = new RingGroupSwitchCap;
        $request = $this->requestForCall('cap-unit-a');

        $results = array_map(fn () => $cap->allows(1, $request), range(1, 6));

        $this->assertSame([true, true, true, true, true, false], $results);
    }

    public function test_two_calls_of_one_organization_count_apart(): void
    {
        $cap = new RingGroupSwitchCap;
        foreach (range(1, 6) as $ignored) {
            $cap->allows(1, $this->requestForCall('cap-unit-b1'));
        }

        $this->assertTrue($cap->allows(1, $this->requestForCall('cap-unit-b2')));
    }

    public function test_one_call_id_in_two_organizations_counts_apart(): void
    {
        $cap = new RingGroupSwitchCap;
        foreach (range(1, 6) as $ignored) {
            $cap->allows(1, $this->requestForCall('cap-unit-c'));
        }

        $this->assertTrue($cap->allows(2, $this->requestForCall('cap-unit-c')));
    }

    public function test_the_counter_is_forgotten_after_an_hour(): void
    {
        $cap = new RingGroupSwitchCap;
        foreach (range(1, 6) as $ignored) {
            $cap->allows(1, $this->requestForCall('cap-unit-d'));
        }

        $this->travel(3601)->seconds();

        $this->assertTrue($cap->allows(1, $this->requestForCall('cap-unit-d')));
    }

    public function test_a_request_without_a_call_id_is_refused_and_stores_nothing(): void
    {
        $cap = new RingGroupSwitchCap;

        $this->assertFalse($cap->allows(1, new Request));
        $this->assertFalse(Cache::has('ringgroup:switches:1:'));
    }

    public function test_the_call_sid_is_used_when_there_is_no_session(): void
    {
        $cap = new RingGroupSwitchCap;
        $request = new Request(['CallSid' => 'cap-unit-e']);

        $cap->allows(1, $request);

        $this->assertSame(1, Cache::get('ringgroup:switches:1:cap-unit-e'));
    }

    public function test_a_refusal_logs_one_warning_with_ids_only(): void
    {
        $cap = new RingGroupSwitchCap;
        $request = $this->requestForCall('cap-unit-f');
        foreach (range(1, 5) as $ignored) {
            $cap->allows(1, $request);
        }
        Log::spy();

        $refused = ! $cap->allows(1, $request);

        $this->assertTrue($refused);
        Log::shouldHaveReceived('warning')
            ->with('RingGroupSwitchCap: ring group switch cap reached, ending the call', ['organization_id' => 1, 'switches' => 6, 'max' => 5])
            ->once();
        Log::shouldNotHaveReceived('error');
    }

    private function requestForCall(string $callId): Request
    {
        return new Request(['Session' => $callId, 'CallSid' => $callId]);
    }
}
