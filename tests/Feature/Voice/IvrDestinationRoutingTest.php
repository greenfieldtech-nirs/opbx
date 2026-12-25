<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\IvrDestinationType;
use App\Models\AiAssistant;
use App\Models\AiAssistantLoadBalancer;
use App\Models\BusinessHoursSchedule;
use App\Models\CallQueue;
use App\Models\ConferenceRoom;
use App\Models\Extension;
use App\Models\IvrMenu;
use App\Models\Organization;
use App\Models\RingGroup;
use App\Models\User;
use App\Services\IvrStateService;
use App\Services\VoiceRouting\IvrRoutingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Every destination type routes the same way from a pressed key and from the failover. */
final class IvrDestinationRoutingTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::factory()->create();
    }

    /** @return iterable<string, array{string}> */
    public static function types(): iterable
    {
        foreach (IvrDestinationType::cases() as $type) {
            yield $type->value => [$type->value];
        }
    }

    #[DataProvider('types')]
    public function test_key_routes_to_every_type(string $type): void
    {
        $menu = $this->menu();
        $this->option($menu, '1', $type, $this->target($type, $this->org));

        $this->assertRouted($type, app(IvrRoutingService::class)->routeToOptionDestination(
            $this->request(), $menu->findOptionByDigits('1'), $menu
        )->getContent());
    }

    #[DataProvider('types')]
    public function test_failover_routes_to_every_type(string $type): void
    {
        $menu = $this->menu(['failover_destination_type' => $type, 'failover_destination_id' => $this->target($type, $this->org)]);

        $this->assertRouted($type, app(IvrRoutingService::class)->routeToFailoverDestination($this->request(), $menu->fresh())->getContent());
    }

    public function test_another_organizations_destination_is_refused_on_both_paths(): void
    {
        $foreign = $this->target('extension', Organization::factory()->create());
        $menu = $this->menu(['failover_destination_type' => 'extension', 'failover_destination_id' => $foreign]);
        $this->option($menu, '1', 'extension', $foreign);
        $service = app(IvrRoutingService::class);

        foreach ([
            $service->routeToOptionDestination($this->request(), $menu->findOptionByDigits('1'), $menu),
            $service->routeToFailoverDestination($this->request(), $menu->fresh()),
        ] as $response) {
            $this->assertStringContainsString('Destination is no longer available', (string) $response->getContent());
        }
    }

    public function test_an_inactive_destination_is_refused_by_the_failover(): void
    {
        $group = RingGroup::factory()->create(['organization_id' => $this->org->id, 'status' => 'inactive']);
        $menu = $this->menu(['failover_destination_type' => 'ring_group', 'failover_destination_id' => $group->id]);

        $response = app(IvrRoutingService::class)->routeToFailoverDestination($this->request(), $menu->fresh());

        $this->assertStringContainsString('Destination is no longer available', (string) $response->getContent());
    }

    public function test_zero_is_a_key_and_not_missing_input(): void
    {
        $menu = $this->menu();
        $this->option($menu, '0', 'hangup', null);
        app(IvrStateService::class)->initializeCallState('CA123', $menu->id);
        $request = Request::create("/voice?menu_id={$menu->id}", 'POST', [
            'CallSid' => 'CA123', 'Digits' => '0', '_organization_id' => $this->org->id,
        ]);

        $xml = (string) app(IvrRoutingService::class)->handleIvrInput($request)->getContent();

        $this->assertStringContainsString('<Hangup', $xml);
        $this->assertStringNotContainsString('<Gather', $xml);
    }

    public function test_migration_keeps_rows_and_refuses_to_drop_them(): void
    {
        $migration = require database_path('migrations/2026_12_25_000000_allow_every_ivr_destination_type.php');
        $menu = $this->menu(['failover_destination_type' => 'call_queue', 'failover_destination_id' => 7]);
        $this->option($menu, '1', 'extension', 5);
        $hangup = $this->option($menu, '2', 'hangup', null);

        try {
            $migration->down();
            $this->fail('down() must refuse while a key hangs up');
        } catch (\RuntimeException) {
            $this->assertDatabaseCount('ivr_menu_options', 2);
        }

        // DDL commits RefreshDatabase's transaction, so the rows are cleared and the schema restored by hand.
        DB::table('ivr_menu_options')->where('id', $hangup)->delete();
        try {
            $migration->down();
            $migration->up();

            $this->assertDatabaseHas('ivr_menu_options', ['ivr_menu_id' => $menu->id, 'destination_type' => 'extension', 'destination_id' => 5]);
            $this->assertDatabaseHas('ivr_menus', ['id' => $menu->id, 'failover_destination_type' => 'call_queue', 'failover_destination_id' => 7]);
        } finally {
            Organization::query()->delete();
        }
    }

    public function test_api_saves_hang_up_on_a_key_and_business_hours_failover(): void
    {
        $owner = User::factory()->create(['organization_id' => $this->org->id, 'role' => 'owner']);
        $hours = $this->target('business_hours', $this->org);
        $payload = [
            'name' => 'Main', 'tts_text' => 'Hello', 'max_timeout' => 5, 'inter_digit_timeout' => 3, 'max_turns' => 2,
            'failover_destination_type' => 'business_hours', 'failover_destination_id' => $hours, 'status' => 'active',
            'options' => [['input_digits' => '0', 'destination_type' => 'hangup', 'priority' => 1]],
        ];

        $this->actingAs($owner)->postJson('/api/v1/ivr-menus', $payload)
            ->assertCreated()
            ->assertJsonPath('data.failover_destination_type', 'business_hours')
            ->assertJsonPath('data.options.0.destination_type', 'hangup')
            ->assertJsonPath('data.options.0.destination_id', null);

        $payload['options'] = [['input_digits' => '1', 'destination_type' => 'extension', 'priority' => 1]];
        $this->actingAs($owner)->postJson('/api/v1/ivr-menus', $payload)
            ->assertJsonValidationErrors('options.0.destination_id');
    }

    /** @param  array<string, mixed>  $attributes */
    private function menu(array $attributes = []): IvrMenu
    {
        return IvrMenu::factory()->create($attributes + ['organization_id' => $this->org->id, 'status' => 'active']);
    }

    private function option(IvrMenu $menu, string $digits, string $type, ?int $id): int
    {
        return DB::table('ivr_menu_options')->insertGetId([
            'ivr_menu_id' => $menu->id, 'input_digits' => $digits, 'destination_type' => $type,
            'destination_id' => $id, 'priority' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function request(): Request
    {
        return Request::create('/voice', 'POST', ['CallSid' => 'CA123', 'From' => '+15550001', 'To' => '+15550002']);
    }

    private function target(string $type, Organization $org): ?int
    {
        $attributes = ['organization_id' => $org->id, 'status' => 'active'];

        return match (IvrDestinationType::from($type)) {
            IvrDestinationType::EXTENSION => Extension::factory()->create($attributes)->id,
            IvrDestinationType::RING_GROUP => RingGroup::factory()->create($attributes)->id,
            IvrDestinationType::CONFERENCE_ROOM => ConferenceRoom::factory()->create($attributes)->id,
            IvrDestinationType::IVR_MENU => IvrMenu::factory()->create($attributes)->id,
            IvrDestinationType::BUSINESS_HOURS => $this->closedOrOpenUnavailable($attributes),
            IvrDestinationType::AI_ASSISTANT => AiAssistant::factory()->create($attributes)->id,
            IvrDestinationType::AI_LOAD_BALANCER => AiAssistantLoadBalancer::factory()->create($attributes)->id,
            IvrDestinationType::CALL_QUEUE => CallQueue::factory()->create($attributes)->id,
            IvrDestinationType::HANGUP, IvrDestinationType::UNAVAILABLE => null,
        };
    }

    /**
     * A schedule whose action is "unavailable" at any hour, so the CXML shows the call went through it.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function closedOrOpenUnavailable(array $attributes): int
    {
        $hours = BusinessHoursSchedule::factory()->create($attributes);
        $hours->update([
            'open_hours_action_type' => 'unavailable', 'open_hours_action' => ['target_id' => 'unavailable'],
            'closed_hours_action_type' => 'unavailable', 'closed_hours_action' => ['target_id' => 'unavailable'],
        ]);

        return $hours->id;
    }

    /** The CXML is not one of the dead ends a missing route answers with. */
    private function assertRouted(string $type, string|false $xml): void
    {
        $xml = (string) $xml;
        foreach (['Unknown destination type', 'no longer available', 'Routing error', 'routing not available'] as $deadEnd) {
            $this->assertStringNotContainsString($deadEnd, $xml);
        }
        match ($type) {
            'hangup' => $this->assertStringContainsString('<Hangup', $xml),
            'unavailable', 'business_hours' => $this->assertStringContainsString("Destination doesn't exist", $xml),
            default => $this->assertStringContainsString('<Response', $xml),
        };
    }
}
