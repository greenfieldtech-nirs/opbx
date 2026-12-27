<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\CallOriginationPartyType;
use App\Http\Controllers\Voice\QueueConferenceController;
use App\Models\CallOrigination;
use App\Models\CallQueue;
use App\Models\CallTrackingCampaign;
use App\Models\CallTrackingNumber;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Models\QueueCall;
use App\Scopes\OrganizationScope;
use App\Services\CallQueue\QueueDialOfferService;
use App\Services\VoiceRouting\Strategies\CallTrackingRoutingStrategy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** T-063 step 2: the queue and call-tracking legs follow the call's own category, not a fixed inbound one. */
final class OriginationCategoryQueueAndTrackingTest extends TestCase
{
    use RefreshDatabase;

    private const SESSION = 'queue-leg-session-1';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create(['organization_id' => $this->org->id, 'domain_name' => 'queue-leg.example.com']);
    }

    private function setRecordingMode(string $mode): void
    {
        CloudonixSettings::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $this->org->id)
            ->update(['call_recording_mode' => $mode]);
    }

    private function outsideOriginRow(): void
    {
        $row = CallOrigination::factory()->connected()->create([
            'organization_id' => $this->org->id,
            'origin_type' => CallOriginationPartyType::EXTERNAL,
            'origin' => '+12025550123',
            'destination' => '500',
        ]);
        $row->forceFill(['session_token' => self::SESSION])->save();
    }

    /** @return array<string, array{bool, string, bool}> */
    public static function categoriesAndModes(): array
    {
        return [
            'outside origin, outbound mode records' => [true, 'outbound', true],
            'outside origin, inbound mode does not' => [true, 'inbound', false],
            'ordinary call, inbound mode records' => [false, 'inbound', true],
            'ordinary call, outbound mode does not' => [false, 'outbound', false],
        ];
    }

    /** @return array{0: CallQueue, 1: QueueCall} */
    private function queuedCall(bool $withOriginationRow, string $mode): array
    {
        if ($withOriginationRow) {
            $this->outsideOriginRow();
        }
        $this->setRecordingMode($mode);
        $queue = CallQueue::factory()->create(['organization_id' => $this->org->id, 'moh_recording_id' => null]);
        $call = QueueCall::factory()->create(['organization_id' => $this->org->id, 'call_queue_id' => $queue->id, 'call_id' => self::SESSION]);

        return [$queue, $call];
    }

    #[DataProvider('categoriesAndModes')]
    public function test_the_agent_offer_leg_follows_the_calls_category(bool $withRow, string $mode, bool $records): void
    {
        [$queue, $call] = $this->queuedCall($withRow, $mode);

        $xml = app(QueueDialOfferService::class)
            ->buildDialResponse(Request::create('/x', 'POST'), $queue, $call, [['userId' => '1', 'extensionNumber' => '2010']])
            ->getContent();

        $this->assertStringContainsString('<Dial', $xml);
        $this->assertStringEndsWith('</Dial><Pause length="3"/><Hangup/></Response>', trim(preg_replace('/>\s+</', '><', $xml)));
        $this->assertSame($records, str_contains($xml, 'record='));
    }

    #[DataProvider('categoriesAndModes')]
    public function test_the_caller_conference_join_follows_the_calls_category(bool $withRow, string $mode, bool $records): void
    {
        [$queue, $call] = $this->queuedCall($withRow, $mode);

        $xml = app(QueueConferenceController::class)->joinResponse($queue, $call)->getContent();

        $this->assertStringContainsString('<Conference', $xml);
        $this->assertSame($records, str_contains($xml, 'record'));
    }

    /** @return array<string, array{string|null, string, bool}> */
    public static function trackingCategories(): array
    {
        return [
            'outbound category, outbound mode records' => ['outbound', 'outbound', true],
            'outbound category, inbound mode does not' => ['outbound', 'inbound', false],
            'no category, inbound mode records' => [null, 'inbound', true],
            'no category, outbound mode does not' => [null, 'outbound', false],
        ];
    }

    #[DataProvider('trackingCategories')]
    public function test_the_forward_dial_of_a_call_tracking_number_follows_the_request_category(?string $category, string $mode, bool $records): void
    {
        $this->setRecordingMode($mode);
        OutboundWhitelist::factory()->create([
            'organization_id' => $this->org->id, 'destination_country' => 'US', 'destination_prefix' => null,
            'outbound_trunk_name' => 'trunk-us', 'status' => 'active',
        ]);
        $did = DidNumber::factory()->create([
            'organization_id' => $this->org->id, 'phone_number' => '+12125550100', 'status' => 'active', 'routing_type' => 'call_tracking',
        ]);
        $campaign = CallTrackingCampaign::factory()->forwardTo('+12025550123')->create(['organization_id' => $this->org->id]);
        CallTrackingNumber::factory()->create([
            'organization_id' => $this->org->id, 'call_tracking_campaign_id' => $campaign->id, 'did_number_id' => $did->id,
        ]);
        $request = Request::create('/x', 'POST', $category === null ? [] : ['_call_category' => $category]);

        $xml = app(CallTrackingRoutingStrategy::class)->route($request, $did, [])->getContent();

        $this->assertStringContainsString('<Number>+12025550123</Number>', $xml);
        $this->assertSame($records, str_contains($xml, 'record='));
    }
}
