<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\ExtensionType;
use App\Enums\RingGroupFallbackAction;
use App\Enums\RingGroupStrategy;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use App\Services\VoiceRouting\RingGroupConferenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/** T-059b: a group whose fallback is itself, reached through the real signed fallback route, ends each webhook. */
class RingGroupFallbackRouteLoopTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id, 'domain_name' => 'fbr.example.com',
            'domain_requests_api_key' => 'fbr-key', 'webhook_base_url' => 'https://example.com',
        ]);
        $this->token = 'fbr-'.uniqid();
        Redis::del('rg:resolved:'.$this->token);
        $legs = 0;
        Http::fake(function (Request $request) use (&$legs) {
            if (! str_contains($request->url(), '/sessions/') && str_ends_with($request->url(), '/application')) {
                return Http::response(['token' => 'leg-tok-'.(++$legs)], 200);
            }

            return Http::response([], 200);
        });
    }

    /** The production path of a simultaneous group's timeout: the signed fallback route, no attempt number. */
    public function test_a_simultaneous_group_falling_back_to_itself_rings_its_members_again_and_the_request_ends(): void
    {
        $group = $this->selfFallbackGroup(RingGroupStrategy::SIMULTANEOUS, ringable: true);
        $logged = $this->captureLogs();

        $url = $this->signedFallbackUrl($group);
        $this->post($url, [
            'From' => '+15559876543', 'To' => '+12025550111', 'Direction' => 'inbound',
            'CallSid' => $this->token, 'Session' => $this->token, 'Domain' => 'fbr.example.com',
        ])->assertOk();

        $this->assertSame(['1002'], $this->offeredDestinations());
        $this->assertCount(1, $this->fallbackRuns($logged));
    }

    /** The production path of a sequential group's timeout: the ring-group callback with the used-up attempt number. */
    public function test_a_sequential_group_falling_back_to_itself_after_its_last_attempt_answers_hangup(): void
    {
        $group = $this->selfFallbackGroup(RingGroupStrategy::SEQUENTIAL, ringable: true);
        $logged = $this->captureLogs();

        $xml = $this->postJson(
            route('voice.ring-group-callback', ['ring_group_id' => $group->id, 'attempt_number' => 1], false),
            [
                'From' => '+15559876543', 'To' => '+12025550111', 'Direction' => 'inbound',
                'CallSid' => $this->token, 'Session' => $this->token, 'Domain' => 'fbr.example.com',
                'DialCallStatus' => 'no-answer',
            ],
            ['Authorization' => 'Bearer fbr-key', 'Accept' => 'application/xml'],
        )->assertOk()->getContent();

        $this->assertStringContainsString('<Hangup', $xml);
        $this->assertStringNotContainsString('<Number', $xml);
        $this->assertCount(1, $this->fallbackRuns($logged)); // the guarded second visit returns before the log line
    }

    public function test_a_group_falling_back_to_itself_with_no_member_to_ring_answers_hangup_on_the_signed_route(): void
    {
        $group = $this->selfFallbackGroup(RingGroupStrategy::SEQUENTIAL, ringable: false);

        $xml = $this->post($this->signedFallbackUrl($group))->assertOk()->getContent();

        $this->assertStringContainsString('<Hangup', $xml);
        $this->assertStringNotContainsString('<Number', $xml);
    }

    public function test_a_simultaneous_group_with_only_a_refused_forward_falling_back_to_itself_answers_hangup(): void
    {
        $group = $this->selfFallbackGroup(RingGroupStrategy::SIMULTANEOUS, ringable: false, forwardTo: '+12025550123');

        $xml = $this->post($this->signedFallbackUrl($group))->assertOk()->getContent();

        $this->assertStringContainsString('<Hangup', $xml);
        $this->assertStringNotContainsString('12025550123', $xml);
    }

    private function selfFallbackGroup(RingGroupStrategy $strategy, bool $ringable, ?string $forwardTo = null): RingGroup
    {
        $group = RingGroup::factory()->create([
            'organization_id' => $this->org->id, 'strategy' => $strategy, 'ring_turns' => 1,
            'fallback_action' => RingGroupFallbackAction::RING_GROUP,
        ]);
        $group->update(['fallback_ring_group_id' => $group->id]);
        $members = [];
        if ($ringable) {
            $members[] = $this->extension('1002', ExtensionType::USER);
        }
        if ($forwardTo !== null) {
            $members[] = $this->extension('2001', ExtensionType::FORWARD, ['forward_to' => $forwardTo]);
        }
        foreach ($members as $i => $member) {
            RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $member->id, 'priority' => $i + 1]);
        }

        return $group;
    }

    /** @param  array<string, mixed>  $config */
    private function extension(string $number, ExtensionType $type, array $config = []): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->org->id, 'type' => $type, 'status' => 'active',
            'extension_number' => $number, 'configuration' => $config,
        ]);
    }

    /** The signed URL the service hands the provider when nobody answered; the test posts to it as the provider would. */
    private function signedFallbackUrl(RingGroup $group): string
    {
        app(RingGroupConferenceService::class)->fallBack($group->id, $this->org->id, $this->token);

        foreach (Http::recorded() as [$request]) {
            if (str_ends_with($request->url(), "/sessions/{$this->token}/application")) {
                $url = str_replace('https://example.com', '', $request['url']);
                $this->assertStringContainsString('/voice/ring-group-fallback?sd=', $url);

                return $url;
            }
        }

        $this->fail('The caller was not switched to the signed fallback URL.');
    }

    /** @return list<string> destinations of the recorded member-offer requests */
    private function offeredDestinations(): array
    {
        $destinations = [];
        foreach (Http::recorded() as [$request]) {
            if (! str_contains($request->url(), '/sessions/') && str_ends_with($request->url(), '/application')) {
                $destinations[] = $request['destination'];
            }
        }

        return $destinations;
    }

    /** @return list<array{0: string, 1: string, 2: array<string, mixed>}> */
    private function fallbackRuns(\ArrayObject $logged): array
    {
        return array_values(array_filter($logged->getArrayCopy(), fn (array $l) => $l[1] === 'RingGroupRoutingStrategy: Executing fallback action'));
    }

    private function captureLogs(): \ArrayObject
    {
        $logged = new \ArrayObject;
        $spy = Log::spy();
        foreach (['debug', 'info', 'notice', 'warning', 'error'] as $level) {
            $spy->shouldReceive($level)->andReturnUsing(function (string $m, array $c = []) use ($logged, $level) {
                $logged[] = [$level, $m, $c];
            });
        }

        return $logged;
    }
}
