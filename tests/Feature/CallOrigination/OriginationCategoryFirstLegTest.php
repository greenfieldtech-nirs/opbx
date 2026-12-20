<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\ExtensionType;
use App\Enums\RingGroupStrategy;
use App\Enums\RoutingDestinationType;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use App\Scopes\OrganizationScope;
use App\Services\VoiceRouting\CallTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** T-063: first-leg paths that set their own category (campaign route, blind transfer) still record as before. */
final class OriginationCategoryFirstLegTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create(['organization_id' => $this->org->id, 'domain_name' => 'first-leg.example.com']);
    }

    private function setRecordingMode(string $mode): void
    {
        CloudonixSettings::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $this->org->id)
            ->update(['call_recording_mode' => $mode]);
    }

    private function user(string $number): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $this->org->id, 'type' => ExtensionType::USER, 'status' => 'active',
            'extension_number' => $number, 'configuration' => [],
        ]);
    }

    /** @return array<string, array{string, bool}> */
    public static function campaignModes(): array
    {
        return ['outbound mode records' => ['outbound', true], 'inbound mode does not' => ['inbound', false]];
    }

    #[DataProvider('campaignModes')]
    public function test_an_answered_campaign_call_is_recorded_under_the_outbound_mode(string $mode, bool $records): void
    {
        $this->setRecordingMode($mode);
        $group = RingGroup::factory()->create(['organization_id' => $this->org->id, 'strategy' => RingGroupStrategy::SEQUENTIAL, 'ring_turns' => 1]);
        RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $this->user('2003')->id, 'priority' => 1]);
        $url = URL::temporarySignedRoute('voice.campaign-route', now()->addMinutes(5), [
            'organization_id' => $this->org->id, 'type' => RoutingDestinationType::RING_GROUP->value, 'destination_id' => $group->id,
        ], absolute: false);

        $xml = $this->post($url, ['From' => '+12125550100', 'To' => '+19875550111', 'CallSid' => 'camp-1', 'Session' => 'camp-1'])->assertOk()->getContent();

        $this->assertStringContainsString('<Dial', $xml);
        $this->assertSame($records, str_contains($xml, 'record='));
    }

    /** @return array<string, array{string, bool}> */
    public static function blindTransferModes(): array
    {
        return ['internal mode records' => ['internal', true], 'inbound mode does not' => ['inbound', false]];
    }

    #[DataProvider('blindTransferModes')]
    public function test_a_blind_transferred_call_is_recorded_under_the_internal_mode(string $mode, bool $records): void
    {
        $this->setRecordingMode($mode);
        $this->user('2001');
        $this->user('2002');
        $signed = app(CallTransferService::class)->transferUrl($this->org->id, '2001', '2002');
        $path = parse_url($signed, PHP_URL_PATH).'?'.parse_url($signed, PHP_URL_QUERY);

        $xml = $this->post($path, ['CallSid' => 'xfer-1', 'Session' => 'xfer-1'])->assertOk()->getContent();

        $this->assertStringContainsString('<Dial', $xml);
        $this->assertSame($records, str_contains($xml, 'record='));
    }

    /** The session belongs to an ordinary inbound call: later legs must keep resolving to the inbound rule. */
    public function test_a_blind_transfer_stores_no_category_for_the_follow_on_legs_of_its_session(): void
    {
        $this->user('2001');
        $this->user('2002');
        $signed = app(CallTransferService::class)->transferUrl($this->org->id, '2001', '2002');
        $path = parse_url($signed, PHP_URL_PATH).'?'.parse_url($signed, PHP_URL_QUERY);

        $this->post($path, ['CallSid' => 'xfer-2', 'Session' => 'xfer-2'])->assertOk();

        $this->assertNull(Cache::get('callcategory:'.$this->org->id.':xfer-2'));
    }
}
