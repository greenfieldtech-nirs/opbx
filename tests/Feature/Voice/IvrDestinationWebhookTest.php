<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\ExtensionType;
use App\Enums\IvrDestinationType;
use App\Models\AiAssistant;
use App\Models\AiAssistantLoadBalancer;
use App\Models\AiAssistantLoadBalancerMember;
use App\Models\BusinessHoursSchedule;
use App\Models\CallQueue;
use App\Models\CloudonixSettings;
use App\Models\ConferenceRoom;
use App\Models\Extension;
use App\Models\IvrMenu;
use App\Models\Organization;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use App\Models\User;
use App\Services\IvrStateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** T-092: menu destinations driven through the real IVR webhook; each CXML names its own target. */
final class IvrDestinationWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'ivr-destination-api-key';

    private const CALL_SID = 'CA-ivr-destination';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        // Redis outlives a test; both the menu state and the failover count are per CallSid.
        Redis::del('ivr:call:'.self::CALL_SID, 'ivr:failovers:'.self::CALL_SID);
        Http::preventStrayRequests();
        Http::fake(['http://acd-worker:8084/*' => Http::response(['position' => 1])]);
        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id,
            'domain_name' => 'ivr.example.com',
            'domain_requests_api_key' => self::API_KEY,
        ]);
    }

    protected function tearDown(): void
    {
        Redis::del('ivr:call:'.self::CALL_SID, 'ivr:failovers:'.self::CALL_SID);
        parent::tearDown();
    }

    /** @return iterable<string, array{string, string}> */
    public static function routes(): iterable
    {
        foreach (['key', 'failover'] as $path) {
            foreach (IvrDestinationType::cases() as $type) {
                yield "{$path} {$type->value}" => [$path, $type->value];
            }
        }
    }

    #[DataProvider('routes')]
    public function test_each_type_reaches_its_own_target(string $path, string $type): void
    {
        [$id, $expected] = $this->target($type, $this->org);

        $xml = $this->press($path, $type, $id);

        foreach ($expected as $marker) {
            $this->assertStringContainsString($marker, $xml);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function ownedRoutes(): iterable
    {
        foreach (self::routes() as $name => [$path, $type]) {
            if (! in_array($type, ['hangup', 'unavailable'], true)) {
                yield $name => [$path, $type];
            }
        }
    }

    #[DataProvider('ownedRoutes')]
    public function test_another_organizations_target_of_every_type_is_refused(string $path, string $type): void
    {
        [$id, $expected] = $this->target($type, Organization::factory()->create());

        $xml = $this->press($path, $type, $id);

        $this->assertStringContainsString('Destination is no longer available', $xml);
        $this->assertStringNotContainsString('<Dial', $xml);
        foreach (array_diff($expected, ['<Dial', '<Conference', '<Gather', '<Service', '<Response']) as $marker) {
            $this->assertStringNotContainsString($marker, $xml);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function inactiveRoutes(): iterable
    {
        foreach (self::ownedRoutes() as $name => $args) {
            yield $name => $args;
        }
    }

    #[DataProvider('inactiveRoutes')]
    public function test_an_inactive_target_is_never_dialed(string $path, string $type): void
    {
        [$id] = $this->target($type, $this->org);
        $table = match ($type) {
            'extension' => 'extensions',
            'ring_group' => 'ring_groups',
            'conference_room' => 'conference_rooms',
            'ivr_menu' => 'ivr_menus',
            'ai_assistant' => 'ai_assistants',
            'ai_load_balancer' => 'ai_assistant_load_balancers',
            'business_hours' => 'business_hours_schedules',
            'call_queue' => 'call_queues',
        };
        DB::table($table)->where('id', $id)->update(['status' => 'inactive']);

        $xml = $this->press($path, $type, $id);

        $this->assertStringContainsString('<Hangup', $xml);
        foreach (['<Dial', '<Gather', '<Redirect', '<Service'] as $verb) {
            $this->assertStringNotContainsString($verb, $xml);
        }
    }

    public function test_a_silent_caller_leaves_a_menu_that_fails_over_to_itself_through_business_hours(): void
    {
        $menu = $this->menu(['max_turns' => 1, 'tts_text' => 'Loop']);
        $hours = BusinessHoursSchedule::factory()->create(['organization_id' => $this->org->id, 'status' => 'active']);
        $action = ['target_id' => "ivr-{$menu->id}"];
        $hours->update([
            'open_hours_action_type' => 'ivr_menu', 'open_hours_action' => $action,
            'closed_hours_action_type' => 'ivr_menu', 'closed_hours_action' => $action,
        ]);
        $menu->update(['failover_destination_type' => 'business_hours', 'failover_destination_id' => $hours->id]);

        $this->assertSame(4, $this->silentPromptsUntilHangup($menu));
    }

    public function test_a_silent_caller_leaves_two_menus_that_fail_over_to_each_other(): void
    {
        $first = $this->menu(['max_turns' => 2, 'tts_text' => 'First']);
        $second = $this->menu(['max_turns' => 2, 'tts_text' => 'Second', 'failover_destination_type' => 'ivr_menu', 'failover_destination_id' => $first->id]);
        $first->update(['failover_destination_type' => 'ivr_menu', 'failover_destination_id' => $second->id]);

        // Two prompts per menu visit, and the fourth failover ends the call.
        $this->assertSame(8, $this->silentPromptsUntilHangup($first));
    }

    public function test_a_silent_caller_leaves_a_loop_through_a_ring_group_fallback(): void
    {
        $menu = $this->menu(['max_turns' => 1, 'tts_text' => 'Loop']);
        $empty = RingGroup::factory()->create([
            'organization_id' => $this->org->id, 'status' => 'active', 'strategy' => 'sequential',
            'fallback_action' => 'ivr_menu', 'fallback_ivr_menu_id' => $menu->id,
        ]);
        $menu->update(['failover_destination_type' => 'ring_group', 'failover_destination_id' => $empty->id]);

        $this->assertSame(4, $this->silentPromptsUntilHangup($menu));
    }

    public function test_a_later_call_starts_with_its_own_failover_count(): void
    {
        Redis::setex('ivr:failovers:CA-another-call', 60, 9);
        [$id] = $this->target('extension', $this->org);

        $this->assertStringContainsString('2001', $this->press('failover', 'extension', $id));
        $this->assertSame('1', (string) Redis::get('ivr:failovers:'.self::CALL_SID));
        $this->assertGreaterThan(0, Redis::ttl('ivr:failovers:'.self::CALL_SID));
        Redis::del('ivr:failovers:CA-another-call');
    }

    /** Stays silent on every prompt, posting back to the action URL each answer gives, until the call ends. */
    private function silentPromptsUntilHangup(IvrMenu $menu): int
    {
        app(IvrStateService::class)->initializeCallState(self::CALL_SID, $menu->id);
        $menuId = $menu->id;

        for ($posts = 1; $posts <= 20; $posts++) {
            $xml = $this->webhook($menuId, '');
            if (! preg_match('/menu_id=(\d+)/', $xml, $next)) {
                $this->assertStringContainsString('<Hangup', $xml);

                return $posts;
            }
            $menuId = (int) $next[1];
        }
        $this->fail('The call never ended');
    }

    public function test_key_zero_without_an_option_is_an_invalid_choice_and_empty_digits_are_no_input(): void
    {
        $menu = $this->menu(['max_turns' => 3]);
        $this->option($menu, '1', 'hangup', null);

        $this->assertStringContainsString('Invalid menu option', $this->send($menu, '0'));
        $this->assertStringNotContainsString('Invalid menu option', $this->send($menu, ''));
    }

    public function test_key_zero_reaches_its_extension(): void
    {
        [$id] = $this->target('extension', $this->org);
        $menu = $this->menu();
        $this->option($menu, '0', 'extension', $id);

        $this->assertStringContainsString('2001', $this->send($menu, '0'));
    }

    public function test_an_update_saves_hang_up_on_key_zero_and_the_call_hangs_up(): void
    {
        $owner = User::factory()->create(['organization_id' => $this->org->id, 'role' => 'owner']);
        [$extensionId] = $this->target('extension', $this->org);
        $menu = $this->menu();
        $this->option($menu, '1', 'extension', $extensionId);

        $this->actingAs($owner)->putJson("/api/v1/ivr-menus/{$menu->id}", $this->apiPayload([
            // A stale id, as the form keeps it after the type is switched to hang up.
            'options' => [['input_digits' => '0', 'destination_type' => 'hangup', 'destination_id' => (string) $extensionId, 'priority' => 1]],
        ]))->assertOk();
        $this->actingAs($owner)->getJson("/api/v1/ivr-menus/{$menu->id}")->assertOk()
            ->assertJsonPath('data.options.0.destination_type', 'hangup')
            ->assertJsonPath('data.options.0.destination_id', null);

        $xml = $this->send($menu->fresh(), '0');

        $this->assertStringContainsString('<Hangup', $xml);
        $this->assertStringNotContainsString('<Dial', $xml);
    }

    /** @return iterable<string, array{string}> */
    public static function ownedTypes(): iterable
    {
        foreach (IvrDestinationType::cases() as $type) {
            if (! in_array($type->value, ['hangup', 'unavailable'], true)) {
                yield $type->value => [$type->value];
            }
        }
    }

    #[DataProvider('ownedTypes')]
    public function test_the_api_refuses_to_save_another_organizations_target(string $type): void
    {
        $owner = User::factory()->create(['organization_id' => $this->org->id, 'role' => 'owner']);
        [$foreign] = $this->target($type, Organization::factory()->create());

        $this->actingAs($owner)->postJson('/api/v1/ivr-menus', $this->apiPayload([
            'failover_destination_type' => $type, 'failover_destination_id' => $foreign,
            'options' => [['input_digits' => '0', 'destination_type' => $type, 'destination_id' => $foreign, 'priority' => 1]],
        ]))->assertJsonValidationErrors(['failover_destination_id', 'options.0.destination_id']);
    }

    public function test_down_refuses_business_hours_failover_alone_and_changes_nothing(): void
    {
        $this->menu(['failover_destination_type' => 'business_hours', 'failover_destination_id' => 1]);
        $migration = require database_path('migrations/2026_12_25_000000_allow_every_ivr_destination_type.php');

        try {
            $migration->down();
            $this->fail('down() must refuse while a failover uses business hours');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Cannot roll back', $e->getMessage());
        }
        $this->assertDatabaseHas('ivr_menus', ['failover_destination_type' => 'business_hours']);
    }

    /** @param  array<string, mixed>  $overrides */
    private function apiPayload(array $overrides): array
    {
        return $overrides + [
            'name' => 'Main', 'tts_text' => 'Hello', 'max_timeout' => 5, 'inter_digit_timeout' => 3, 'max_turns' => 2,
            'failover_destination_type' => 'hangup', 'status' => 'active',
        ];
    }

    /** A key press on a menu that routes `$type`, or a wrong key on a one-turn menu that fails over to it. */
    private function press(string $path, string $type, ?int $id): string
    {
        if ($path === 'key') {
            $menu = $this->menu();
            $this->option($menu, '1', $type, $id);

            return $this->send($menu, '1');
        }

        $menu = $this->menu(['max_turns' => 1, 'failover_destination_type' => $type, 'failover_destination_id' => $id]);
        $this->option($menu, '1', 'hangup', null);

        return $this->send($menu, '9');
    }

    private function send(IvrMenu $menu, string $digits): string
    {
        app(IvrStateService::class)->initializeCallState(self::CALL_SID, $menu->id);

        return $this->webhook($menu->id, $digits);
    }

    private function webhook(int $menuId, string $digits): string
    {
        return (string) $this->postJson(route('voice.ivr-input', ['menu_id' => $menuId], false), [
            'From' => '+19875550111', 'To' => '+12125550100', 'Direction' => 'inbound',
            'CallSid' => self::CALL_SID, 'Domain' => 'ivr.example.com', 'Digits' => $digits,
        ], ['Authorization' => 'Bearer '.self::API_KEY, 'Accept' => 'application/xml'])->assertOk()->getContent();
    }

    /** @param  array<string, mixed>  $attributes */
    private function menu(array $attributes = []): IvrMenu
    {
        return IvrMenu::factory()->create($attributes + ['organization_id' => $this->org->id, 'status' => 'active', 'max_turns' => 3]);
    }

    private function option(IvrMenu $menu, string $digits, string $type, ?int $id): void
    {
        DB::table('ivr_menu_options')->insert([
            'ivr_menu_id' => $menu->id, 'input_digits' => $digits, 'destination_type' => $type,
            'destination_id' => $id, 'priority' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array{?int, list<string>} the destination id and the CXML that only this target produces */
    private function target(string $type, Organization $org): array
    {
        $attributes = ['organization_id' => $org->id, 'status' => 'active'];

        switch (IvrDestinationType::from($type)) {
            case IvrDestinationType::EXTENSION:
                return [$this->extension($org, '2001')->id, ['<Dial', '2001']];
            case IvrDestinationType::RING_GROUP:
                // Sequential answers with a Dial; simultaneous rings members over the provider API.
                $group = RingGroup::factory()->create($attributes + ['strategy' => 'sequential']);
                RingGroupMember::factory()->create(['ring_group_id' => $group->id, 'extension_id' => $this->extension($org, '2002')->id]);

                return [$group->id, ['<Dial', '2002']];
            case IvrDestinationType::CONFERENCE_ROOM:
                return [ConferenceRoom::factory()->create($attributes)->id, ['<Conference']];
            case IvrDestinationType::IVR_MENU:
                return [IvrMenu::factory()->create($attributes + ['tts_text' => 'Target menu greeting', 'audio_file_path' => null])->id, ['<Gather', 'Target menu greeting']];
            case IvrDestinationType::AI_ASSISTANT:
                return [$this->assistant($org, '+15557770001')->id, ['15557770001']];
            case IvrDestinationType::AI_LOAD_BALANCER:
                $balancer = AiAssistantLoadBalancer::factory()->create($attributes);
                AiAssistantLoadBalancerMember::factory()->create(['load_balancer_id' => $balancer->id, 'ai_assistant_id' => $this->assistant($org, '+15557770002')->id]);

                return [$balancer->id, ['15557770002']];
            case IvrDestinationType::BUSINESS_HOURS:
                $action = ['target_id' => 'ext-'.$this->extension($org, '2003')->id];
                $hours = BusinessHoursSchedule::factory()->create($attributes);
                $hours->update([
                    'open_hours_action_type' => 'extension', 'open_hours_action' => $action,
                    'closed_hours_action_type' => 'extension', 'closed_hours_action' => $action,
                ]);

                return [$hours->id, ['<Dial', '2003']];
            case IvrDestinationType::CALL_QUEUE:
                $queue = CallQueue::factory()->create($attributes + ['immediate_connect' => false, 'moh_recording_id' => null]);

                return [$queue->id, ['Please hold the line', '<Redirect', rawurlencode('"call_queue_id":'.$queue->id.',')]];
            case IvrDestinationType::HANGUP:
                return [null, ['<Hangup']];
            case IvrDestinationType::UNAVAILABLE:
                return [null, ["Destination doesn't exist"]];
        }
    }

    private function extension(Organization $org, string $number): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $org->id, 'status' => 'active', 'type' => ExtensionType::USER,
            'extension_number' => $number, 'configuration' => [],
        ]);
    }

    private function assistant(Organization $org, string $phone): AiAssistant
    {
        return AiAssistant::factory()->create([
            'organization_id' => $org->id, 'status' => 'active', 'configuration' => ['phone_number' => $phone],
        ]);
    }
}
