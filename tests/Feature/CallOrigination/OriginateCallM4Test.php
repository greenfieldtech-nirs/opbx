<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Models\ApiKey;
use App\Models\CallOrigination;
use App\Models\CloudonixSettings;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\InboundBlacklist;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Scopes\OrganizationScope;
use App\Services\CallOrigination\OutsideLegDecision;
use App\Services\CallOrigination\OutsideLegPolicy;
use App\Services\VoiceRouting\OutboundRoutingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;
use Tests\Feature\CallOrigination\Support\FakesCloudonixOrigination;
use Tests\TestCase;

/** External origin to an external number or an own DID: the origin is rung on its rule's trunk, then the destination is dialed on its own rule's trunk (S-007, SR-05, SR-06). */
final class OriginateCallM4Test extends TestCase
{
    use FakesCloudonixOrigination;
    use RefreshDatabase;

    private const ORIGIN = '+12025550123';

    private const DESTINATION = '+442071234567';

    private const ORIGIN_TRUNK = 'carrier-us';

    private const DESTINATION_TRUNK = 'carrier-gb';

    private ApiKey $key;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrigination();
        $this->fakeProviderAccepts();
        [$this->key, $this->token] = $this->keyWith([
            ['resource' => 'call-originations', 'level' => 'write'],
            ['resource' => 'call-originations-external', 'level' => 'write'],
        ]);
    }

    private function rule(string $country, string $trunk, array $attributes = []): OutboundWhitelist
    {
        return OutboundWhitelist::factory()->create($attributes + [
            'organization_id' => $this->org->id,
            'destination_country' => $country,
            'destination_prefix' => null,
            'outbound_trunk_name' => $trunk,
            'status' => 'active',
        ]);
    }

    private function originRule(): OutboundWhitelist
    {
        return $this->rule('US', self::ORIGIN_TRUNK);
    }

    private function destinationRule(array $attributes = []): OutboundWhitelist
    {
        return $this->rule('GB', self::DESTINATION_TRUNK, $attributes);
    }

    private function did(string $number, array $attributes = []): DidNumber
    {
        return DidNumber::factory()->create($attributes + ['organization_id' => $this->org->id, 'phone_number' => $number, 'status' => 'active']);
    }

    private function blacklist(string $number): InboundBlacklist
    {
        return InboundBlacklist::create([
            'organization_id' => $this->org->id, 'match_type' => 'exact', 'caller_id_pattern' => $number,
            'is_global' => true, 'rejection_strategy' => 'drop', 'status' => 'active',
        ]);
    }

    private function callOut(?string $token = null, string $destination = self::DESTINATION): TestResponse
    {
        return $this->originate($token ?? $this->token, ['origin' => self::ORIGIN, 'destination' => $destination]);
    }

    /** @return array<string, mixed> the one origin-leg request the job sent */
    private function originLegPayload(): array
    {
        $requests = array_values(array_filter($this->providerRequests(), fn (Request $r) => str_contains($r->url(), '/application')));
        $this->assertCount(1, $requests);

        return $requests[0]->data();
    }

    private function connectCxml(): string
    {
        return $this->postJson($this->originLegPayload()['url'], ['Session' => self::PROVIDER_TOKEN])->assertOk()->getContent();
    }

    private function setRecordingMode(string $mode): void
    {
        CloudonixSettings::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $this->org->id)
            ->firstOrFail()
            ->update(['call_recording_mode' => $mode]);
    }

    private function assertConnectRefused(string $cxml, string $outcome): void
    {
        $this->assertStringNotContainsString('<Dial', $cxml);
        $call = CallOrigination::firstOrFail();
        $this->assertSame('ended', $call->status->value);
        $this->assertSame($outcome, $call->outcome->value);
    }

    private function assertRefusedAtPost(TestResponse $response, int $status, string $code): void
    {
        $response->assertStatus($status)->assertJsonPath('error.code', $code);
        $this->assertNoProviderRequest();
        $this->assertSame(0, CallOrigination::count());
    }

    private function assertFailedInTheJob(string $outcome): void
    {
        $call = CallOrigination::firstOrFail();
        $this->assertSame('failed', $call->status->value);
        $this->assertSame($outcome, $call->outcome->value);
        $this->assertNoProviderRequest();
    }

    public function test_both_numbers_matching_rules_ring_the_origin_on_its_trunk_only(): void
    {
        $this->originRule();
        $this->destinationRule();

        $this->callOut()->assertStatus(202);

        $payload = $this->originLegPayload();
        $this->assertCount(1, $this->providerRequests());
        $this->assertSame(self::ORIGIN, $payload['destination']);
        $this->assertSame(self::ORIGIN_TRUNK, $payload['trunk']);
        $this->assertSame(3600, $payload['timeLimit']);
        $this->assertSame('origin_ringing', CallOrigination::firstOrFail()->status->value);
    }

    public function test_the_connect_dials_the_destination_on_the_destination_rules_trunk_with_the_rule_did_as_caller_id(): void
    {
        $this->originRule();
        $this->destinationRule(['default_caller_id_did_id' => $this->did('+12025550111')->id]);
        $this->callOut()->assertStatus(202);

        $dial = simplexml_load_string($this->connectCxml())->Dial;

        $this->assertSame(self::DESTINATION_TRUNK, (string) $dial['trunks']);
        $this->assertSame('+12025550111', (string) $dial['callerId']);
        $this->assertSame(self::DESTINATION, trim((string) $dial->Number));
        $this->assertSame('3600', (string) $dial['timeLimit']);
        $this->assertSame('connected', CallOrigination::firstOrFail()->status->value);
    }

    public function test_an_extension_origin_dial_to_an_outside_number_carries_no_time_limit(): void
    {
        $this->destinationRule();

        $this->originate($this->token, ['origin' => '101', 'destination' => self::DESTINATION])->assertStatus(202);

        $dial = simplexml_load_string($this->connectCxml())->Dial;
        $this->assertSame(self::DESTINATION, trim((string) $dial->Number));
        $this->assertNull($dial['timeLimit']);
    }

    /** @return array<string, array{string}> */
    public static function authorityLostBeforeTheConnect(): array
    {
        return ['external grant removed' => ['remove grant'], 'api key revoked' => ['revoke key']];
    }

    #[DataProvider('authorityLostBeforeTheConnect')]
    public function test_authority_lost_after_the_202_gets_unavailable_with_no_dial(string $loss): void
    {
        $this->originRule();
        $this->destinationRule();
        $this->callOut()->assertStatus(202);
        match ($loss) {
            'remove grant' => $this->key->permissions()->where('resource', 'call-originations-external')->delete(),
            'revoke key' => $this->key->forceFill(['revoked_at' => now()])->save(),
        };

        $this->assertConnectRefused($this->connectCxml(), 'cancelled');
    }

    public function test_another_organizations_rule_does_not_allow_the_dial_at_the_connect(): void
    {
        $this->originRule();
        $own = $this->destinationRule();
        $this->callOut()->assertStatus(202);
        $own->update(['status' => 'inactive']);
        OutboundWhitelist::factory()->create([
            'organization_id' => Organization::factory()->create()->id, 'destination_country' => 'GB', 'destination_prefix' => null,
            'outbound_trunk_name' => 'foreign-carrier', 'status' => 'active',
        ]);

        $this->assertConnectRefused($this->connectCxml(), 'destination_not_allowed');
    }

    public function test_another_organizations_blacklist_does_not_block_the_dial_at_the_connect(): void
    {
        $this->originRule();
        $this->destinationRule();
        $this->callOut()->assertStatus(202);
        InboundBlacklist::create([
            'organization_id' => Organization::factory()->create()->id, 'match_type' => 'exact', 'caller_id_pattern' => self::DESTINATION,
            'is_global' => true, 'rejection_strategy' => 'drop', 'status' => 'active',
        ]);

        $dial = simplexml_load_string($this->connectCxml())->Dial;

        $this->assertSame(self::DESTINATION_TRUNK, (string) $dial['trunks']);
    }

    public function test_a_did_released_after_the_202_becomes_a_checked_outside_dial_on_the_rule(): void
    {
        $this->originRule();
        $this->destinationRule();
        $did = $this->did(self::DESTINATION);
        $this->callOut()->assertStatus(202);
        $did->delete();

        $dial = simplexml_load_string($this->connectCxml())->Dial;

        $this->assertSame(self::DESTINATION_TRUNK, (string) $dial['trunks']);
        $this->assertSame('3600', (string) $dial['timeLimit']);
    }

    public function test_a_rule_whose_region_no_longer_matches_the_destination_at_the_connect_gets_no_dial(): void
    {
        $this->originRule();
        $rule = $this->destinationRule();
        $this->callOut()->assertStatus(202);
        $rule->update(['destination_country' => 'FR']);

        $this->assertConnectRefused($this->connectCxml(), 'destination_not_allowed');
    }

    public function test_a_fault_building_the_dial_fails_closed_and_ends_the_row(): void
    {
        $this->originRule();
        $this->destinationRule();
        $this->callOut()->assertStatus(202);
        $this->partialMock(OutboundRoutingService::class)->shouldReceive('dialViaRule')->andThrow(new RuntimeException('boom'));

        $this->assertConnectRefused($this->connectCxml(), 'internal_error');
    }

    public function test_the_connect_caller_id_falls_back_to_the_organization_default_did(): void
    {
        $this->originRule();
        $this->destinationRule();
        $this->org->forceFill(['settings' => ['default_outbound_caller_id_did_id' => $this->did('+12025550113')->id]])->save();
        $this->callOut()->assertStatus(202);

        $this->assertSame('+12025550113', (string) simplexml_load_string($this->connectCxml())->Dial['callerId']);
    }

    public function test_the_connect_caller_id_is_unknown_when_nothing_is_configured(): void
    {
        $this->originRule();
        $this->destinationRule();
        $this->callOut()->assertStatus(202);

        $this->assertSame('Unknown', (string) simplexml_load_string($this->connectCxml())->Dial['callerId']);
    }

    /** @return array<string, array{string, string|null}> */
    public static function recordingModes(): array
    {
        return ['outbound mode records' => ['outbound', 'record-from-answer'], 'disabled records nothing' => ['disabled', null]];
    }

    #[DataProvider('recordingModes')]
    public function test_the_dial_recording_attribute_follows_the_outbound_recording_mode(string $mode, ?string $expected): void
    {
        $this->originRule();
        $this->destinationRule();
        $this->setRecordingMode($mode);
        $this->callOut()->assertStatus(202);

        $record = simplexml_load_string($this->connectCxml())->Dial['record'];

        $this->assertSame($expected, $record === null ? null : (string) $record);
    }

    /** @return array<string, array{string, string}> change after the 202, then the row's outcome */
    public static function changesAfterTheJob(): array
    {
        return [
            'destination rule deactivated' => ['deactivate', 'destination_not_allowed'],
            'destination trunk cleared' => ['clear trunk', 'outbound_route_misconfigured'],
            'destination blacklisted' => ['blacklist', 'destination_blocked'],
        ];
    }

    #[DataProvider('changesAfterTheJob')]
    public function test_a_destination_that_stops_being_allowed_after_the_202_gets_unavailable_with_no_dial(string $change, string $outcome): void
    {
        $this->originRule();
        $rule = $this->destinationRule();
        $this->callOut()->assertStatus(202);
        match ($change) {
            'deactivate' => $rule->update(['status' => 'inactive']),
            'clear trunk' => $rule->update(['outbound_trunk_name' => '']),
            'blacklist' => $this->blacklist(self::DESTINATION),
        };

        $this->assertConnectRefused($this->connectCxml(), $outcome);
    }

    public function test_a_key_without_the_external_permission_is_refused_with_403(): void
    {
        $this->originRule();
        $this->destinationRule();
        $token = $this->keyWith([['resource' => 'call-originations', 'level' => 'write']])[1];

        $this->assertRefusedAtPost($this->callOut($token), 403, 'external_origin_not_permitted');
    }

    public function test_an_origin_without_a_rule_is_refused_at_the_post(): void
    {
        $this->destinationRule();

        $this->assertRefusedAtPost($this->callOut(), 422, 'origin_not_allowed');
    }

    public function test_a_blacklisted_origin_is_refused_at_the_post(): void
    {
        $this->originRule();
        $this->destinationRule();
        $this->blacklist(self::ORIGIN);

        $this->assertRefusedAtPost($this->callOut(), 422, 'origin_blocked');
    }

    public function test_a_destination_without_a_rule_is_accepted_then_fails_in_the_job_with_no_provider_request(): void
    {
        $this->originRule();

        $this->callOut()->assertStatus(202);

        $this->assertFailedInTheJob('destination_not_allowed');
    }

    public function test_a_blacklisted_destination_is_accepted_then_fails_in_the_job_with_no_provider_request(): void
    {
        $this->originRule();
        $this->destinationRule();
        $this->blacklist(self::DESTINATION);

        $this->callOut()->assertStatus(202);

        $this->assertFailedInTheJob('destination_blocked');
    }

    public function test_an_own_did_destination_is_routed_inbound_with_no_rule_for_it(): void
    {
        $this->originRule();
        $this->did(self::DESTINATION, [
            'routing_type' => 'extension',
            'routing_config' => ['extension_id' => $this->extension('102')->id],
        ]);

        $this->callOut()->assertStatus(202);

        $this->assertSame('own_did', CallOrigination::firstOrFail()->destination_type->value);
        $routed = $this->postJson('/api/voice/route', [
            'CallSid' => self::PROVIDER_TOKEN, 'Session' => self::PROVIDER_TOKEN,
            'From' => self::ORIGIN, 'To' => self::DESTINATION, 'Domain' => self::DOMAIN, 'Direction' => 'subscriber',
        ], ['Authorization' => 'Bearer '.self::KEY]);
        $connected = $this->connectCxml();
        $this->assertSame($routed->getContent(), $connected);
        $this->assertStringNotContainsString('trunks=', $connected);
    }

    /** @return array<string, array{array<string, string>|null}> */
    public static function didGoneBeforeTheConnect(): array
    {
        return ['removed' => [null], 'deactivated' => [['status' => 'inactive']]];
    }

    #[DataProvider('didGoneBeforeTheConnect')]
    public function test_an_own_did_removed_or_deactivated_before_the_connect_is_destination_not_allowed(?array $change): void
    {
        $this->originRule();
        $did = $this->did(self::DESTINATION);
        $this->callOut()->assertStatus(202);
        $change === null ? $did->delete() : $did->update($change);

        $this->assertConnectRefused($this->connectCxml(), 'destination_not_allowed');
    }

    public function test_an_allowed_decision_without_a_rule_answers_unavailable_with_no_dial(): void
    {
        $this->originRule();
        $this->destinationRule();
        $this->callOut()->assertStatus(202);
        $withoutRule = (new ReflectionClass(OutsideLegDecision::class))->newInstanceWithoutConstructor();
        (new ReflectionClass(OutsideLegDecision::class))->getConstructor()->invoke($withoutRule, null, null);
        $this->partialMock(OutsideLegPolicy::class, function ($mock) use ($withoutRule): void {
            $mock->shouldReceive('recheck')->andReturn(null);
            $mock->shouldReceive('destinationDecision')->andReturn($withoutRule);
        });

        $this->assertConnectRefused($this->connectCxml(), 'internal_error');
    }

    private function extension(string $number): Extension
    {
        return Extension::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('extension_number', $number)->firstOrFail();
    }
}
