<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\ExtensionType;
use App\Enums\IvrMenuStatus;
use App\Enums\RingGroupStrategy;
use App\Enums\UserStatus;
use App\Models\AiAssistant;
use App\Models\AiAssistantLoadBalancer;
use App\Models\AiAssistantLoadBalancerMember;
use App\Models\BusinessHoursSchedule;
use App\Models\CallQueue;
use App\Models\CallQueueAgent;
use App\Models\CloudonixSettings;
use App\Models\ConferenceRoom;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\IvrMenu;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A phone number (directly or through business hours) pointing to an extension answers like dialing that extension. */
final class PhoneNumberToExtensionTypesTest extends TestCase
{
    use RefreshDatabase;

    private const DOMAIN = 'number-to-extension.cloudonix.net';

    private const KEY = 'number-to-extension-requests-api-key-1234567890';

    private const EXTENSION = '200';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (Redis::keys('acd:*') as $key) {
            Redis::del(str_replace(config('database.redis.options.prefix', ''), '', $key));
        }
        Http::fake(['http://acd-worker:8084/*' => Http::response(['position' => 1], 200)]);
        $this->org = Organization::factory()->create();
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id,
            'domain_name' => self::DOMAIN,
            'domain_requests_api_key' => self::KEY,
            'webhook_base_url' => 'https://example.com',
        ]);
    }

    /** @return array<string, array{0: string}> */
    public static function extensionTypes(): array
    {
        return [
            'user' => ['user'],
            'user with forward' => ['userWithForward'],
            'forward' => ['forward'],
            'conference' => ['conference'],
            'ring group' => ['ringGroup'],
            'ivr' => ['ivr'],
            'queue' => ['queue'],
            'ai assistant' => ['aiAssistant'],
            'ai load balancer' => ['aiLoadBalancer'],
        ];
    }

    #[DataProvider('extensionTypes')]
    public function test_a_number_and_business_hours_answer_like_dialing_the_extension(string $type): void
    {
        $extension = $this->{$type}();

        $direct = $this->answer('CA-direct', self::EXTENSION, 'subscriber');

        $this->assertStringNotContainsString('not found', $direct);
        $this->assertSame($direct, $this->answer('CA-number', $this->numberFor($extension)->phone_number));
        $this->assertSame($direct, $this->answer('CA-hours', $this->businessHoursNumberFor($extension)->phone_number));
    }

    /** @return array<string, array{0: ExtensionType, 1: string, 2: class-string}> */
    private static function targetTypes(): array
    {
        return [
            'conference' => [ExtensionType::CONFERENCE, 'conference_room_id', ConferenceRoom::class],
            'ring group' => [ExtensionType::RING_GROUP, 'ring_group_id', RingGroup::class],
            'ivr' => [ExtensionType::IVR, 'ivr_menu_id', IvrMenu::class],
            'queue' => [ExtensionType::QUEUE, 'call_queue_id', CallQueue::class],
        ];
    }

    /** @return array<string, array{0: ExtensionType, 1: string, 2: class-string, 3: string}> */
    public static function brokenTargets(): array
    {
        $cases = [];
        foreach (self::targetTypes() as $name => $target) {
            foreach (['missing', 'inactive', 'foreign'] as $fault) {
                $cases["$fault $name"] = [...$target, $fault];
            }
        }

        return $cases;
    }

    /** @param  class-string  $model */
    #[DataProvider('brokenTargets')]
    public function test_a_broken_target_speaks_an_error_and_dials_nothing(ExtensionType $type, string $key, string $model, string $fault): void
    {
        $id = match ($fault) {
            'missing' => 999999,
            'inactive' => $this->target($model, ['status' => $model === IvrMenu::class ? IvrMenuStatus::INACTIVE : 'inactive'])->id,
            'foreign' => $this->target($model, ['organization_id' => Organization::factory()->create()->id])->id,
        };

        $this->assertRefused($this->extension($type, [$key => $id]));
    }

    #[DataProvider('extensionTypes')]
    public function test_an_inactive_extension_is_not_reached_by_a_number(string $type): void
    {
        $extension = $this->{$type}();
        $extension->update(['status' => UserStatus::INACTIVE]);

        $this->assertRefused($extension);
    }

    public function test_a_number_and_business_hours_do_not_play_an_inactive_menu(): void
    {
        $menu = $this->target(IvrMenu::class, ['status' => IvrMenuStatus::INACTIVE]);
        $number = DidNumber::factory()->create([
            'organization_id' => $this->org->id, 'routing_type' => 'ivr_menu', 'routing_config' => ['ivr_menu_id' => $menu->id],
        ]);

        $this->assertSpokenErrorOnly($number, $this->businessHoursNumber('ivr_menu', 'ivr-'.$menu->id));
    }

    public function test_an_inactive_menu_is_not_played_when_its_extension_is_dialed_or_a_menu_key_leads_to_it(): void
    {
        $inactive = $this->target(IvrMenu::class, ['status' => IvrMenuStatus::INACTIVE]);
        $extension = $this->extension(ExtensionType::IVR, ['ivr_menu_id' => $inactive->id]);
        $caller = $this->target(IvrMenu::class, ['status' => IvrMenuStatus::ACTIVE]);
        $this->menuKey($caller, 'extension', $extension->id);
        $number = DidNumber::factory()->create([
            'organization_id' => $this->org->id, 'routing_type' => 'ivr_menu', 'routing_config' => ['ivr_menu_id' => $caller->id],
        ]);

        $direct = $this->answer('CA-dialed', self::EXTENSION, 'subscriber');
        $this->assertStringContainsString('<Gather', $this->answer('CA-key', $number->phone_number));
        $key = $this->press($caller, 'CA-key', '1');

        foreach ([$direct, $key] as $xml) {
            $this->assertStringContainsString('<Hangup', $xml);
            foreach (['<Dial', '<Gather', '<Redirect'] as $verb) {
                $this->assertStringNotContainsString($verb, $xml);
            }
        }
    }

    public function test_an_active_menu_reached_by_a_number_plays_its_second_round(): void
    {
        $number = $this->numberFor($this->ivr());
        $menu = IvrMenu::withoutGlobalScopes()->firstOrFail();
        $menu->update(['max_turns' => 3]);

        $first = $this->answer('CA-round', $number->phone_number);
        $this->assertStringContainsString('<Gather', $first);
        // No input posts back, and the same menu plays again.
        $this->assertStringContainsString('<Gather', $this->press($menu, 'CA-round', ''));
    }

    private function menuKey(IvrMenu $menu, string $type, int $id): void
    {
        DB::table('ivr_menu_options')->insert([
            'ivr_menu_id' => $menu->id, 'input_digits' => '1', 'destination_type' => $type,
            'destination_id' => $id, 'priority' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The key press callback of a menu already presented for this call. */
    private function press(IvrMenu $menu, string $callSid, string $digits): string
    {
        return $this->postJson(route('voice.ivr-input', ['menu_id' => $menu->id], false), [
            'CallSid' => $callSid, 'From' => '+15550100999', 'To' => '+15550100000',
            'Domain' => self::DOMAIN, 'Direction' => 'inbound', 'Digits' => $digits,
        ], ['Authorization' => 'Bearer '.self::KEY])->assertOk()->getContent();
    }

    private function assertRefused(Extension $extension): void
    {
        $this->assertSpokenErrorOnly($this->numberFor($extension), $this->businessHoursNumberFor($extension));
    }

    private function assertSpokenErrorOnly(DidNumber ...$numbers): void
    {
        foreach ($numbers as $i => $did) {
            $xml = $this->answer('CA-broken-'.$i, $did->phone_number);

            $this->assertStringContainsString('<Say', $xml);
            $this->assertStringContainsString('<Hangup', $xml);
            foreach (['<Dial', '<Gather', '<Redirect'] as $verb) {
                $this->assertStringNotContainsString($verb, $xml);
            }
        }
        Http::assertNothingSent();
    }

    private function answer(string $callSid, string $to, string $direction = 'inbound'): string
    {
        Redis::del("ivr:call:$callSid", "ivr:failovers:$callSid");

        $response = $this->postJson('/api/voice/route', [
            'CallSid' => $callSid,
            'From' => '+15550100999',
            'To' => $to,
            'Domain' => self::DOMAIN,
            'Direction' => $direction,
        ], ['Authorization' => 'Bearer '.self::KEY])->assertOk();

        // The three calls need their own session ids; nothing else is normalized.
        return str_replace($callSid, 'CA', $response->getContent());
    }

    private function numberFor(Extension $extension): DidNumber
    {
        return DidNumber::factory()->create(['organization_id' => $this->org->id, 'routing_config' => ['extension_id' => $extension->id]]);
    }

    private function businessHoursNumberFor(Extension $extension): DidNumber
    {
        return $this->businessHoursNumber('extension', 'ext-'.$extension->id);
    }

    private function businessHoursNumber(string $actionType, string $targetId): DidNumber
    {
        $action = ['target_id' => $targetId];
        $schedule = BusinessHoursSchedule::factory()->create([
            'organization_id' => $this->org->id,
            'open_hours_action' => $action, 'open_hours_action_type' => $actionType,
            'closed_hours_action' => $action, 'closed_hours_action_type' => $actionType,
        ]);

        return DidNumber::factory()->routeToBusinessHours($schedule)->create(['organization_id' => $this->org->id]);
    }

    /**
     * @param  class-string  $model
     * @param  array<string, mixed>  $attributes
     */
    private function target(string $model, array $attributes = []): ConferenceRoom|RingGroup|IvrMenu|CallQueue
    {
        $attributes += ['organization_id' => $this->org->id];
        if ($model === CallQueue::class) {
            $attributes += ['moh_recording_id' => null];
        }

        return $model::factory()->create($attributes);
    }

    private function extension(ExtensionType $type, array $configuration = [], string $number = self::EXTENSION): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->org->id,
            'extension_number' => $number,
            'type' => $type,
            'configuration' => $configuration,
        ]);
    }

    private function member(): Extension
    {
        $user = User::factory()->create(['organization_id' => $this->org->id, 'status' => UserStatus::ACTIVE]);
        $member = $this->extension(ExtensionType::USER, [], '101');
        $member->forceFill(['user_id' => $user->id])->save();

        return $member;
    }

    private function allowForwarding(): void
    {
        OutboundWhitelist::factory()->create([
            'organization_id' => $this->org->id, 'destination_country' => '+1', 'destination_prefix' => null, 'status' => 'active',
        ]);
    }

    private function user(): Extension
    {
        return $this->extension(ExtensionType::USER);
    }

    private function userWithForward(): Extension
    {
        $this->allowForwarding();

        return $this->extension(ExtensionType::USER, ['forward_to' => '+15550100123']);
    }

    private function forward(): Extension
    {
        $this->allowForwarding();

        return $this->extension(ExtensionType::FORWARD, ['forward_to' => '+15550100123']);
    }

    private function conference(): Extension
    {
        return $this->extension(ExtensionType::CONFERENCE, ['conference_room_id' => $this->target(ConferenceRoom::class)->id]);
    }

    private function ringGroup(): Extension
    {
        // Sequential: the member is dialed in the CXML, so a reached group is visible there.
        $group = $this->target(RingGroup::class, ['strategy' => RingGroupStrategy::SEQUENTIAL]);
        RingGroupMember::factory()->create(['ring_group_id' => $group->id, 'extension_id' => $this->member()->id]);

        return $this->extension(ExtensionType::RING_GROUP, ['ring_group_id' => $group->id]);
    }

    private function ivr(): Extension
    {
        return $this->extension(ExtensionType::IVR, ['ivr_menu_id' => $this->target(IvrMenu::class, ['status' => IvrMenuStatus::ACTIVE])->id]);
    }

    private function queue(): Extension
    {
        $queue = $this->target(CallQueue::class);
        CallQueueAgent::factory()->create([
            'organization_id' => $this->org->id, 'call_queue_id' => $queue->id, 'user_id' => $this->member()->user_id,
        ]);

        return $this->extension(ExtensionType::QUEUE, ['call_queue_id' => $queue->id]);
    }

    private function aiAssistant(): Extension
    {
        $assistant = AiAssistant::factory()->create(['organization_id' => $this->org->id]);
        $extension = $this->extension(ExtensionType::AI_ASSISTANT);
        $extension->forceFill(['ai_assistant_id' => $assistant->id])->save();

        return $extension;
    }

    private function aiLoadBalancer(): Extension
    {
        $balancer = AiAssistantLoadBalancer::factory()->create(['organization_id' => $this->org->id]);
        AiAssistantLoadBalancerMember::factory()->create([
            'load_balancer_id' => $balancer->id,
            'ai_assistant_id' => AiAssistant::factory()->create(['organization_id' => $this->org->id])->id,
        ]);

        return $this->extension(ExtensionType::AI_LOAD_BALANCER, ['ai_load_balancer_id' => $balancer->id]);
    }
}
