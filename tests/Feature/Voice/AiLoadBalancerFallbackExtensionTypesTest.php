<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\ExtensionType;
use App\Enums\RingGroupFallbackAction;
use App\Enums\UserStatus;
use App\Models\AiAssistant;
use App\Models\AiAssistantLoadBalancer;
use App\Models\CallQueue;
use App\Models\CloudonixSettings;
use App\Models\ConferenceRoom;
use App\Models\Extension;
use App\Models\IvrMenu;
use App\Models\Organization;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** T-068c: a load balancer whose fallback is an extension of type RING_GROUP, IVR, QUEUE or CONFERENCE reaches it. */
class AiLoadBalancerFallbackExtensionTypesTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'albs-ext-types-requests-api-key-1234567890';

    private const DOMAIN = 'albs-ext-types.example.com';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::fake(['http://acd-worker:8084/*' => Http::response(['position' => 1], 200)]);
        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id, 'domain_name' => self::DOMAIN,
            'domain_requests_api_key' => self::API_KEY, 'webhook_base_url' => 'https://example.com',
        ]);
    }

    /** @return array<string, array{0: ExtensionType, 1: string}> */
    public static function reachableTypes(): array
    {
        return [
            'ring group' => [ExtensionType::RING_GROUP, '<Number>1005</Number>'],
            'ivr' => [ExtensionType::IVR, '<Gather'],
            'queue' => [ExtensionType::QUEUE, 'queue-poll'],
            'conference' => [ExtensionType::CONFERENCE, '<Conference'],
        ];
    }

    #[DataProvider('reachableTypes')]
    public function test_a_balancer_fallback_extension_reaches_its_destination(ExtensionType $type, string $expected): void
    {
        $this->balancerFallingBackTo($this->targetExtension('4001', $type), '3001');

        $xml = $this->dial('3001');

        $this->assertStringContainsString($expected, $xml);
        $this->assertStringNotContainsString('not found', $xml);
    }

    /** @return array<string, array{0: ExtensionType}> */
    public static function unchangedTypes(): array
    {
        return [
            'user' => [ExtensionType::USER],
            'forward' => [ExtensionType::FORWARD],
            'ai assistant' => [ExtensionType::AI_ASSISTANT],
        ];
    }

    #[DataProvider('unchangedTypes')]
    public function test_other_fallback_extension_types_answer_what_dialing_them_directly_answers(ExtensionType $type): void
    {
        $target = $this->targetExtension('4001', $type);
        $this->balancerFallingBackTo($target, '3001');

        $this->assertSame($this->dial('4001'), $this->dial('3001'));
    }

    public function test_a_balancer_and_a_ring_group_falling_back_to_each_other_end_in_a_hangup_without_errors(): void
    {
        $group = RingGroup::factory()->sequential()->create([
            'organization_id' => $this->org->id, 'ring_turns' => 1,
            'fallback_action' => RingGroupFallbackAction::AI_LOAD_BALANCER,
        ]);
        $groupExtension = $this->extension('4001', ExtensionType::RING_GROUP, ['ring_group_id' => $group->id]);
        $balancer = $this->balancerFallingBackTo($groupExtension, '3001');
        $group->update(['fallback_ai_load_balancer_id' => $balancer->id]);
        $logged = $this->captureLogs();

        $xml = $this->dial('3001');

        $this->assertStringContainsString('<Hangup', $xml);
        $this->assertStringNotContainsString('<Dial', $xml);
        $this->assertNotContains('error', array_column($logged->getArrayCopy(), 0));
    }

    public function test_an_inactive_fallback_extension_still_hangs_up(): void
    {
        $target = $this->targetExtension('4001', ExtensionType::IVR);
        $target->update(['status' => UserStatus::INACTIVE]);
        $this->balancerFallingBackTo($target, '3001');

        $xml = $this->dial('3001');

        $this->assertStringContainsString('<Hangup', $xml);
    }

    private function balancerFallingBackTo(Extension $fallback, string $balancerNumber): AiAssistantLoadBalancer
    {
        $balancer = AiAssistantLoadBalancer::factory()->create([
            'organization_id' => $this->org->id,
            'fallback_action' => RingGroupFallbackAction::EXTENSION,
            'fallback_extension_id' => $fallback->id,
        ]);
        $this->extension($balancerNumber, ExtensionType::AI_LOAD_BALANCER, ['ai_load_balancer_id' => $balancer->id]);

        return $balancer;
    }

    private function targetExtension(string $number, ExtensionType $type): Extension
    {
        $config = match ($type) {
            ExtensionType::RING_GROUP => ['ring_group_id' => $this->groupWithUser('1005')->id],
            ExtensionType::IVR => ['ivr_menu_id' => IvrMenu::factory()->active()->create(['organization_id' => $this->org->id])->id],
            ExtensionType::QUEUE => ['call_queue_id' => CallQueue::factory()->create(['organization_id' => $this->org->id])->id],
            ExtensionType::CONFERENCE => ['conference_room_id' => ConferenceRoom::factory()->create(['organization_id' => $this->org->id])->id],
            ExtensionType::FORWARD => ['forward_to' => '1002'],
            ExtensionType::AI_ASSISTANT => ['ai_assistant_id' => AiAssistant::factory()->inactive()->create(['organization_id' => $this->org->id])->id],
            default => [],
        };

        return $this->extension($number, $type, $config);
    }

    private function groupWithUser(string $userNumber): RingGroup
    {
        $group = RingGroup::factory()->sequential()->create(['organization_id' => $this->org->id, 'ring_turns' => 1]);
        $user = $this->extension($userNumber, ExtensionType::USER);
        RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $user->id, 'priority' => 1]);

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

    /** A subscriber dials the extension number through the real voice webhook. */
    private function dial(string $extensionNumber): string
    {
        return $this->postJson(route('voice.route'), [
            'From' => '60000', 'To' => $extensionNumber, 'Direction' => 'subscriber',
            'CallSid' => 'albs-ext-call', 'Session' => 'albs-ext-call', 'Domain' => self::DOMAIN,
        ], ['Authorization' => 'Bearer '.self::API_KEY, 'Accept' => 'application/xml'])
            ->assertOk()->getContent();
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
