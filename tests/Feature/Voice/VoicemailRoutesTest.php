<?php

declare(strict_types=1);

namespace Tests\Feature\Voice;

use App\Enums\ExtensionType;
use App\Enums\RingGroupFallbackAction;
use App\Enums\RingGroupStrategy;
use App\Enums\VoicemailStatus;
use App\Models\BusinessHoursSchedule;
use App\Models\CallOrigination;
use App\Models\CallQueue;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\IvrMenu;
use App\Models\IvrMenuOption;
use App\Models\Organization;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use App\Models\User;
use App\Models\VoicemailMessage;
use App\Scopes\OrganizationScope;
use App\Services\VoiceRouting\CallTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use SimpleXMLElement;
use Tests\Feature\CallOrigination\Support\FakesCloudonixOrigination;
use Tests\TestCase;

/**
 * T-116 (S-021 criteria 1-3): every route to extension 1005, from the first webhook to the
 * message in its mailbox, and the three dials that must not reach voicemail.
 */
final class VoicemailRoutesTest extends TestCase
{
    use FakesCloudonixOrigination;
    use RefreshDatabase;

    private const BASE_URL = 'https://opbx.example.com';

    private const CALLER = '+12025550100';

    private const NUMBER = '+12025550111';

    private CloudonixSettings $settings;

    private Extension $colleague;

    private Extension $mailbox;

    private string $call;

    /** @var array<string, mixed> what the faked queue worker answers */
    private array $acd = ['action' => 'overflow', 'position' => 1];

    /** @var list<string> warnings and worse; no route may log one */
    private array $problems = [];

    protected function assertPostConditions(): void
    {
        $this->assertSame([], $this->problems);
    }

    protected function setUp(): void
    {
        parent::setUp();
        Log::listen(function (MessageLogged $event): void {
            if (! in_array($event->level, ['debug', 'info', 'notice'], true)) {
                $this->problems[] = $event->level.': '.$event->message;
            }
        });
        Cache::flush();
        Storage::fake('recordings');
        // IVR state in Redis outlives a test and is keyed by the call id.
        $this->call = 'CA-routes-'.uniqid();
        Http::preventStrayRequests();
        Http::fake([
            'http://acd-worker:8084/*' => fn () => Http::response($this->acd),
            'https://api.cloudonix.io/recordings/*' => fn () => Http::response('audio'),
            '*/calls/*/application' => Http::response(['token' => self::PROVIDER_TOKEN]),
        ]);
        config(['queue.connections.redis' => ['driver' => 'sync']]);

        $this->org = Organization::factory()->create(['status' => 'active']);
        $this->settings = $this->settingsFor($this->org, self::DOMAIN);
        $this->colleague = $this->extension('1001');
        $this->mailbox = $this->extension('1005', ['voicemail_enabled' => true]);
    }

    public function test_phone_number(): void
    {
        $this->number('extension', ['extension_id' => $this->mailbox->id]);

        $this->assertLandsInMailbox($this->inbound(), $this->mailbox);
    }

    public function test_business_hours(): void
    {
        // Bypass: seeding the days reads the schedule back with nobody signed in.
        $schedule = OrganizationScope::bypass(fn () => BusinessHoursSchedule::factory()->create([
            'organization_id' => $this->org->id,
            'timezone' => 'UTC',
            'open_hours_action' => ['target_id' => "ext-{$this->colleague->id}"],
            'closed_hours_action' => ['target_id' => "ext-{$this->mailbox->id}"],
        ]));
        $this->number('business_hours', ['business_hours_schedule_id' => $schedule->id]);
        $this->travelTo('2026-12-26 12:00:00'); // a Saturday: closed

        $this->assertLandsInMailbox($this->inbound(), $this->mailbox);
    }

    public function test_menu_key(): void
    {
        $menu = $this->menu();
        IvrMenuOption::create([
            'ivr_menu_id' => $menu->id, 'input_digits' => '1', 'destination_type' => 'extension',
            'destination_id' => $this->mailbox->id, 'priority' => 1,
        ]);

        $this->assertLandsInMailbox($this->press($menu, '1'), $this->mailbox);
    }

    public function test_menu_failover(): void
    {
        $menu = $this->menu(['max_turns' => 1, 'failover_destination_type' => 'extension', 'failover_destination_id' => $this->mailbox->id]);

        $this->assertLandsInMailbox($this->press($menu, ''), $this->mailbox);
    }

    public function test_ring_group_fallback(): void
    {
        $this->number('ring_group', ['ring_group_id' => $this->ringGroup($this->colleague, [
            'fallback_action' => RingGroupFallbackAction::EXTENSION, 'fallback_extension_id' => $this->mailbox->id,
        ])->id]);

        $member = $this->inbound();
        $this->assertStringNotContainsString('voicemail-', $member->asXML());

        $this->assertLandsInMailbox($this->unanswered($member), $this->mailbox);
    }

    public function test_queue_no_answer(): void
    {
        $this->queueNumber(['fallback_action' => RingGroupFallbackAction::EXTENSION, 'fallback_extension_id' => $this->mailbox->id]);

        $hold = $this->inbound();

        $this->assertLandsInMailbox($this->poll($hold), $this->mailbox);
    }

    public function test_a_colleagues_call(): void
    {
        $cxml = $this->voice('/api/voice/route', ['From' => '1001', 'To' => '1005', 'Direction' => 'subscriber']);

        $this->assertLandsInMailbox($cxml, $this->mailbox, from: '1001');
    }

    public function test_click_to_call_destination(): void
    {
        $this->originate($this->grantedToken(), ['origin' => '1001', 'destination' => '1005'])->assertSuccessful();
        [$placed] = $this->providerRequests();
        $this->flushHeaders(); // Cloudonix does not send the API token

        // The origin answered: Cloudonix fetches the connect URL the placement gave it.
        $cxml = $this->xml($this->postJson($this->path($placed['url']), [
            'Session' => self::PROVIDER_TOKEN, 'CallSid' => self::PROVIDER_TOKEN, 'Domain' => self::DOMAIN,
        ])->assertOk()->getContent());

        $this->assertLandsInMailbox($cxml, $this->mailbox, from: '1001', session: self::PROVIDER_TOKEN);
    }

    public function test_blind_transfer(): void
    {
        $url = app(CallTransferService::class)->transferUrl($this->org->id, '1001', '1005');

        $cxml = $this->xml($this->post($this->path($url), ['Session' => $this->call])->assertOk()->getContent());

        $this->assertLandsInMailbox($cxml, $this->mailbox);
    }

    public function test_no_voicemail_for_a_ring_group_member(): void
    {
        $this->number('ring_group', ['ring_group_id' => $this->ringGroup($this->mailbox)->id]);

        $member = $this->inbound();
        $this->assertSame('1005', (string) $member->Dial->Number);
        $this->assertStringNotContainsString('voicemail-', $member->asXML());

        $this->assertNoVoicemail($this->unanswered($member));
    }

    public function test_no_voicemail_for_a_queue_agent(): void
    {
        $this->acd = ['action' => 'dial', 'position' => 1, 'agents' => [
            ['userId' => (string) $this->mailbox->user_id, 'extensionNumber' => '1005'],
        ]];
        $this->queueNumber();

        $offer = $this->poll($this->inbound());
        $this->assertSame('1005', (string) $offer->Dial->Number);
        $this->assertStringNotContainsString('voicemail-', $offer->asXML());

        $this->assertNoVoicemail($this->unanswered($offer));
    }

    public function test_no_voicemail_for_a_click_to_call_origin(): void
    {
        $this->originate($this->grantedToken(), ['origin' => '1005', 'destination' => '1001'])->assertSuccessful();
        [$placed] = $this->providerRequests();
        $this->assertSame('1005', $placed['destination']);
        $this->assertStringNotContainsString('voicemail-', json_encode($placed->data()));

        $call = CallOrigination::withoutGlobalScopes()->sole();
        $this->postStatus($call, ['token' => self::PROVIDER_TOKEN, 'status' => 'no-answer'])->assertNoContent();

        $this->assertSame('no_answer', $call->fresh()->outcome?->value);
        $this->assertSame(0, VoicemailMessage::withoutGlobalScopes()->count());
    }

    public function test_a_call_between_two_organizations_lands_in_the_called_one(): void
    {
        // Both organizations have a 1005 with voicemail; the first one calls the second one's number.
        $callingOrg = $this->org;
        $this->number('extension', ['extension_id' => $this->mailbox->id], '+12025550122');
        $this->org = Organization::factory()->create(['status' => 'active']);
        $this->settings = $this->settingsFor($this->org, 'called.example.com');
        $called = $this->extension('1005', ['voicemail_enabled' => true]);
        $this->number('extension', ['extension_id' => $called->id]);

        $this->assertLandsInMailbox($this->inbound('+12025550122'), $called, from: '+12025550122');

        $this->assertSame(0, VoicemailMessage::withoutGlobalScopes()->where('organization_id', $callingOrg->id)->count());
    }

    // The common tail.

    private function assertLandsInMailbox(
        SimpleXMLElement $cxml,
        Extension $mailbox,
        string $from = self::CALLER,
        ?string $session = null,
    ): void {
        $session ??= $this->call;
        $this->assertSame('1005', (string) $cxml->Dial->Number, $cxml->asXML());
        $this->assertStringStartsWith(self::BASE_URL.'/api/callbacks/voice/voicemail-dial-result?', (string) $cxml->Dial['action']);

        $greeting = $this->unanswered($cxml, $from, $session);
        $this->assertNotEmpty((string) $greeting->Say);
        $record = (string) $greeting->Record['action'];
        $this->assertNotEmpty($record, $greeting->asXML());

        config(['queue.default' => 'database']);
        $notice = [
            'CallSid' => $this->call, 'Session' => $session, 'RecordingStatus' => 'completed',
            'RecordingUrl' => 'https://api.cloudonix.io/recordings/RE-1', 'RecordingDuration' => '10',
        ];
        $this->postJson($this->path($record).'&'.http_build_query($notice), $notice)->assertOk();
        $this->artisan('queue:work', ['--once' => true, '--sleep' => 0])->assertSuccessful();

        $message = VoicemailMessage::withoutGlobalScopes()->sole();
        $this->assertSame(
            [$mailbox->organization_id, $mailbox->id, $mailbox->user_id, $from, VoicemailStatus::AVAILABLE],
            [$message->organization_id, $message->extension_id, $message->left_for_user_id, $message->caller_number, $message->status],
        );
        Storage::disk('recordings')->assertExists($message->storage_path);

        $this->actingAs(User::withoutGlobalScopes()->findOrFail($mailbox->user_id), 'sanctum')
            ->getJson('/api/v1/voicemail-messages')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $message->id);
    }

    private function assertNoVoicemail(SimpleXMLElement $after): void
    {
        $this->assertStringNotContainsString('voicemail-', $after->asXML());
        $this->assertCount(0, $after->Record);
        $this->assertSame(0, VoicemailMessage::withoutGlobalScopes()->count());
    }

    // Webhooks.

    /** Nobody took the <Dial>: post its result to its action. */
    private function unanswered(SimpleXMLElement $cxml, string $from = self::CALLER, ?string $session = null): SimpleXMLElement
    {
        $session ??= $this->call;

        return $this->voice((string) $cxml->Dial['action'], [
            'From' => $from, 'To' => self::NUMBER, 'Session' => $session, 'CallSid' => $session,
            'CallStatus' => 'no-answer', 'DialCallStatus' => 'no-answer', 'DialMediaDuration' => 0,
        ]);
    }

    private function inbound(string $from = self::CALLER): SimpleXMLElement
    {
        return $this->voice('/api/voice/route', ['From' => $from, 'To' => self::NUMBER, 'Direction' => 'inbound']);
    }

    /** The number routed to a menu, the first webhook, then the caller's key ('' is silence). */
    private function press(IvrMenu $menu, string $digits): SimpleXMLElement
    {
        $this->number('ivr_menu', ['ivr_menu_id' => $menu->id]);
        $prompt = $this->inbound();

        return $this->voice((string) $prompt->Gather['action'], [
            'From' => self::CALLER, 'To' => self::NUMBER, 'Digits' => $digits,
        ]);
    }

    private function poll(SimpleXMLElement $hold): SimpleXMLElement
    {
        preg_match('#https?://[^<"]*queue-poll[^<"]*#', $hold->asXML(), $url);
        $this->assertNotEmpty($url, $hold->asXML());

        return $this->voice(html_entity_decode($url[0]), [
            'From' => self::CALLER, 'To' => self::NUMBER, 'CallStatus' => 'in-progress',
        ]);
    }

    /** @param  array<string, mixed>  $body */
    private function voice(string $url, array $body): SimpleXMLElement
    {
        return $this->xml($this->postJson(
            $this->path($url),
            $body + ['Domain' => $this->settings->domain_name, 'Session' => $this->call, 'CallSid' => $this->call],
            ['Authorization' => 'Bearer '.$this->settings->domain_requests_api_key],
        )->assertOk()->getContent());
    }

    private function xml(string $content): SimpleXMLElement
    {
        return new SimpleXMLElement($content);
    }

    private function path(string $url): string
    {
        $parts = parse_url($url);

        return $parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    // Fixtures.

    private function settingsFor(Organization $org, string $domain): CloudonixSettings
    {
        return CloudonixSettings::factory()->create([
            'organization_id' => $org->id, 'domain_name' => $domain, 'webhook_base_url' => self::BASE_URL,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function extension(string $number, array $attributes = []): Extension
    {
        return Extension::factory()->create($attributes + [
            'organization_id' => $this->org->id,
            'user_id' => User::factory()->create(['organization_id' => $this->org->id])->id,
            'type' => ExtensionType::USER,
            'status' => 'active',
            'extension_number' => $number,
            'configuration' => [],
        ]);
    }

    /** @param  array<string, mixed>  $config */
    private function number(string $type, array $config, string $number = self::NUMBER): void
    {
        DidNumber::factory()->create([
            'organization_id' => $this->org->id, 'phone_number' => $number, 'status' => 'active',
            'routing_type' => $type, 'routing_config' => $config,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function menu(array $attributes = []): IvrMenu
    {
        return IvrMenu::factory()->active()->create($attributes + [
            'organization_id' => $this->org->id, 'max_turns' => 3, 'tts_text' => 'Press one',
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function ringGroup(Extension $member, array $attributes = []): RingGroup
    {
        $group = RingGroup::factory()->create($attributes + [
            'organization_id' => $this->org->id, 'status' => 'active', 'strategy' => RingGroupStrategy::SEQUENTIAL,
            'ring_turns' => 1, 'fallback_action' => RingGroupFallbackAction::HANGUP,
        ]);
        RingGroupMember::create(['ring_group_id' => $group->id, 'extension_id' => $member->id, 'priority' => 1]);

        return $group;
    }

    /** @param  array<string, mixed>  $attributes */
    private function queueNumber(array $attributes = []): void
    {
        $queue = CallQueue::factory()->create($attributes + ['organization_id' => $this->org->id]);
        $this->number('call_queue', ['call_queue_id' => $queue->id]);
    }
}
