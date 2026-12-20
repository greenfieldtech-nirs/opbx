<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\CallOriginationPartyType;
use App\Enums\ExtensionType;
use App\Enums\QueueCallDisposition;
use App\Enums\UserRole;
use App\Models\CallOrigination;
use App\Models\CallQueue;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\QueueCall;
use App\Models\SessionUpdate;
use App\Models\User;
use App\Scopes\OrganizationScope;
use App\Services\CallOrigination\OriginationCategoryResolver;
use App\Services\CallQueue\QueueCallLifecycleService;
use App\Services\ConferenceLegLinks;
use App\Services\VoiceRouting\AttendedTransferService;
use App\Services\VoiceRouting\CallTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Web Phone attended transfer: the target's call is forked first and waits; then the caller is moved
 * as a blind transfer would move it, and both join a two-party room.
 */
final class WebPhoneAttendedTransferTest extends TestCase
{
    use RefreshDatabase;

    private const CALL_ID_CALLER = 'caller-leg@pbx.test';

    private const CALL_ID_WEBPHONE = 'webphone-leg@pbx.test';

    private const CALL_ID_CONSULT = 'consult-leg@pbx.test';

    private Organization $org;

    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (array_merge(Redis::keys('*call:leg:*'), Redis::keys('*xfer:*')) as $key) {
            Redis::del(str_replace(config('database.redis.options.prefix', ''), '', $key));
        }

        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id,
            'domain_name' => 'transfer.example.com',
            'domain_requests_api_key' => 'transfer-key',
            'webhook_base_url' => 'https://opbx.example.com',
            'call_recording_mode' => 'inbound',
        ]);

        $this->agent = User::factory()->create(['organization_id' => $this->org->id, 'role' => UserRole::PBX_USER]);
        $this->extension('1006', $this->agent, '5006');
        $this->extension('1007', User::factory()->create(['organization_id' => $this->org->id, 'name' => 'Bob Target']), '5007');

        // A target that never fetches its consult URL is given up on quickly here.
        $this->app->bind(AttendedTransferService::class, fn ($app) => new AttendedTransferService(
            $app->make(CallTransferService::class), $app->make(QueueCallLifecycleService::class), $app->make(OriginationCategoryResolver::class), 0.3,
        ));
    }

    private function extension(string $number, ?User $user, string $subscriberId): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->org->id, 'user_id' => $user?->id, 'type' => ExtensionType::USER,
            'status' => 'active', 'extension_number' => $number, 'cloudonix_subscriber_id' => $subscriberId,
        ]);
    }

    private function row(array $attributes): SessionUpdate
    {
        return OrganizationScope::bypass(fn () => SessionUpdate::factory()->create($attributes + [
            'organization_id' => $this->org->id,
            'session_token' => 'sess-tok',
            'subscriber_id' => null,
            'status' => 'answer',
            'action' => 'updated',
        ]));
    }

    /** An inbound call that rang the Web Phone (extension 1006) inside the caller's session. */
    private function inboundCall(): void
    {
        $this->row(['direction' => 'incoming', 'caller_id' => '+15551230000', 'destination' => '+12025550101', 'call_ids' => [self::CALL_ID_CALLER]]);
        $this->row(['direction' => 'internal', 'caller_id' => '+15551230000', 'destination' => '+1006', 'call_ids' => [self::CALL_ID_CALLER, self::CALL_ID_WEBPHONE]]);
    }

    /** The consult call the Web Phone placed to the target. */
    private function consultCall(string $destination = '+1007'): void
    {
        $this->row(['session_token' => 'consult-tok', 'direction' => 'outgoing', 'subscriber_id' => '5006', 'caller_id' => '+1006',
            'destination' => $destination, 'call_ids' => [self::CALL_ID_CONSULT]]);
    }

    /**
     * Cloudonix answers with the given statuses (then 200). After its fork, the target fetches its
     * consult URL unless $targetFetches is false.
     */
    private function fakeCloudonix(int ...$statuses): void
    {
        $this->fakeCloudonixWhere(true, ...$statuses);
    }

    private function fakeCloudonixWhere(bool $targetFetches, int ...$statuses): void
    {
        $statuses = $statuses ?: [200, 200];
        Http::fake(function (HttpRequest $request) use (&$statuses, $targetFetches) {
            $status = array_shift($statuses) ?? 200;
            $consultUrl = (string) ($request['callee']['url'] ?? '');
            if ($status === 200 && $targetFetches && str_contains($consultUrl, '/attended-transfer-consult?')) {
                parse_str((string) parse_url($consultUrl, PHP_URL_QUERY), $query);
                $transfers = app(AttendedTransferService::class);
                $transfers->consultStatus((string) $transfers->verifiedContext($query['sd'], $query['sig'])['transfer'], 1);
            }

            return Http::response([], $status);
        });
    }

    private function complete(string $callId = self::CALL_ID_WEBPHONE, string $consultCallId = self::CALL_ID_CONSULT)
    {
        Sanctum::actingAs($this->agent);

        return $this->postJson('/api/v1/webphone/transfer/attended', ['call_id' => $callId, 'consult_call_id' => $consultCallId]);
    }

    /** @return array<int, HttpRequest> */
    private function cloudonixRequests(): array
    {
        return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/calls/'))->map(fn ($pair) => $pair[0])->all();
    }

    /** Path and query of a signed URL Cloudonix was given, to fetch it as Cloudonix would. */
    private function path(string $url): string
    {
        return substr($url, strlen('https://opbx.example.com'));
    }

    public function test_the_target_is_forked_first_then_the_inbound_caller_is_switched(): void
    {
        $this->fakeCloudonix();
        $this->inboundCall();
        $this->consultCall();

        $this->complete()->assertOk()->assertJsonPath('data.transferred', true);

        $requests = $this->cloudonixRequests();
        $this->assertCount(2, $requests);
        // The target: the Web Phone's leg (`caller`) hangs up, the target (`callee`) waits.
        $this->assertStringEndsWith('/sessions/consult-tok/fork', $requests[0]->url());
        $this->assertStringContainsString('<Hangup', $requests[0]['caller']['cxml']);
        $this->assertStringContainsString('/callbacks/voice/attended-transfer-consult?', $requests[0]['callee']['url']);
        // Then the caller, switched as a blind transfer would switch it.
        $this->assertStringEndsWith('/sessions/sess-tok/application', $requests[1]->url());
        $this->assertStringStartsWith('https://opbx.example.com/api/callbacks/voice/attended-transfer-caller?', $requests[1]['url']);
    }

    public function test_a_click_to_call_caller_is_forked_like_a_blind_transfer(): void
    {
        $this->row(['direction' => 'application', 'action' => 'created', 'status' => 'new', 'caller_id' => '+5567',
            'destination' => '+1006', 'call_ids' => []]);
        $this->row(['direction' => 'incoming', 'status' => 'connected', 'subscriber_id' => '5006', 'caller_id' => '+5567',
            'destination' => '+1006', 'call_ids' => ['app-leg', self::CALL_ID_WEBPHONE, 'customer-leg@pbx.test']]);
        $this->consultCall();
        $this->fakeCloudonix();

        $this->complete()->assertOk();

        $requests = $this->cloudonixRequests();
        $this->assertCount(2, $requests);
        $this->assertStringEndsWith('/sessions/sess-tok/fork', $requests[1]->url());
        $this->assertStringContainsString('<Hangup', $requests[1]['caller']['cxml']);
        $this->assertStringContainsString('/callbacks/voice/attended-transfer-caller?', $requests[1]['callee']['url']);
    }

    public function test_a_call_the_web_phone_placed_is_forked_sending_the_callee_on(): void
    {
        $this->row(['direction' => 'outgoing', 'subscriber_id' => '5006', 'caller_id' => '+1006', 'destination' => '+12025550199', 'call_ids' => [self::CALL_ID_WEBPHONE]]);
        $this->consultCall();
        $this->fakeCloudonix();

        $this->complete()->assertOk();

        $requests = $this->cloudonixRequests();
        $this->assertStringEndsWith('/sessions/sess-tok/fork', $requests[1]->url());
        $this->assertStringContainsString('<Hangup', $requests[1]['caller']['cxml']);
        $this->assertStringContainsString('/callbacks/voice/attended-transfer-caller?', $requests[1]['callee']['url']);
    }

    public function test_a_conference_bridged_caller_is_switched_out_of_its_room(): void
    {
        $this->row(['session_token' => 'agent-leg-tok', 'direction' => 'application', 'caller_id' => '+15551230000', 'destination' => '1006', 'call_ids' => [self::CALL_ID_WEBPHONE]]);
        app(ConferenceLegLinks::class)->link(['agent-leg-tok'], 'customer-tok');
        $this->consultCall();
        $this->fakeCloudonix();

        $this->complete()->assertOk();

        $this->assertStringEndsWith('/sessions/customer-tok/application', $this->cloudonixRequests()[1]->url());
    }

    /** An API-originated call: M1 starts at an extension, M3 at an outside number. */
    private function originated(CallOriginationPartyType $origin, string $token): void
    {
        $row = CallOrigination::factory()->create(['organization_id' => $this->org->id, 'origin_type' => $origin]);
        $row->forceFill(['session_token' => $token])->save();
    }

    /** The recording category signed into the URL the caller is moved to (the last Cloudonix request). */
    private function signedCategory(): string
    {
        $request = Arr::last($this->cloudonixRequests());
        $url = (string) ($request['url'] ?? $request['callee']['url']);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return (string) app(AttendedTransferService::class)->verifiedContext($query['sd'], $query['sig'])['category'];
    }

    /** A conference-bridged caller: the Web Phone's leg is linked to the caller's session. */
    private function conferenceCall(): void
    {
        $this->row(['session_token' => 'agent-leg-tok', 'direction' => 'application', 'caller_id' => '+15551230000', 'destination' => '1006', 'call_ids' => [self::CALL_ID_WEBPHONE]]);
        app(ConferenceLegLinks::class)->link(['agent-leg-tok'], 'customer-tok');
    }

    public function test_an_outside_origin_call_is_recorded_as_outbound_in_the_default_mode(): void
    {
        $this->originated(CallOriginationPartyType::EXTERNAL, 'sess-tok');
        $this->inboundCall();
        $this->consultCall();
        $this->fakeCloudonix();

        $this->complete()->assertOk();

        $this->assertSame('outbound', $this->signedCategory());
    }

    public function test_an_extension_origin_call_is_recorded_as_internal_in_the_default_mode(): void
    {
        $this->originated(CallOriginationPartyType::EXTENSION, 'sess-tok');
        $this->inboundCall();
        $this->consultCall();
        $this->fakeCloudonix();

        $this->complete()->assertOk();

        $this->assertSame('internal', $this->signedCategory());
    }

    public function test_an_outside_origin_call_is_recorded_as_outbound_in_the_conference_mode(): void
    {
        $this->originated(CallOriginationPartyType::EXTERNAL, 'customer-tok');
        $this->conferenceCall();
        $this->consultCall();
        $this->fakeCloudonix();

        $this->complete()->assertOk();

        $this->assertSame('outbound', $this->signedCategory());
    }

    public function test_an_extension_origin_call_is_recorded_as_internal_in_the_conference_mode(): void
    {
        $this->originated(CallOriginationPartyType::EXTENSION, 'customer-tok');
        $this->conferenceCall();
        $this->consultCall();
        $this->fakeCloudonix();

        $this->complete()->assertOk();

        $this->assertSame('internal', $this->signedCategory());
    }

    public function test_an_ordinary_call_keeps_its_category(): void
    {
        $this->inboundCall();
        $this->consultCall();
        $this->fakeCloudonix();

        $this->complete()->assertOk();

        $this->assertSame('inbound', $this->signedCategory());
    }

    public function test_an_ordinary_conference_call_keeps_its_category(): void
    {
        $this->conferenceCall();
        $this->consultCall();
        $this->fakeCloudonix();

        $this->complete()->assertOk();

        $this->assertSame('inbound', $this->signedCategory());
    }

    public function test_a_consult_call_the_extension_did_not_place_is_not_found(): void
    {
        $this->fakeCloudonix();
        $this->inboundCall();
        // A second inbound call to the extension: not a call the Web Phone placed, so not forkable as a target.
        $this->row(['session_token' => 'other-tok', 'direction' => 'internal', 'caller_id' => '+15550000000', 'destination' => '+1006', 'call_ids' => ['other-caller@pbx.test', self::CALL_ID_CONSULT]]);

        $this->complete()->assertNotFound();
        $this->assertSame([], $this->cloudonixRequests());
    }

    public function test_an_unknown_call_is_not_found(): void
    {
        $this->fakeCloudonix();
        $this->consultCall();

        $this->complete()->assertNotFound();
        $this->assertSame([], $this->cloudonixRequests());
    }

    public function test_the_two_calls_must_differ(): void
    {
        $this->fakeCloudonix();
        $this->inboundCall();

        $this->complete(self::CALL_ID_WEBPHONE, self::CALL_ID_WEBPHONE)->assertStatus(422)->assertJsonValidationErrors('consult_call_id');
        $this->assertSame([], $this->cloudonixRequests());
    }

    public function test_when_the_target_cannot_be_moved_nothing_changes(): void
    {
        $this->fakeCloudonix(500);
        $this->inboundCall();
        $this->consultCall();
        $queueCall = $this->answeredQueueCall();

        $this->complete()->assertStatus(502)->assertJsonPath('message', 'The transfer failed. Both calls are still connected.');

        $this->assertCount(1, $this->cloudonixRequests());
        $this->assertNull($queueCall->fresh()->disposition);
    }

    public function test_the_caller_is_not_moved_when_the_target_never_fetches_its_consult_url(): void
    {
        $this->fakeCloudonixWhere(false);
        $this->inboundCall();
        $this->consultCall();
        $queueCall = $this->answeredQueueCall();

        $this->complete()->assertStatus(502)->assertJsonPath('message', 'The transfer failed. 1007 was disconnected; the caller is still on the line.');

        // Only the target's fork: the caller stays with the user, not alone in a room.
        $requests = $this->cloudonixRequests();
        $this->assertCount(1, $requests);
        $this->assertStringEndsWith('/sessions/consult-tok/fork', $requests[0]->url());
        $this->assertNull($queueCall->fresh()->disposition);

        // A late fetch by the target is told the transfer could not be completed.
        $late = $this->post($this->path($requests[0]['callee']['url']))->assertOk()->getContent();
        $this->assertStringContainsString('<Say', $late);
        $this->assertStringNotContainsString('<Conference', $late);
    }

    public function test_when_the_caller_cannot_be_moved_the_waiting_target_is_released(): void
    {
        $this->fakeCloudonix(200, 500);
        $this->inboundCall();
        $this->consultCall();
        $queueCall = $this->answeredQueueCall();

        $this->complete()->assertStatus(502)->assertJsonPath('message', 'The transfer failed. 1007 was disconnected; the caller is still on the line.');

        $requests = $this->cloudonixRequests();
        $this->assertCount(2, $requests);
        $this->assertNull($queueCall->fresh()->disposition);

        // The target's next poll says so and hangs up.
        $response = $this->post($this->path($requests[0]['callee']['url']));
        $response->assertOk();
        $this->assertStringContainsString('<Say', $response->getContent());
        $this->assertStringContainsString('<Hangup', $response->getContent());
        $this->assertStringNotContainsString('<Conference', $response->getContent());
    }

    public function test_completing_a_queue_call_closes_it_as_transferred_to_the_target(): void
    {
        $this->fakeCloudonix();
        $this->inboundCall();
        $this->consultCall();
        $queueCall = $this->answeredQueueCall();

        $this->complete()->assertOk();

        $queueCall = $queueCall->fresh();
        $this->assertSame(QueueCallDisposition::ANSWERED, $queueCall->disposition);
        $this->assertSame('1007', $queueCall->transferred_to);
        $this->assertSame($this->agent->id, $queueCall->agent_user_id);
    }

    public function test_the_target_waits_until_the_caller_arrives_then_both_join_one_room(): void
    {
        $this->fakeCloudonix();
        $this->inboundCall();
        $this->consultCall();
        $this->complete()->assertOk();
        [$fork, $switch] = $this->cloudonixRequests();

        // The caller has not arrived yet: the target pauses and polls again.
        $wait = $this->post($this->path($fork['callee']['url']))->assertOk()->getContent();
        $this->assertStringContainsString('<Pause', $wait);
        $this->assertStringContainsString('/callbacks/voice/attended-transfer-consult?', $wait);
        $this->assertStringNotContainsString('<Conference', $wait);

        // The caller arrives: it joins the room, recorded as the organization records inbound calls.
        $caller = $this->post($this->path($switch['url']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<Conference[^>]*record="record-from-start"[^>]*>x[0-9a-f]{15}<\/Conference>/', $caller);
        preg_match('/>(x[0-9a-f]{15})<\/Conference>/', $caller, $room);

        // The target's next poll joins the same room, without recording it a second time.
        $poll = html_entity_decode((string) preg_replace('/.*<Redirect>(.*)<\/Redirect>.*/s', '$1', $wait));
        $target = $this->post($this->path($poll))->assertOk()->getContent();
        $this->assertStringContainsString('>'.$room[1].'</Conference>', $target);
        $this->assertStringNotContainsString('record=', $target);
        $this->assertStringContainsString('endConferenceOnExit="true"', $target);

        // A repeated fetch by the caller still joins.
        $this->assertStringContainsString('>'.$room[1].'</Conference>', $this->post($this->path($switch['url']))->getContent());
    }

    public function test_a_caller_arriving_after_the_target_gave_up_rings_the_target_instead(): void
    {
        $this->fakeCloudonix();
        $this->inboundCall();
        $this->consultCall();
        $this->complete()->assertOk();
        [$fork, $switch] = $this->cloudonixRequests();

        // The target's last poll: out of time, it says so and hangs up.
        parse_str((string) parse_url($fork['callee']['url'], PHP_URL_QUERY), $query);
        $context = json_decode(base64_decode($query['sd']), true);
        $last = app(AttendedTransferService::class)->nextConsultUrl(['check' => AttendedTransferService::CONSULT_CHECKS - 1] + $context);
        $gaveUp = $this->post($this->path($last))->assertOk()->getContent();
        $this->assertStringContainsString('<Hangup', $gaveUp);

        // The caller is not left alone in the room: it is routed to the target as a blind transfer.
        $caller = $this->post($this->path($switch['url']))->assertOk()->getContent();
        $this->assertStringNotContainsString('<Conference', $caller);
        $this->assertStringContainsString('/callbacks/voice/transfer?', $caller);
    }

    public function test_a_caller_arriving_after_the_target_stopped_polling_rings_the_target_instead(): void
    {
        $this->fakeCloudonix();
        $this->inboundCall();
        $this->consultCall();
        $this->complete()->assertOk();
        [$fork, $switch] = $this->cloudonixRequests();

        // The target polled once, then hung up while waiting.
        $this->post($this->path($fork['callee']['url']))->assertOk();
        $this->travel(10)->seconds();

        $caller = $this->post($this->path($switch['url']))->assertOk()->getContent();
        $this->assertStringNotContainsString('<Conference', $caller);
        $this->assertStringContainsString('/callbacks/voice/transfer?', $caller);
    }

    public function test_callbacks_refuse_tampered_or_swapped_urls(): void
    {
        $this->fakeCloudonix();
        $this->inboundCall();
        $this->consultCall();
        $this->complete()->assertOk();
        [$fork, $switch] = $this->cloudonixRequests();

        $tampered = $this->post(preg_replace('/sig=[0-9a-f]+/', 'sig=deadbeef', $this->path($switch['url'])))->getContent();
        $this->assertStringContainsString('<Hangup', $tampered);
        $this->assertStringNotContainsString('<Conference', $tampered);

        // A consult URL presented to the caller endpoint proves nothing.
        $query = (string) parse_url($fork['callee']['url'], PHP_URL_QUERY);
        $swapped = $this->post('/api/callbacks/voice/attended-transfer-caller?'.$query)->getContent();
        $this->assertStringContainsString('<Hangup', $swapped);
        $this->assertStringNotContainsString('<Conference', $swapped);
    }

    private function answeredQueueCall(): QueueCall
    {
        $this->travelTo(now()->startOfMinute());
        $queue = CallQueue::factory()->create(['organization_id' => $this->org->id]);

        return QueueCall::factory()->create([
            'organization_id' => $this->org->id,
            'call_queue_id' => $queue->id,
            'call_id' => 'sess-tok',
            'entered_at' => now()->subMinutes(3),
            'answered_at' => now()->subMinute(),
            'agent_user_id' => $this->agent->id,
        ]);
    }
}
