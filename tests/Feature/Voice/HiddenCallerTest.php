<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\ExtensionType;
use App\Enums\RingGroupFallbackAction;
use App\Enums\RingGroupStrategy;
use App\Http\Requests\Voice\IvrInputRequest;
use App\Http\Requests\Voice\RingGroupCallbackRequest;
use App\Http\Requests\Voice\VoiceRoutingRequest;
use App\Models\CallQueue;
use App\Models\CallQueueAgent;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\InboundBlacklist;
use App\Models\IvrMenu;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Models\QueueCall;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use App\Models\User;
use App\Services\VoiceRouting\Strategies\IvrRoutingStrategy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** T-074: a call whose caller is hidden ("anonymous", "", missing) is routed like any other call. */
final class HiddenCallerTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'hidden-caller-key';

    private const DID = '+12025550111';

    private Organization $org;

    private Extension $extension;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id,
            'domain_name' => 'hidden.example.com',
            'domain_requests_api_key' => self::API_KEY,
            'webhook_base_url' => 'https://example.com',
        ]);
        $this->extension = $this->extension('1005');
        DidNumber::factory()->routeToExtension($this->extension)->create([
            'organization_id' => $this->org->id, 'phone_number' => self::DID, 'status' => 'active',
        ]);
    }

    private function extension(string $number): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->org->id, 'type' => ExtensionType::USER, 'status' => 'active',
            'extension_number' => $number, 'configuration' => [],
        ]);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function hiddenCallers(): array
    {
        return [
            'anonymous' => [['From' => 'anonymous']],
            'restricted' => [['From' => 'Restricted']],
            'empty' => [['From' => '']],
            'plus only' => [['From' => '+']],
            'null' => [['From' => null]],
            'missing' => [[]],
        ];
    }

    /** @param array<string, mixed> $caller */
    private function webhook(string $uri, array $payload, array $caller): TestResponse
    {
        $token = Str::random(32);
        $payload += ['CallSid' => $token, 'Session' => $token, 'Domain' => 'hidden.example.com'];

        return $this->postJson($uri, $caller + $payload, ['Authorization' => 'Bearer '.self::API_KEY, 'Accept' => 'application/xml']);
    }

    /** @param array<string, mixed> $caller */
    private function routeCall(array $payload, array $caller): TestResponse
    {
        return $this->webhook(route('voice.route', [], false), $payload, $caller);
    }

    /** @param array<string, mixed> $caller */
    #[DataProvider('hiddenCallers')]
    public function test_hidden_caller_to_a_number_for_an_extension_dials_the_extension(array $caller): void
    {
        $xml = $this->routeCall(['To' => self::DID, 'Direction' => 'inbound'], $caller)->assertOk()->getContent();

        $this->assertStringContainsString('<Dial', $xml);
        $this->assertStringContainsString('1005', $xml);
    }

    /** @param array<string, mixed> $caller */
    #[DataProvider('hiddenCallers')]
    public function test_hidden_caller_passes_a_menu_key(array $caller): void
    {
        $menu = IvrMenu::factory()->active()->create(['organization_id' => $this->org->id]);
        DB::table('ivr_menu_options')->insert([
            'ivr_menu_id' => $menu->id, 'input_digits' => '1', 'description' => 'x', 'destination_type' => 'extension',
            'destination_id' => $this->extension->id, 'priority' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $callSid = 'CA-hidden-caller-menu';
        Redis::del('ivr:call:'.$callSid);
        // The menu is presented once before any key arrives.
        app(IvrRoutingStrategy::class)->route(
            Request::create('/voice/route', 'POST', ['CallSid' => $callSid, '_organization_id' => $this->org->id]),
            new DidNumber,
            ['ivr_menu' => $menu],
        );

        $xml = $this->webhook(
            route('voice.ivr-input', ['menu_id' => $menu->id], false),
            ['CallSid' => $callSid, 'To' => self::DID, 'Direction' => 'inbound', 'Digits' => '1'],
            $caller,
        )->assertOk()->getContent();
        Redis::del('ivr:call:'.$callSid);

        $this->assertStringContainsString('1005', $xml);
    }

    /** @param array<string, mixed> $caller */
    #[DataProvider('hiddenCallers')]
    public function test_hidden_caller_passes_a_ring_group_callback(array $caller): void
    {
        $group = RingGroup::factory()->create([
            'organization_id' => $this->org->id,
            'strategy' => RingGroupStrategy::SEQUENTIAL,
            'ring_turns' => 1,
            'fallback_action' => RingGroupFallbackAction::EXTENSION,
            'fallback_extension_id' => $this->extension('1009')->id,
        ]);
        foreach (['1005', '1006'] as $i => $number) {
            $member = $number === '1005' ? $this->extension : $this->extension($number);
            RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $member->id, 'priority' => $i + 1]);
        }

        $xml = $this->webhook(
            route('voice.ring-group-callback', ['ring_group_id' => $group->id, 'attempt_number' => 1, 'dialed_extension' => '1005'], false),
            ['To' => self::DID, 'Direction' => 'inbound', 'DialCallStatus' => 'no-answer'],
            $caller,
        )->assertOk()->getContent();

        $this->assertStringContainsString('1006', $xml);
    }

    /** @return array<string, array{string}> */
    public static function destinationsASubscriberMustNotReach(): array
    {
        return [
            'outside number' => ['+12025550999'],
            'spy sentinel' => ['spy_936871ad326b4dcb976ec86e4588eda3'],
            'barge sentinel' => ['barge_936871ad326b4dcb976ec86e4588eda3'],
            'whisper sentinel' => ['whisper_callee_936871ad326b4dcb976ec86e4588eda3'],
        ];
    }

    /** An active rule for +1202 with a trunk: without it the refusal below would pass for the wrong reason. */
    private function outboundRule(): void
    {
        OutboundWhitelist::create([
            'organization_id' => $this->org->id, 'name' => 'US', 'destination_country' => 'US',
            'destination_prefix' => '+1202', 'outbound_trunk_name' => 'trunk-a', 'status' => 'active',
        ]);
    }

    public function test_outbound_rule_dials_a_real_extension(): void
    {
        $this->outboundRule();

        $xml = $this->routeCall(['To' => '+12025550999', 'Direction' => 'subscriber'], ['From' => '1005'])->assertOk()->getContent();

        $this->assertStringContainsString('<Dial', $xml);
        $this->assertStringContainsString('trunk-a', $xml);
    }

    #[DataProvider('destinationsASubscriberMustNotReach')]
    public function test_subscriber_call_without_a_caller_number_is_not_dialed(string $to): void
    {
        $this->outboundRule();

        foreach (['anonymous', '5559876543'] as $from) { // hidden, and numeric but no extension
            $xml = $this->routeCall(['To' => $to, 'Direction' => 'subscriber'], ['From' => $from])->assertOk()->getContent();

            $this->assertStringNotContainsString('<Dial', $xml, $from);
            $this->assertStringNotContainsString('<Coach', $xml, $from);
        }
    }

    public function test_hidden_caller_to_a_ring_group_number_dials_the_members(): void
    {
        $group = RingGroup::factory()->create(['organization_id' => $this->org->id, 'strategy' => RingGroupStrategy::SEQUENTIAL, 'ring_turns' => 1]);
        RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $this->extension->id, 'priority' => 1]);
        DidNumber::factory()->routeToRingGroup($group)->create(['organization_id' => $this->org->id, 'phone_number' => '+12025550112', 'status' => 'active']);

        $xml = $this->routeCall(['To' => '+12025550112', 'Direction' => 'inbound'], ['From' => 'anonymous'])->assertOk()->getContent();

        $this->assertStringContainsString('1005', $xml);
    }

    public function test_hidden_caller_to_a_queue_number_is_enqueued_as_unknown(): void
    {
        Http::fake(['http://acd-worker:8084/*' => Http::response(['position' => 1], 200)]);
        $queue = CallQueue::factory()->create(['organization_id' => $this->org->id, 'moh_recording_id' => null]);
        DidNumber::factory()->create([
            'organization_id' => $this->org->id, 'phone_number' => '+12025550113', 'status' => 'active',
            'routing_type' => 'call_queue', 'routing_config' => ['call_queue_id' => $queue->id],
        ]);

        $xml = $this->routeCall(['To' => '+12025550113', 'Direction' => 'inbound', 'CallSid' => 'CA-hidden-queue'], ['From' => 'anonymous'])->assertOk()->getContent();

        $this->assertStringContainsString('<Redirect', $xml);
        $this->assertSame('Unknown', QueueCall::withoutGlobalScopes()->where('call_id', 'CA-hidden-queue')->value('from_number'));
    }

    public function test_hidden_caller_to_a_menu_number_hears_the_menu(): void
    {
        $menu = IvrMenu::factory()->active()->create(['organization_id' => $this->org->id]);
        DidNumber::factory()->create([
            'organization_id' => $this->org->id, 'phone_number' => '+12025550114', 'status' => 'active',
            'routing_type' => 'ivr_menu', 'routing_config' => ['ivr_menu_id' => $menu->id],
        ]);

        $xml = $this->routeCall(['To' => '+12025550114', 'Direction' => 'inbound'], ['From' => 'anonymous'])->assertOk()->getContent();

        $this->assertStringContainsString('<Gather', $xml);
    }

    /** @param array<string, mixed> $caller */
    #[DataProvider('hiddenCallers')]
    public function test_blocklist_entries_of_every_match_type_do_not_block_a_hidden_caller(array $caller): void
    {
        foreach (['exact' => '+15550000001', 'prefix' => '+1555', 'wildcard' => '+1555*'] as $type => $pattern) {
            InboundBlacklist::create([
                'organization_id' => $this->org->id, 'match_type' => $type, 'caller_id_pattern' => $pattern,
                'is_global' => true, 'rejection_strategy' => 'drop', 'status' => 'active',
            ]);
        }

        // Control: the entries do block a real number, so the hidden caller passing is not vacuous.
        $blocked = $this->routeCall(['To' => self::DID, 'Direction' => 'inbound'], ['From' => '+15550000001'])->assertOk()->getContent();
        $this->assertStringNotContainsString('<Dial', $blocked);

        $xml = $this->routeCall(['To' => self::DID, 'Direction' => 'inbound'], $caller)->assertOk()->getContent();

        $this->assertStringContainsString('<Dial', $xml);
    }

    public function test_hidden_caller_cannot_log_in_an_agent_by_the_queue_code(): void
    {
        $queue = CallQueue::factory()->create(['organization_id' => $this->org->id]);
        $user = User::factory()->create(['organization_id' => $this->org->id]);
        $this->extension->update(['user_id' => $user->id]);
        CallQueueAgent::create(['organization_id' => $this->org->id, 'call_queue_id' => $queue->id, 'user_id' => $user->id]);

        $xml = $this->routeCall(['To' => '*45'.$queue->id, 'Direction' => 'subscriber'], ['From' => 'anonymous'])->assertOk()->getContent();

        $this->assertStringContainsString('not recognized', $xml);
        $this->assertStringNotContainsString('logged in', $xml);
    }

    /** @return array<string, array{string}> */
    public static function callerNumbers(): array
    {
        return ['e164' => ['+15559876543'], 'digits' => ['15559876543'], 'extension' => ['1001']];
    }

    #[DataProvider('callerNumbers')]
    public function test_a_caller_number_is_passed_on_unchanged(string $from): void
    {
        foreach ([VoiceRoutingRequest::class, IvrInputRequest::class, RingGroupCallbackRequest::class] as $class) {
            $request = $class::create('/voice', 'POST', ['From' => $from]);
            $request->setContainer(app())->setRedirector(app('redirect'));

            try {
                $request->validateResolved();
            } catch (ValidationException) {
                // Other fields are missing on purpose; only From is under test.
            }

            $this->assertSame($from, $request->input('From'), $class);
        }
    }

    public function test_an_array_as_caller_does_not_crash(): void
    {
        $request = VoiceRoutingRequest::create('/voice', 'POST', ['From' => ['a', 'b']]);
        $request->setContainer(app())->setRedirector(app('redirect'));

        try {
            $request->validateResolved();
        } catch (ValidationException) {
            // Other fields are missing on purpose; only From is under test.
        }

        $this->assertSame('Unknown', $request->input('From'));
    }
}
