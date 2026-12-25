<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\ExtensionType;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\RingGroup;
use App\Models\RingGroupMember;
use App\Models\User;
use App\Services\VoiceRouting\CallTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\DataProvider;
use SimpleXMLElement;
use Tests\TestCase;

/**
 * A blind transfer nobody answers comes back to the extension that made it, once.
 */
final class TransferNoAnswerTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URL = 'https://opbx.example.com';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->create(['status' => 'active']);
        CloudonixSettings::factory()->create([
            'organization_id' => $this->org->id,
            'domain_name' => 'transfer.example.com',
            'webhook_base_url' => self::BASE_URL,
        ]);

        $this->userExtension($this->org, '1006');
        $this->userExtension($this->org, '1007');
    }

    private function userExtension(Organization $org, string $number): Extension
    {
        return Extension::factory()->create([
            'organization_id' => $org->id,
            'user_id' => User::factory()->create(['organization_id' => $org->id])->id,
            'type' => ExtensionType::USER,
            'status' => 'active',
            'extension_number' => $number,
        ]);
    }

    private function fetch(string $url, array $body = []): SimpleXMLElement
    {
        $response = $this->post(substr($url, strlen(self::BASE_URL)), $body + ['Session' => 'sess-tok'])->assertOk();

        return new SimpleXMLElement($response->getContent());
    }

    private function transferTo(string $to): SimpleXMLElement
    {
        return $this->fetch(app(CallTransferService::class)->transferUrl($this->org->id, '1006', $to));
    }

    private function actionOf(SimpleXMLElement $cxml): string
    {
        return (string) $cxml->Dial['action'];
    }

    /** @return array<int, string> */
    private function verbs(SimpleXMLElement $cxml): array
    {
        $verbs = [];
        foreach ($cxml->children() as $verb) {
            $verbs[] = $verb->getName();
        }

        return $verbs;
    }

    public function test_a_single_target_transfer_dial_reports_to_a_signed_action(): void
    {
        $cxml = $this->transferTo('1007');

        $this->assertSame(['Dial', 'Pause', 'Hangup'], $this->verbs($cxml));
        $this->assertSame('1007', (string) $cxml->Dial->Number);
        $this->assertStringStartsWith(self::BASE_URL.'/api/callbacks/voice/transfer-result?', $this->actionOf($cxml));
    }

    public function test_an_answered_call_is_hung_up(): void
    {
        $action = $this->actionOf($this->transferTo('1007'));

        $cxml = $this->fetch($action, ['DialCallStatus' => 'completed', 'DialMediaDuration' => '42']);

        $this->assertSame(['Hangup'], $this->verbs($cxml));
    }

    /** @return array<string, array{array<string, string>}> */
    public static function unansweredResults(): array
    {
        return [
            'no answer' => [['DialCallStatus' => 'no-answer']],
            'busy' => [['DialCallStatus' => 'busy']],
            'failed' => [['DialCallStatus' => 'failed']],
            'canceled' => [['DialCallStatus' => 'canceled']],
            'completed without media' => [['DialCallStatus' => 'completed', 'DialMediaDuration' => '0']],
            'status in CallStatus only' => [['CallStatus' => 'busy']],
        ];
    }

    #[DataProvider('unansweredResults')]
    public function test_an_unanswered_transfer_rings_the_transferring_extension(array $result): void
    {
        $cxml = $this->fetch($this->actionOf($this->transferTo('1007')), $result);

        $this->assertSame(['Say', 'Dial', 'Pause', 'Hangup'], $this->verbs($cxml));
        $this->assertSame('1006', (string) $cxml->Dial->Number);
        $this->assertSame('30', (string) $cxml->Dial['timeout']);
    }

    public function test_the_return_leg_is_recorded_and_credited_like_an_internal_call(): void
    {
        CloudonixSettings::withoutGlobalScopes()->where('organization_id', $this->org->id)->firstOrFail()
            ->update(['call_recording_mode' => 'internal']);
        $action = $this->actionOf($this->transferTo('1007'));
        Redis::del("cdr:answerer:{$this->org->id}:sess-tok");

        $cxml = $this->fetch($action, ['DialCallStatus' => 'no-answer']);

        $this->assertSame('record-from-answer', (string) $cxml->Dial['record']);
        $this->assertSame('1006', Redis::get("cdr:answerer:{$this->org->id}:sess-tok"));
    }

    public function test_no_answer_on_the_way_back_ends_the_call_with_a_message(): void
    {
        $back = $this->fetch($this->actionOf($this->transferTo('1007')), ['DialCallStatus' => 'no-answer']);

        $cxml = $this->fetch($this->actionOf($back), ['DialCallStatus' => 'no-answer']);

        $this->assertSame(['Say', 'Hangup'], $this->verbs($cxml));
    }

    public function test_the_transferring_extension_is_looked_up_in_its_own_organization_only(): void
    {
        $action = $this->actionOf($this->transferTo('1007'));
        Extension::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('extension_number', '1006')->delete();
        $this->userExtension(Organization::factory()->create(['status' => 'active']), '1006');

        $cxml = $this->fetch($action, ['DialCallStatus' => 'no-answer']);

        $this->assertSame(['Say', 'Hangup'], $this->verbs($cxml));
    }

    public function test_a_bad_signature_only_hangs_up(): void
    {
        $action = preg_replace('/sig=[0-9a-f]+/', 'sig=deadbeef', $this->actionOf($this->transferTo('1007')));

        $this->assertSame(['Hangup'], $this->verbs($this->fetch($action, ['DialCallStatus' => 'no-answer'])));
    }

    public function test_a_transfer_signature_is_not_accepted_as_a_result_signature(): void
    {
        $url = app(CallTransferService::class)->transferUrl($this->org->id, '1006', '1007');

        $cxml = $this->fetch(str_replace('/voice/transfer?', '/voice/transfer-result?', $url), ['DialCallStatus' => 'no-answer']);

        $this->assertSame(['Hangup'], $this->verbs($cxml));
    }

    public function test_the_action_outlives_a_long_answered_call_and_an_expired_one_routes_nothing(): void
    {
        $action = $this->actionOf($this->transferTo('1007'));

        $this->travel(3)->hours();
        $this->assertSame(['Say', 'Dial', 'Pause', 'Hangup'], $this->verbs($this->fetch($action, ['DialCallStatus' => 'no-answer'])));

        $this->travel(2)->hours();
        $this->assertSame(['Hangup'], $this->verbs($this->fetch($action, ['DialCallStatus' => 'no-answer'])));
    }

    public function test_the_signature_is_not_logged(): void
    {
        $action = $this->actionOf($this->transferTo('1007'));
        parse_str((string) parse_url($action, PHP_URL_QUERY), $query);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
            $logged[] = $event->message.json_encode($event->context);
        });

        $this->fetch($action, ['DialCallStatus' => 'no-answer']);

        $log = implode("\n", $logged);
        $this->assertStringContainsString('Voice app request received', $log);
        $this->assertStringNotContainsString($query['sig'], $log);
        $this->assertStringNotContainsString($query['sd'], $log);
    }

    public function test_a_ring_group_target_keeps_its_own_dial_action(): void
    {
        $group = RingGroup::factory()->create(['organization_id' => $this->org->id, 'strategy' => 'round_robin', 'status' => 'active']);
        RingGroupMember::factory()->create([
            'ring_group_id' => $group->id,
            'extension_id' => Extension::withoutGlobalScopes()->where('extension_number', '1007')->value('id'),
        ]);
        Extension::factory()->create([
            'organization_id' => $this->org->id, 'user_id' => null, 'type' => ExtensionType::RING_GROUP, 'status' => 'active',
            'extension_number' => '2000', 'configuration' => ['ring_group_id' => $group->id],
        ]);

        $cxml = $this->transferTo('2000');

        $this->assertNotSame('', $this->actionOf($cxml));
        $this->assertStringNotContainsString('transfer-result', $this->actionOf($cxml));
    }

    /** @return array<string, array{string}> */
    public static function responsesLeftAlone(): array
    {
        return [
            'queue conference' => ['<Response><Dial><Conference>room</Conference></Dial></Response>'],
            'queue hold loop' => ['<Response><Play>https://example.com/moh.mp3</Play><Redirect>https://example.com/poll</Redirect></Response>'],
            'several targets' => ['<Response><Dial><Number>1001</Number><Number>1002</Number></Dial><Hangup/></Response>'],
            'own action' => ['<Response><Dial action="https://example.com/a"><Number>1001</Number></Dial></Response>'],
            'menu' => ['<Response><Gather action="https://example.com/ivr"/></Response>'],
        ];
    }

    #[DataProvider('responsesLeftAlone')]
    public function test_a_destination_with_its_own_handling_is_left_alone(string $cxml): void
    {
        $this->assertSame($cxml, app(CallTransferService::class)->withReturnOnNoAnswer($cxml, $this->org->id, '1006'));
    }

    public function test_a_service_dial_without_its_own_handling_gets_the_action(): void
    {
        $cxml = app(CallTransferService::class)->withReturnOnNoAnswer(
            '<Response><Dial><Service provider="retell">+15550000000</Service></Dial><Hangup/></Response>', $this->org->id, '1006'
        );

        $this->assertStringContainsString('transfer-result', $cxml);
    }

    /** @return array<string, array{string}> */
    public static function missingTargets(): array
    {
        return ['unknown extension' => ['1999'], 'number with no outbound rule' => ['+15550000000']];
    }

    #[DataProvider('missingTargets')]
    public function test_a_target_that_does_not_exist_gets_a_spoken_message(string $target): void
    {
        $cxml = $this->transferTo($target);

        $this->assertSame(['Say', 'Hangup'], $this->verbs($cxml));
        $this->assertNotSame('', (string) $cxml->Say);
    }
}
