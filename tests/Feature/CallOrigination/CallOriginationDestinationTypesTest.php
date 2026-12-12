<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\ExtensionType;
use App\Models\AiAssistant;
use App\Models\AiAssistantLoadBalancer;
use App\Models\AiAssistantLoadBalancerMember;
use App\Models\BusinessHoursSchedule;
use App\Models\CallOrigination;
use App\Models\CallQueue;
use App\Models\CallQueueAgent;
use App\Models\ConferenceRoom;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\IvrMenu;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\CallOrigination\Support\BuildsOriginationCallbacks;
use Tests\TestCase;

/** ADR-0001 decision 2: the signed connect URL routes the destination exactly like a dialed internal call. */
class CallOriginationDestinationTypesTest extends TestCase
{
    use BuildsOriginationCallbacks;
    use RefreshDatabase;

    private const DESTINATION = '200';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (Redis::keys('acd:*') as $key) {
            Redis::del(str_replace(config('database.redis.options.prefix', ''), '', $key));
        }
        Http::fake(['http://acd-worker:8084/*' => Http::response(['position' => 1], 200)]);
        $this->org = $this->createOrganizationWithExtensions();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{0: string}> */
    public static function destinationTypes(): array
    {
        return [
            'ring group' => ['ringGroup'],
            'queue' => ['queue'],
            'ivr' => ['ivr'],
            'conference room' => ['conferenceRoom'],
            'ai assistant' => ['aiAssistant'],
            'ai load balancer' => ['aiLoadBalancer'],
            'custom logic' => ['customLogic'],
            'forward to an external number' => ['forwardExternal'],
            'inactive ring group' => ['inactiveRingGroup'],
            'queue with no members' => ['queueWithoutMembers'],
        ];
    }

    #[DataProvider('destinationTypes')]
    public function test_connect_returns_the_cxml_of_a_dialed_internal_call(string $destinationType): void
    {
        $this->{$destinationType}();
        $call = $this->originationTo();

        $connected = $this->postConnect($call, ['Session' => $call->session_token]);

        $this->assertSame($this->dialedInternally($call)->getContent(), $connected->getContent());
        $this->assertStringContainsString('<Response', $connected->getContent());
    }

    #[DataProvider('destinationTypes')]
    public function test_closed_business_hours_rules_do_not_change_the_result(string $destinationType): void
    {
        $this->{$destinationType}();
        $call = $this->originationTo();
        $before = $this->postConnect($call, ['Session' => $call->session_token])->getContent();
        $this->createClosedBusinessHoursRule();
        $second = $this->originationTo();

        $after = $this->postConnect($second, ['Session' => $second->session_token])->getContent();

        $this->assertSame($before, $this->normalized($after, $second, $call));
        $this->assertSame($this->dialedInternally($second)->getContent(), $after);
    }

    public function test_a_queue_destination_enqueues_the_call_in_the_acd_worker(): void
    {
        $this->queue();
        $call = $this->originationTo();

        $this->postConnect($call, ['Session' => $call->session_token])->assertOk();

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/queue/enqueue')
            && $request['callId'] === $call->session_token);
        $this->assertDatabaseHas('queue_calls', ['call_id' => $call->session_token, 'organization_id' => $this->org->id]);
    }

    /** Tenant scoping hides extensions when no user is signed in, so look it up unscoped. */
    private function extension102(): Extension
    {
        return Extension::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('extension_number', '102')->firstOrFail();
    }

    private function originationTo(): CallOrigination
    {
        return CallOrigination::factory()->originRinging()->create([
            'organization_id' => $this->org->id,
            'origin' => '101',
            'destination' => self::DESTINATION,
        ]);
    }

    private function dialedInternally(CallOrigination $call): TestResponse
    {
        return $this->postJson('/api/voice/route', [
            'CallSid' => $call->session_token,
            'Session' => $call->session_token,
            'From' => $call->origin,
            'To' => $call->destination,
            'Domain' => self::DOMAIN,
            'Direction' => 'subscriber',
        ], ['Authorization' => 'Bearer '.self::KEY]);
    }

    /** Session-scoped ids differ between two rows; compare the CXML as if both were the first row's. */
    private function normalized(string $cxml, CallOrigination $from, CallOrigination $to): string
    {
        return str_replace($from->session_token, $to->session_token, $cxml);
    }

    private function extensionOf(ExtensionType $type, array $configuration = []): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->org->id,
            'extension_number' => self::DESTINATION,
            'type' => $type,
            'configuration' => $configuration,
        ]);
    }

    private function createRingGroup(bool $active = true): RingGroup
    {
        $group = $active
            ? RingGroup::factory()->create(['organization_id' => $this->org->id])
            : RingGroup::factory()->inactive()->create(['organization_id' => $this->org->id]);
        RingGroupMember::factory()->create([
            'ring_group_id' => $group->id,
            'extension_id' => $this->extension102()->id,
        ]);

        return $group;
    }

    private function ringGroup(): void
    {
        $this->extensionOf(ExtensionType::RING_GROUP, ['ring_group_id' => $this->createRingGroup()->id]);
    }

    private function inactiveRingGroup(): void
    {
        $this->extensionOf(ExtensionType::RING_GROUP, ['ring_group_id' => $this->createRingGroup(false)->id]);
    }

    private function queue(): void
    {
        $queue = CallQueue::factory()->create(['organization_id' => $this->org->id, 'moh_recording_id' => null]);
        CallQueueAgent::factory()->create([
            'organization_id' => $this->org->id,
            'call_queue_id' => $queue->id,
            'user_id' => $this->extension102()->user_id,
        ]);
        $this->extensionOf(ExtensionType::QUEUE, ['call_queue_id' => $queue->id]);
    }

    private function queueWithoutMembers(): void
    {
        $queue = CallQueue::factory()->create(['organization_id' => $this->org->id, 'moh_recording_id' => null]);
        $this->extensionOf(ExtensionType::QUEUE, ['call_queue_id' => $queue->id]);
    }

    private function ivr(): void
    {
        $menu = IvrMenu::factory()->active()->create(['organization_id' => $this->org->id]);
        $this->extensionOf(ExtensionType::IVR, ['ivr_menu_id' => $menu->id]);
    }

    private function conferenceRoom(): void
    {
        $room = ConferenceRoom::factory()->create(['organization_id' => $this->org->id]);
        $this->extensionOf(ExtensionType::CONFERENCE, ['conference_room_id' => $room->id]);
    }

    private function aiAssistant(): void
    {
        $assistant = AiAssistant::factory()->create(['organization_id' => $this->org->id]);
        $this->extensionOf(ExtensionType::AI_ASSISTANT)->forceFill(['ai_assistant_id' => $assistant->id])->save();
    }

    private function aiLoadBalancer(): void
    {
        $balancer = AiAssistantLoadBalancer::factory()->create(['organization_id' => $this->org->id]);
        AiAssistantLoadBalancerMember::factory()->create([
            'load_balancer_id' => $balancer->id,
            'ai_assistant_id' => AiAssistant::factory()->create(['organization_id' => $this->org->id])->id,
        ]);
        $this->extensionOf(ExtensionType::AI_LOAD_BALANCER, ['ai_load_balancer_id' => $balancer->id]);
    }

    private function customLogic(): void
    {
        $this->extensionOf(ExtensionType::CUSTOM_LOGIC, ['custom_logic_id' => 1]);
    }

    private function forwardExternal(): void
    {
        $this->extensionOf(ExtensionType::FORWARD, ['forward_to' => '+15550100123']);
    }

    /** A schedule whose weekday hours are over, on a DID that routes to it. */
    private function createClosedBusinessHoursRule(): void
    {
        Carbon::setTestNow(Carbon::parse('next sunday 03:00', 'UTC'));
        $schedule = BusinessHoursSchedule::factory()->create(['organization_id' => $this->org->id]);
        DidNumber::factory()->routeToBusinessHours($schedule)->create(['organization_id' => $this->org->id]);
    }
}
