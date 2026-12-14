<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\OriginationValueKind;
use App\Jobs\PlaceCallOrigination;
use App\Models\CallOrigination;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\InboundBlacklist;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Services\CallOrigination\CallOriginationException;
use App\Services\CallOrigination\CallOriginationService;
use App\Services\CallOrigination\ClassifiedValue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\CallOrigination\Support\FakesCloudonixOrigination;
use Tests\TestCase;

/** Extension origin to an external number: whitelist rule with a trunk, no active blacklist entry (S-005, SR-06). */
final class OriginateCallM2Test extends TestCase
{
    use FakesCloudonixOrigination;
    use RefreshDatabase;

    private const NUMBER = '+12025550123';

    private const TRUNK = 'carrier-a';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrigination();
        $this->fakeProviderAccepts();
    }

    private function rule(array $attributes = [], ?Organization $org = null): OutboundWhitelist
    {
        return OutboundWhitelist::factory()->create($attributes + [
            'organization_id' => ($org ?? $this->org)->id,
            'destination_country' => 'US',
            'destination_prefix' => null,
            'outbound_trunk_name' => self::TRUNK,
            'status' => 'active',
        ]);
    }

    private function blacklist(string $type, string $pattern, array $attributes = [], ?Organization $org = null): InboundBlacklist
    {
        return InboundBlacklist::create($attributes + [
            'organization_id' => ($org ?? $this->org)->id,
            'match_type' => $type,
            'caller_id_pattern' => $pattern,
            'is_global' => true,
            'rejection_strategy' => 'drop',
            'status' => 'active',
        ]);
    }

    private function extension(string $number): Extension
    {
        return Extension::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('extension_number', $number)->firstOrFail();
    }

    private function did(string $number, ?Organization $org = null): DidNumber
    {
        return DidNumber::factory()->create(['organization_id' => ($org ?? $this->org)->id, 'phone_number' => $number, 'status' => 'active']);
    }

    private function toNumber(): TestResponse
    {
        return $this->originate($this->grantedToken(), ['origin' => '101', 'destination' => self::NUMBER]);
    }

    /** The POST accepts; the job (inline here) refuses, and the outcome is what GET shows. */
    private function assertRefused(string $outcome): void
    {
        $id = $this->toNumber()->assertStatus(202)->json('data.id');

        $call = CallOrigination::firstOrFail();
        $this->assertSame('failed', $call->status->value);
        $this->assertSame($outcome, $call->outcome->value);
        $this->assertNoProviderRequest();
        $this->withToken($this->grantedToken())->getJson('/api/v1/call-originations/'.$id)
            ->assertOk()->assertJsonPath('data.status', 'failed')->assertJsonPath('data.outcome', $outcome);
    }

    /** @return string the CXML the connect URL answers once the origin picks up */
    private function connectCxml(): string
    {
        $payload = $this->providerRequests()[0]->data();

        return $this->postJson($payload['url'], ['Session' => self::PROVIDER_TOKEN])->assertOk()->getContent();
    }

    /** The connect answer is one Dial to the destination on the rule's trunk, presenting this caller ID. */
    private function assertDialsOnTrunkWithCallerId(string $callerId): void
    {
        $dial = simplexml_load_string($this->connectCxml())->Dial;

        $this->assertSame(self::TRUNK, (string) $dial['trunks']);
        $this->assertSame($callerId, (string) $dial['callerId']);
        $this->assertSame(self::NUMBER, trim((string) $dial->Number));
    }

    public function test_a_matching_rule_gets_202_and_rings_the_origin_extension_only(): void
    {
        $this->rule();

        $this->toNumber()->assertStatus(202)->assertJsonPath('data.status', 'queued');

        $this->assertSame('origin_ringing', CallOrigination::firstOrFail()->status->value);
        $requests = $this->providerRequests();
        $this->assertCount(1, $requests);
        $payload = $requests[0]->data();
        $this->assertSame('101', $payload['destination']);
        $this->assertArrayNotHasKey('trunk', $payload);
        $call = CallOrigination::firstOrFail();
        $this->assertSame(self::NUMBER, $call->destination);
        $this->assertSame('external', $call->destination_type->value);
    }

    public function test_an_external_destination_is_queued_without_a_destination_check_or_provider_call(): void
    {
        Queue::fake();

        $this->toNumber()->assertStatus(202)->assertJsonPath('data.status', 'queued');

        $call = CallOrigination::firstOrFail();
        $this->assertSame('queued', $call->status->value);
        Queue::assertPushed(PlaceCallOrigination::class, 1);
        Queue::assertPushed(PlaceCallOrigination::class, fn (PlaceCallOrigination $job) => $job->callOriginationId === $call->id);
        $this->assertNoProviderRequest();
    }

    public function test_connect_dials_the_rules_trunk_with_the_extension_did_as_caller_id(): void
    {
        $this->rule(['default_caller_id_did_id' => $this->did('+12025550111')->id]);
        $this->extension('101')->forceFill(['default_caller_id_did_id' => $this->did('+12025550112')->id])->save();
        $this->toNumber()->assertStatus(202);

        $this->assertDialsOnTrunkWithCallerId('+12025550112');
    }

    public function test_connect_falls_back_to_the_rule_did_as_caller_id(): void
    {
        $this->rule(['default_caller_id_did_id' => $this->did('+12025550111')->id]);
        $this->toNumber()->assertStatus(202);

        $this->assertDialsOnTrunkWithCallerId('+12025550111');
    }

    public function test_connect_falls_back_to_the_organization_default_as_caller_id(): void
    {
        $this->rule();
        $this->org->forceFill(['settings' => ['default_outbound_caller_id_did_id' => $this->did('+12025550113')->id]])->save();
        $this->toNumber()->assertStatus(202);

        $this->assertDialsOnTrunkWithCallerId('+12025550113');
    }

    public function test_connect_presents_unknown_when_no_caller_id_is_configured(): void
    {
        $this->rule();
        $this->toNumber()->assertStatus(202);

        $this->assertDialsOnTrunkWithCallerId('Unknown');
    }

    public function test_a_blocked_number_without_a_rule_is_destination_not_allowed_and_counts_nothing(): void
    {
        $entry = $this->blacklist('exact', self::NUMBER);

        $this->assertRefused('destination_not_allowed');
        $this->assertSame(0, $entry->fresh()->blocked_count);
    }

    public function test_a_rule_without_a_trunk_wins_over_a_blocked_number(): void
    {
        $this->rule(['outbound_trunk_name' => '']);
        $this->blacklist('exact', self::NUMBER);

        $this->assertRefused('outbound_route_misconfigured');
    }

    public function test_an_unclassified_destination_kind_is_refused(): void
    {
        $service = app(CallOriginationService::class);
        $leg = new \ReflectionMethod($service, 'destinationLeg');

        $this->expectException(CallOriginationException::class);
        $leg->invoke($service, $this->keyWith([['resource' => 'call-originations', 'level' => 'write']])[0], new ClassifiedValue(OriginationValueKind::INVALID, 'x'));
    }

    public function test_no_matching_rule_is_destination_not_allowed(): void
    {
        $this->rule(['destination_country' => 'GB']);

        $this->assertRefused('destination_not_allowed');
    }

    public function test_an_inactive_rule_is_destination_not_allowed(): void
    {
        $this->rule(['status' => 'inactive']);

        $this->assertRefused('destination_not_allowed');
    }

    public function test_a_rule_without_a_trunk_is_outbound_route_misconfigured(): void
    {
        $this->rule(['outbound_trunk_name' => '']);

        $this->assertRefused('outbound_route_misconfigured');
    }

    public function test_a_global_blacklist_entry_blocks(): void
    {
        $this->rule();
        $this->blacklist('exact', self::NUMBER);

        $this->assertRefused('destination_blocked');
    }

    public function test_an_entry_scoped_to_one_did_blocks(): void
    {
        $this->rule();
        $entry = $this->blacklist('exact', self::NUMBER, ['is_global' => false]);
        $entry->didNumbers()->attach($this->did('+12025550199')->id);

        $this->assertRefused('destination_blocked');
    }

    /** @return array<string, array{string, string}> */
    public static function storedForms(): array
    {
        $forms = [];
        $patterns = [
            'exact' => ['+12025550123', '12025550123', '2025550123'],
            'prefix' => ['+120255', '120255', '202555'],
            'wildcard' => ['+1202555*', '1202555*', '202555*'],
        ];
        foreach ($patterns as $type => $list) {
            foreach ($list as $pattern) {
                $forms["$type $pattern"] = [$type, $pattern];
            }
        }

        return $forms;
    }

    #[DataProvider('storedForms')]
    public function test_an_entry_blocks_in_every_stored_form_and_type(string $type, string $pattern): void
    {
        $this->rule();
        $entry = $this->blacklist($type, $pattern);

        $this->assertRefused('destination_blocked');
        $this->assertSame(0, $entry->fresh()->blocked_count);
    }

    public function test_an_inactive_entry_does_not_block_and_its_count_is_unchanged(): void
    {
        $this->rule();
        $entry = $this->blacklist('exact', self::NUMBER, ['status' => 'inactive']);

        $this->toNumber()->assertStatus(202);

        $this->assertSame(0, $entry->fresh()->blocked_count);
    }

    public function test_an_entry_in_another_organization_does_not_block(): void
    {
        $this->rule();
        $this->blacklist('exact', self::NUMBER, [], Organization::factory()->create());

        $this->toNumber()->assertStatus(202);
    }

    public function test_a_rule_in_another_organization_does_not_allow(): void
    {
        $this->rule([], Organization::factory()->create());

        $this->assertRefused('destination_not_allowed');
    }

    public function test_an_own_did_needs_no_rule_and_connects_like_the_did_route(): void
    {
        $did = $this->did(self::NUMBER);
        $did->forceFill([
            'routing_type' => 'extension',
            'routing_config' => ['extension_id' => $this->extension('102')->id],
        ])->save();

        $this->toNumber()->assertStatus(202);

        $this->assertSame('own_did', CallOrigination::firstOrFail()->destination_type->value);
        $routed = $this->postJson('/api/voice/route', [
            'CallSid' => 'CAorig1', 'From' => '101', 'To' => self::NUMBER, 'Domain' => self::DOMAIN, 'Direction' => 'subscriber',
        ], ['Authorization' => 'Bearer '.self::KEY]);
        $this->assertStringContainsString('<Dial', $routed->getContent());
        $this->assertSame($routed->getContent(), $this->connectCxml());
        Http::assertSentCount(1);
    }
}
