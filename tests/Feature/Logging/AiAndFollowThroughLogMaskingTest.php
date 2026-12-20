<?php

declare(strict_types=1);

namespace Tests\Feature\Logging;

use App\Enums\AiAssistantStatus;
use App\Enums\ExtensionType;
use App\Models\AiAssistant;
use App\Models\AiAssistantLoadBalancer;
use App\Models\AiAssistantLoadBalancerMember;
use App\Models\AutoDialerCallSession;
use App\Models\AutoDialerCampaign;
use App\Models\AutoDialerDestination;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\IvrMenu;
use App\Models\IvrMenuOption;
use App\Models\Organization;
use App\Services\VoiceRouting\Strategies\IvrRoutingStrategy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/**
 * SR-12 / SR-13: the AI voice path, the IVR digits and the follow-through callback write no full number,
 * no contact data and no signed query to a log line, at any level. Every case goes through the real route.
 */
final class AiAndFollowThroughLogMaskingTest extends TestCase
{
    use RefreshDatabase;

    private const API_KEY = 'ai-log-masking-requests-api-key-1234567890';

    private const DOMAIN = 'ai-log-masking.example.com';

    private const CALL_SID = 'CA-log-masking';

    private const CALLER = '4155550123';

    private const CALLED = '2125550188';

    private const QUERY_VALUE = '3105550142';

    private const CONTACT_PHONE = '6175550177';

    private const CONTACT_EMAIL = 'contact@example.test';

    private const ASSISTANT_NUMBER = '+12127773457';

    private Organization $org;

    /** @var array<int, array{message: string, context: array<string, mixed>}> every record, every level */
    private array $records = [];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Redis::del('ivr:call:'.self::CALL_SID);

        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->records[] = ['message' => $event->message, 'context' => $event->context];
        });

        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id, 'domain_name' => self::DOMAIN,
            'domain_requests_api_key' => self::API_KEY, 'webhook_base_url' => 'https://example.com',
        ]);
    }

    protected function tearDown(): void
    {
        Redis::del('ivr:call:'.self::CALL_SID);
        parent::tearDown();
    }

    /** @return array<string, string> */
    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.self::API_KEY, 'X-Cx-Session' => self::CALL_SID];
    }

    /** @return array<string, mixed> */
    private function contextOf(string $message): array
    {
        foreach ($this->records as $record) {
            if ($record['message'] === $message) {
                return $record['context'];
            }
        }
        $this->fail("expected a '{$message}' log record");
    }

    private function assertNoRecordHolds(string ...$values): void
    {
        $all = json_encode($this->records, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        foreach ($values as $value) {
            $this->assertStringNotContainsString($value, $all);
        }
    }

    private function sipAssistant(string $provider = 'retell'): AiAssistant
    {
        return AiAssistant::factory()->create([
            'organization_id' => $this->org->id, 'provider' => $provider, 'protocol' => 'sip',
            'configuration' => ['phone_number' => self::ASSISTANT_NUMBER], 'status' => AiAssistantStatus::ACTIVE,
        ]);
    }

    private function aiExtension(string $number, array $attributes): Extension
    {
        return Extension::factory()->create($attributes + [
            'organization_id' => $this->org->id, 'status' => 'active', 'extension_number' => $number,
        ]);
    }

    private function dial(string $extensionNumber): string
    {
        return $this->postJson(route('voice.route'), [
            'From' => self::CALLER, 'To' => $extensionNumber, 'Direction' => 'subscriber',
            'CallSid' => self::CALL_SID, 'Session' => self::CALL_SID, 'Domain' => self::DOMAIN,
        ], $this->auth() + ['Accept' => 'application/xml'])->assertOk()->getContent();
    }

    public function test_the_follow_through_callback_logs_no_number_contact_data_or_query_value(): void
    {
        $failed = $this->sipAssistant('retell');
        $next = $this->sipAssistant('vapi');
        $balancer = AiAssistantLoadBalancer::factory()->create([
            'organization_id' => $this->org->id, 'strategy' => 'priority', 'follow_through' => true,
        ]);
        foreach ([$failed, $next] as $priority => $assistant) {
            AiAssistantLoadBalancerMember::factory()->create([
                'load_balancer_id' => $balancer->id, 'ai_assistant_id' => $assistant->id,
                'priority' => $priority + 1, 'status' => 'active',
            ]);
        }
        $destination = AutoDialerDestination::factory()->create([
            'organization_id' => $this->org->id,
            'metadata' => ['phone' => self::CONTACT_PHONE, 'email' => self::CONTACT_EMAIL],
        ]);
        AutoDialerCallSession::factory()->create([
            'organization_id' => $this->org->id,
            'campaign_id' => AutoDialerCampaign::factory()->create(['organization_id' => $this->org->id])->id,
            'destination_id' => $destination->id,
            'call_id' => self::CALL_SID,
        ]);

        $this->postJson(route('voice.albs-follow-through', [
            'albs_id' => $balancer->id, 'current_assistant_id' => $failed->id, 'extra' => self::QUERY_VALUE,
        ]), [
            'CallSid' => self::CALL_SID, 'DialCallStatus' => 'busy', 'Domain' => self::DOMAIN,
            'From' => self::CALLER, 'To' => self::CALLED,
        ], $this->auth())->assertOk();

        $this->assertNoRecordHolds(
            self::CALLER, self::CALLED, self::QUERY_VALUE, self::CONTACT_PHONE, self::CONTACT_EMAIL, ltrim(self::ASSISTANT_NUMBER, '+'),
        );
        $raw = $this->contextOf('ALBS Follow Through: Raw request received');
        $this->assertArrayHasKey('request_id', $raw);
        $this->assertContains('From', $raw['input_keys']);
        $this->assertContains('extra', $raw['query_keys']);
        $this->assertSame('api/callbacks/voice/albs-follow-through', $raw['path']);
        $metadata = $this->contextOf('ALBS Follow Through: Loaded destination metadata');
        $this->assertSame(self::CALL_SID, $metadata['call_sid']);
        $this->assertArrayHasKey('request_id', $metadata);
        $this->assertEqualsCanonicalizing(['phone', 'email'], $metadata['metadata_keys']);
    }

    public function test_the_follow_through_logs_the_sip_assistant_number_masked(): void
    {
        $failed = $this->sipAssistant('retell');
        $next = $this->sipAssistant('vapi');
        $balancer = AiAssistantLoadBalancer::factory()->create([
            'organization_id' => $this->org->id, 'strategy' => 'priority', 'follow_through' => true,
        ]);
        foreach ([$failed, $next] as $priority => $assistant) {
            AiAssistantLoadBalancerMember::factory()->create([
                'load_balancer_id' => $balancer->id, 'ai_assistant_id' => $assistant->id,
                'priority' => $priority + 1, 'status' => 'active',
            ]);
        }

        $this->postJson(route('voice.albs-follow-through', ['albs_id' => $balancer->id, 'current_assistant_id' => $failed->id]), [
            'CallSid' => self::CALL_SID, 'DialCallStatus' => 'busy', 'Domain' => self::DOMAIN,
            'From' => self::CALLER, 'To' => self::CALLED,
        ], $this->auth())->assertOk();

        $this->assertSame('***3457', $this->contextOf('ALBS Follow Through: Routing to SIP assistant')['phone_number']);
    }

    public function test_a_websocket_assistant_extension_logs_the_caller_masked(): void
    {
        $assistant = AiAssistant::factory()->create([
            'organization_id' => $this->org->id, 'provider' => 'dograh-oss', 'protocol' => 'websocket',
            'configuration' => ['websocket_endpoint' => 'wss://oss.example.com/dograh/stream', 'agent_uuid' => 'agent-uuid-789'],
            'status' => AiAssistantStatus::ACTIVE,
        ]);
        $this->aiExtension('3002', [
            'type' => ExtensionType::AI_ASSISTANT, 'ai_assistant_id' => $assistant->id,
            'configuration' => ['ai_assistant_id' => $assistant->id],
        ]);

        $this->dial('3002');

        $context = $this->contextOf('Routing to WebSocket AI provider');
        $this->assertSame('***0123', $context['from']);
        $this->assertSame('3002', $context['to']);
        $this->assertSame(self::CALL_SID, $context['call_sid']);
        $this->assertNoRecordHolds(self::CALLER);
    }

    public function test_a_sip_assistant_extension_logs_its_number_masked(): void
    {
        $assistant = $this->sipAssistant();
        $this->aiExtension('3003', [
            'type' => ExtensionType::AI_ASSISTANT, 'ai_assistant_id' => $assistant->id,
            'configuration' => ['ai_assistant_id' => $assistant->id],
        ]);

        $this->dial('3003');

        $context = $this->contextOf('Routing to SIP AI provider');
        $this->assertSame('***3457', $context['phone_number']);
        $this->assertSame($assistant->id, $context['ai_assistant_id']);
        $this->assertNoRecordHolds(ltrim(self::ASSISTANT_NUMBER, '+'));
    }

    public function test_a_sip_assistant_on_a_balancer_logs_its_number_masked(): void
    {
        $assistant = $this->sipAssistant();
        $balancer = AiAssistantLoadBalancer::factory()->create(['organization_id' => $this->org->id, 'strategy' => 'priority']);
        AiAssistantLoadBalancerMember::factory()->create([
            'load_balancer_id' => $balancer->id, 'ai_assistant_id' => $assistant->id, 'priority' => 1, 'status' => 'active',
        ]);
        $this->aiExtension('3004', [
            'type' => ExtensionType::AI_LOAD_BALANCER, 'configuration' => ['ai_load_balancer_id' => $balancer->id],
        ]);

        $this->dial('3004');

        $this->assertSame('***3457', $this->contextOf('AiLoadBalancerRoutingStrategy: Routing to SIP AI provider')['phone_number']);
        $this->assertNoRecordHolds(ltrim(self::ASSISTANT_NUMBER, '+'));
    }

    private function ivrInput(string $digits): void
    {
        $menu = IvrMenu::factory()->active()->create([
            'organization_id' => $this->org->id, 'max_turns' => 3, 'tts_text' => 'Press one', 'failover_destination_type' => 'unavailable',
        ]);
        $presenting = Request::create('/voice/ivr', 'POST', [
            'CallSid' => self::CALL_SID, 'From' => self::CALLER, 'To' => self::CALLED, '_organization_id' => $this->org->id,
        ]);
        app(IvrRoutingStrategy::class)->route($presenting, new DidNumber, ['ivr_menu' => $menu]);

        $this->postJson(route('voice.ivr-input', ['menu_id' => $menu->id]), [
            'CallSid' => self::CALL_SID, 'From' => self::CALLER, 'To' => self::CALLED, 'Domain' => self::DOMAIN, 'Digits' => $digits,
        ], $this->auth())->assertOk();
    }

    public function test_ten_typed_digits_are_logged_masked_at_every_level(): void
    {
        $this->ivrInput('4155550199');

        $this->assertNoRecordHolds('4155550199');
        $this->assertSame('***0199', $this->contextOf('IvrRoutingService: Processing DTMF input')['digits']);
        $this->assertSame('***0199', $this->contextOf('IvrRoutingService: Invalid option selected')['digits']);
        $this->assertSame('***0199', $this->contextOf('IvrRoutingService: Option lookup result')['digits']);
    }

    public function test_a_four_digit_entry_appears_in_no_log_record(): void
    {
        $this->ivrInput('4821');

        $this->assertNoRecordHolds('4821');
    }

    public function test_a_valid_single_digit_option_is_logged_readable(): void
    {
        $menu = IvrMenu::factory()->active()->create([
            'organization_id' => $this->org->id, 'max_turns' => 3, 'tts_text' => 'Press one', 'failover_destination_type' => 'unavailable',
        ]);
        IvrMenuOption::create([
            'ivr_menu_id' => $menu->id, 'input_digits' => '1', 'destination_type' => 'unavailable', 'destination_id' => 0, 'priority' => 1,
        ]);
        $presenting = Request::create('/voice/ivr', 'POST', [
            'CallSid' => self::CALL_SID, 'From' => self::CALLER, 'To' => self::CALLED, '_organization_id' => $this->org->id,
        ]);
        app(IvrRoutingStrategy::class)->route($presenting, new DidNumber, ['ivr_menu' => $menu]);

        $this->postJson(route('voice.ivr-input', ['menu_id' => $menu->id]), [
            'CallSid' => self::CALL_SID, 'From' => self::CALLER, 'To' => self::CALLED, 'Domain' => self::DOMAIN, 'Digits' => '1',
        ], $this->auth())->assertOk();

        $this->assertSame('1', $this->contextOf('IvrRoutingService: Valid option selected')['digits']);
    }

    public function test_one_typed_digit_is_logged_unchanged(): void
    {
        $this->ivrInput('9');

        $this->assertSame('9', $this->contextOf('IvrRoutingService: Processing DTMF input')['digits']);
        $this->assertSame('9', $this->contextOf('IvrRoutingService: Invalid option selected')['digits']);
    }
}
