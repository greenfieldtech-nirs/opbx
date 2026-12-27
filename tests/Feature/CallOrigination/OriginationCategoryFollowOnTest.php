<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\CallOriginationPartyType;
use App\Enums\ExtensionType;
use App\Enums\RingGroupStrategy;
use App\Models\CallOrigination;
use App\Models\CallQueue;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\IvrMenu;
use App\Models\IvrMenuOption;
use App\Models\Organization;
use App\Models\QueueCall;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use App\Scopes\OrganizationScope;
use App\Services\CallOrigination\OriginationCategoryResolver;
use App\Services\RoutingSentryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** T-063: the follow-on legs of an API-originated call are recorded under the call's own category (D-3, SR-07, SR-16). */
final class OriginationCategoryFollowOnTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'follow-on-api-key';

    private const SESSION = 'follow-on-session-1';

    private Organization $org;

    private DidNumber $did;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::del('ivr:call:'.self::SESSION);
        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id,
            'domain_name' => 'follow-on.example.com',
            'domain_requests_api_key' => self::API_KEY,
        ]);
        $this->did = DidNumber::factory()->create(['organization_id' => $this->org->id, 'phone_number' => '+12125550100', 'status' => 'active']);
        $this->mock(RoutingSentryService::class, fn ($mock) => $mock->shouldReceive('checkInbound')->andReturn(['allowed' => true]));
    }

    protected function tearDown(): void
    {
        Redis::del('ivr:call:'.self::SESSION);
        parent::tearDown();
    }

    private function setRecordingMode(string $mode): void
    {
        CloudonixSettings::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $this->org->id)
            ->update(['call_recording_mode' => $mode]);
    }

    private function originationRow(CallOriginationPartyType $origin, ?Organization $owner = null): CallOrigination
    {
        $row = CallOrigination::factory()->connected()->create([
            'organization_id' => ($owner ?? $this->org)->id,
            'origin_type' => $origin,
            'origin' => $origin === CallOriginationPartyType::EXTENSION ? '2001' : '+12025550123',
            'destination' => '2002',
        ]);
        $row->forceFill(['session_token' => self::SESSION])->save();

        return $row;
    }

    private function user(string $number): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->org->id, 'type' => ExtensionType::USER, 'status' => 'active',
            'extension_number' => $number, 'configuration' => [],
        ]);
    }

    /** An IVR on the DID whose digit 1 reaches extension 2002; the first inbound fetch presents the menu. */
    private function ivrOnTheDid(): IvrMenu
    {
        $menu = IvrMenu::factory()->active()->create(['organization_id' => $this->org->id, 'max_turns' => 3]);
        IvrMenuOption::create([
            'ivr_menu_id' => $menu->id, 'input_digits' => '1', 'description' => 'Two',
            'destination_type' => 'extension', 'destination_id' => $this->user('2002')->id, 'priority' => 1,
        ]);
        $this->did->update(['routing_type' => 'ivr_menu', 'routing_config' => ['ivr_menu_id' => $menu->id]]);
        $this->postJson(route('voice.route'), $this->payload(), $this->headers())->assertOk();

        return $menu;
    }

    /** @param  array<string, mixed>  $extra */
    private function pressOne(IvrMenu $menu, array $extra = [], string $query = ''): string
    {
        $url = route('voice.ivr-input', ['menu_id' => $menu->id], false).$query;

        return $this->postJson($url, $this->payload(['Digits' => '1'] + $extra), $this->headers())->assertOk()->getContent();
    }

    /** @param  array<string, mixed>  $overrides @return array<string, string> */
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'From' => '+19875550111', 'To' => $this->did->phone_number, 'Direction' => 'inbound',
            'CallSid' => self::SESSION, 'Session' => self::SESSION, 'Domain' => 'follow-on.example.com',
        ];
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['Authorization' => 'Bearer '.self::API_KEY, 'Accept' => 'application/xml'];
    }

    /** @return array<string, array{string, bool}> */
    public static function outsideOriginModes(): array
    {
        return ['outbound mode records' => ['outbound', true], 'inbound mode does not' => ['inbound', false]];
    }

    #[DataProvider('outsideOriginModes')]
    public function test_the_dial_after_an_ivr_digit_of_an_outside_origin_follows_the_outbound_mode(string $mode, bool $records): void
    {
        $this->originationRow(CallOriginationPartyType::EXTERNAL);
        $this->setRecordingMode($mode);
        $menu = $this->ivrOnTheDid();

        $xml = $this->pressOne($menu);

        $this->assertStringContainsString('<Dial', $xml);
        $this->assertSame($records, str_contains($xml, 'record='));
    }

    public function test_a_ring_group_retry_of_an_extension_origin_follows_the_internal_mode(): void
    {
        $this->originationRow(CallOriginationPartyType::EXTENSION);
        $this->setRecordingMode('internal');
        $group = RingGroup::factory()->create(['organization_id' => $this->org->id, 'strategy' => RingGroupStrategy::SEQUENTIAL, 'ring_turns' => 1]);
        foreach (['2003', '2004'] as $i => $number) {
            RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $this->user($number)->id, 'priority' => $i + 1]);
        }

        $xml = $this->postJson(
            route('voice.ring-group-callback', ['ring_group_id' => $group->id, 'attempt_number' => 1], false),
            $this->payload(['DialCallStatus' => 'no-answer']),
            $this->headers(),
        )->assertOk()->getContent();

        $this->assertStringContainsString('2004', $xml);
        $this->assertStringContainsString('record=', $xml);
    }

    /** @return array<string, array{string, bool}> */
    public static function ringGroupSpoofs(): array
    {
        return [
            'in the body' => ['body', false], 'in the query' => ['query', false],
            'row of another organization' => ['none', true],
        ];
    }

    #[DataProvider('ringGroupSpoofs')]
    public function test_a_ring_group_retry_of_an_ordinary_call_ignores_a_sent_category_and_a_foreign_row(string $where, bool $foreignRow): void
    {
        if ($foreignRow) {
            $this->originationRow(CallOriginationPartyType::EXTERNAL, Organization::factory()->create());
        }
        $this->setRecordingMode('outbound');
        $group = RingGroup::factory()->create(['organization_id' => $this->org->id, 'strategy' => RingGroupStrategy::SEQUENTIAL, 'ring_turns' => 1]);
        foreach (['2003', '2004'] as $i => $number) {
            RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $this->user($number)->id, 'priority' => $i + 1]);
        }
        $params = ['ring_group_id' => $group->id, 'attempt_number' => 1] + ($where === 'query' ? ['_call_category' => 'outbound'] : []);
        $body = $this->payload(['DialCallStatus' => 'no-answer'] + ($where === 'body' ? ['_call_category' => 'outbound'] : []));

        $xml = $this->postJson(route('voice.ring-group-callback', $params, false), $body, $this->headers())->assertOk()->getContent();

        $this->assertStringContainsString('2004', $xml);
        $this->assertStringNotContainsString('record=', $xml);
    }

    /** @return array<string, array{string}> */
    public static function spoofedCategories(): array
    {
        return ['in the body' => ['body'], 'in the query' => ['query']];
    }

    #[DataProvider('spoofedCategories')]
    public function test_a_category_sent_with_an_ordinary_inbound_call_is_ignored(string $where): void
    {
        $this->setRecordingMode('outbound');
        $menu = $this->ivrOnTheDid();

        $xml = $where === 'body'
            ? $this->pressOne($menu, ['_call_category' => 'outbound'])
            : $this->pressOne($menu, [], '&_call_category=outbound');

        $this->assertStringContainsString('<Dial', $xml);
        $this->assertStringNotContainsString('record=', $xml);
    }

    public function test_a_row_of_another_organization_does_not_set_the_category(): void
    {
        $this->originationRow(CallOriginationPartyType::EXTERNAL, Organization::factory()->create());
        $this->setRecordingMode('outbound');
        $menu = $this->ivrOnTheDid();

        $xml = $this->pressOne($menu);

        $this->assertStringContainsString('<Dial', $xml);
        $this->assertStringNotContainsString('record=', $xml);
    }

    private function cacheKey(?Organization $org = null): string
    {
        return 'callcategory:'.($org ?? $this->org)->id.':'.self::SESSION;
    }

    /** The first leg of an internal call: extension 2001 dials the IVR extension 3000, whose digit 1 reaches 2002. */
    private function internalCallToAnIvr(): IvrMenu
    {
        $menu = IvrMenu::factory()->active()->create(['organization_id' => $this->org->id, 'max_turns' => 3]);
        IvrMenuOption::create([
            'ivr_menu_id' => $menu->id, 'input_digits' => '1', 'description' => 'Two',
            'destination_type' => 'extension', 'destination_id' => $this->user('2002')->id, 'priority' => 1,
        ]);
        Extension::factory()->create([
            'organization_id' => $this->org->id, 'type' => ExtensionType::IVR, 'status' => 'active',
            'extension_number' => '3000', 'configuration' => ['ivr_id' => $menu->id],
        ]);
        $this->postJson(route('voice.route'), $this->payload(['Direction' => 'subscriber', 'From' => '2001', 'To' => '3000']), $this->headers())->assertOk();

        return $menu;
    }

    /** @return array<string, array{string, bool}> */
    public static function internalCallModes(): array
    {
        return ['internal mode records' => ['internal', true], 'inbound mode does not' => ['inbound', false]];
    }

    #[DataProvider('internalCallModes')]
    public function test_the_dial_after_an_ivr_digit_of_an_internal_call_follows_the_internal_mode(string $mode, bool $records): void
    {
        $this->setRecordingMode($mode);
        $menu = $this->internalCallToAnIvr();

        $xml = $this->pressOne($menu);

        $this->assertStringContainsString('<Dial', $xml);
        $this->assertSame($records, str_contains($xml, 'record='));
    }

    public function test_an_internal_call_stores_its_category_under_the_organization_and_session(): void
    {
        $this->internalCallToAnIvr();

        $this->assertSame('internal', Cache::get($this->cacheKey()));
    }

    public function test_a_ring_group_retry_of_an_internal_call_follows_the_internal_mode(): void
    {
        $this->setRecordingMode('internal');
        $group = RingGroup::factory()->create(['organization_id' => $this->org->id, 'strategy' => RingGroupStrategy::SEQUENTIAL, 'ring_turns' => 1]);
        foreach (['2003', '2004'] as $i => $number) {
            RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $this->user($number)->id, 'priority' => $i + 1]);
        }
        Extension::factory()->create([
            'organization_id' => $this->org->id, 'type' => ExtensionType::RING_GROUP, 'status' => 'active',
            'extension_number' => '3100', 'configuration' => ['ring_group_id' => $group->id],
        ]);
        $this->postJson(route('voice.route'), $this->payload(['Direction' => 'subscriber', 'From' => '2001', 'To' => '3100']), $this->headers())->assertOk();

        $xml = $this->postJson(
            route('voice.ring-group-callback', ['ring_group_id' => $group->id, 'attempt_number' => 1], false),
            $this->payload(['DialCallStatus' => 'no-answer']),
            $this->headers(),
        )->assertOk()->getContent();

        $this->assertStringContainsString('2004', $xml);
        $this->assertStringContainsString('record=', $xml);
    }

    public function test_the_queue_legs_of_an_internal_call_follow_the_stored_category(): void
    {
        $this->internalCallToAnIvr();
        $queue = CallQueue::factory()->create(['organization_id' => $this->org->id]);
        $call = QueueCall::factory()->create(['organization_id' => $this->org->id, 'call_queue_id' => $queue->id, 'call_id' => self::SESSION]);

        $this->assertSame('internal', app(OriginationCategoryResolver::class)->forQueueCall($call));
    }

    public function test_an_ordinary_inbound_call_stores_nothing_and_keeps_the_inbound_mode(): void
    {
        $this->setRecordingMode('outbound');
        $menu = $this->ivrOnTheDid();

        $xml = $this->pressOne($menu);

        $this->assertStringNotContainsString('record=', $xml);
        $this->assertFalse(Cache::has($this->cacheKey()));
    }

    #[DataProvider('spoofedCategories')]
    public function test_a_category_sent_on_the_first_leg_is_never_stored(string $where): void
    {
        $url = route('voice.route', [], false).($where === 'query' ? '?_call_category=internal' : '');
        $spoof = $where === 'body' ? ['_call_category' => 'internal'] : [];

        $this->postJson($url, $this->payload(['Direction' => 'outbound', 'From' => '2001', 'To' => '+19875550999'] + $spoof), $this->headers());
        $this->postJson($url, $this->payload($spoof), $this->headers());

        $this->assertFalse(Cache::has($this->cacheKey()));
    }

    public function test_a_stored_category_of_another_organization_does_not_set_the_category(): void
    {
        $other = Organization::factory()->create();
        Cache::put($this->cacheKey($other), 'internal', 600);
        $this->setRecordingMode('internal');
        $menu = $this->ivrOnTheDid();

        $xml = $this->pressOne($menu);

        $this->assertStringNotContainsString('record=', $xml);
    }

    public function test_the_click_to_call_row_wins_over_a_stored_category(): void
    {
        $this->originationRow(CallOriginationPartyType::EXTERNAL);
        Cache::put($this->cacheKey(), 'internal', 600);
        $this->setRecordingMode('outbound');
        $menu = $this->ivrOnTheDid();

        $this->assertStringContainsString('record=', $this->pressOne($menu));
    }

    public function test_a_missing_stored_category_falls_back_to_inbound_without_an_error_or_warning(): void
    {
        $this->setRecordingMode('internal');
        $menu = $this->internalCallToAnIvr();
        Cache::flush();
        Log::spy();

        $xml = $this->pressOne($menu);

        $this->assertStringContainsString('<Dial', $xml);
        $this->assertStringNotContainsString('record=', $xml);
        Log::shouldNotHaveReceived('error');
        Log::shouldNotHaveReceived('warning');
    }

    private function originationQueryCount(callable $request): int
    {
        $count = 0;
        DB::listen(function ($query) use (&$count): void {
            if (str_contains($query->sql, 'call_originations')) {
                $count++;
            }
        });
        $request();

        return $count;
    }

    public function test_a_follow_on_request_reads_call_originations_once(): void
    {
        $this->originationRow(CallOriginationPartyType::EXTERNAL);
        $menu = $this->ivrOnTheDid();

        $this->assertSame(1, $this->originationQueryCount(fn () => $this->pressOne($menu)));
    }

    public function test_a_follow_on_request_without_a_session_token_reads_no_call_originations(): void
    {
        $menu = $this->ivrOnTheDid();
        $url = route('voice.ivr-input', ['menu_id' => $menu->id], false);
        $body = $this->payload(['Digits' => '1']);
        unset($body['Session']);

        $count = $this->originationQueryCount(fn () => $this->postJson($url, $body, $this->headers())->assertOk());

        $this->assertSame(0, $count);
    }
}
