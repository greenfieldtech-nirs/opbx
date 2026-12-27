<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationPartyType;
use App\Enums\CallOriginationStatus;
use App\Enums\UserRole;
use App\Models\ApiKey;
use App\Models\CallDetailRecord;
use App\Models\CallOrigination;
use App\Models\CloudonixSettings;
use App\Models\Organization;
use App\Models\User;
use App\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * T-020: the CDR of an API-originated call carries the origination (ADR-0003 decision 2, SR-17).
 *
 * The webhook's `session.token` is stored as the CDR's session_token and is the same provider
 * token CallOriginationService stores as the row's session_token. The fixtures are built from
 * existing CDR test payloads and are to be replaced by the T-012 manual device check capture.
 */
final class CallOriginationCdrLinkTest extends TestCase
{
    use RefreshDatabase;

    private const KEY_A = 'org-a-requests-api-key-1234567890';

    private const KEY_B = 'org-b-requests-api-key-1234567890';

    private Organization $orgA;

    private Organization $orgB;

    private User $ownerA;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->orgA = Organization::factory()->create();
        $this->orgB = Organization::factory()->create();
        CloudonixSettings::factory()->create(['organization_id' => $this->orgA->id, 'domain_name' => 'a.cloudonix.net', 'domain_requests_api_key' => self::KEY_A]);
        CloudonixSettings::factory()->create(['organization_id' => $this->orgB->id, 'domain_name' => 'b.cloudonix.net', 'domain_requests_api_key' => self::KEY_B]);
        $this->ownerA = User::factory()->create(['organization_id' => $this->orgA->id, 'role' => UserRole::OWNER]);
    }

    /** @return array<string, mixed> */
    private function fixture(string $name, string $domain, string $token, string $callId): array
    {
        $payload = json_decode((string) file_get_contents(base_path("tests/fixtures/CallOrigination/{$name}.json")), true, flags: JSON_THROW_ON_ERROR);
        $payload['domain'] = $domain;
        $payload['call_id'] = $callId;
        $payload['session']['token'] = $token;

        return $payload;
    }

    private function receiveCdr(array $payload, string $key): void
    {
        $this->postJson('/api/webhooks/cloudonix/cdr', $payload, ['Authorization' => 'Bearer '.$key])->assertOk();
    }

    private function origination(Organization $org, string $token, array $attrs = []): CallOrigination
    {
        return CallOrigination::factory()->create(['organization_id' => $org->id, 'session_token' => $token] + $attrs);
    }

    /** @return array<string, mixed>|null */
    private function linkOf(string $token): ?array
    {
        $rows = collect($this->actingAs($this->ownerA)->getJson('/api/v1/call-detail-records?session_token='.$token)->assertOk()->json('data'));
        $this->assertCount(1, $rows);
        $this->assertArrayHasKey('call_origination', $rows->first());

        return $rows->first()['call_origination'];
    }

    public function test_m1_answered_cdr_carries_the_origination(): void
    {
        $key = ApiKey::factory()->create(['organization_id' => $this->orgA->id]);
        $call = $this->origination($this->orgA, 'tok-m1-ans', ['api_key_id' => $key->id, 'status' => CallOriginationStatus::ENDED, 'outcome' => CallOriginationOutcome::ANSWERED]);

        $this->receiveCdr($this->fixture('cdr-m1-answered', 'a.cloudonix.net', 'tok-m1-ans', 'call-m1-ans'), self::KEY_A);

        $this->assertSame([
            'id' => $call->uuid,
            'api_key_id' => $key->id,
            'origin' => ['type' => 'extension', 'number' => '101'],
            'destination' => ['type' => 'extension', 'number' => '102'],
            'outcome' => 'answered',
        ], $this->linkOf('tok-m1-ans'));
    }

    public function test_m1_unanswered_cdr_has_no_answer_outcome_and_a_non_answered_disposition(): void
    {
        $this->origination($this->orgA, 'tok-m1-noans', ['status' => CallOriginationStatus::ENDED, 'outcome' => CallOriginationOutcome::NO_ANSWER]);

        $this->receiveCdr($this->fixture('cdr-m1-unanswered', 'a.cloudonix.net', 'tok-m1-noans', 'call-m1-noans'), self::KEY_A);

        $this->assertSame('no_answer', $this->linkOf('tok-m1-noans')['outcome']);
        $this->assertNotSame('ANSWER', CallDetailRecord::where('call_id', 'call-m1-noans')->value('disposition'));
    }

    public function test_m4_cdr_carries_both_external_numbers_the_id_and_the_key_id(): void
    {
        $key = ApiKey::factory()->create(['organization_id' => $this->orgA->id]);
        $call = $this->origination($this->orgA, 'tok-m4', [
            'api_key_id' => $key->id,
            'origin_type' => CallOriginationPartyType::EXTERNAL,
            'destination_type' => CallOriginationPartyType::EXTERNAL,
            'origin' => '+15550001111',
            'destination' => '+15550002222',
            'status' => CallOriginationStatus::ENDED,
            'outcome' => CallOriginationOutcome::ANSWERED,
        ]);

        $this->receiveCdr($this->fixture('cdr-m4-answered', 'a.cloudonix.net', 'tok-m4', 'call-m4'), self::KEY_A);

        $link = $this->linkOf('tok-m4');
        $this->assertSame($call->uuid, $link['id']);
        $this->assertSame($key->id, $link['api_key_id']);
        $this->assertSame(['type' => 'external', 'number' => '+15550001111'], $link['origin']);
        $this->assertSame(['type' => 'external', 'number' => '+15550002222'], $link['destination']);
    }

    public function test_a_normal_cdr_has_a_null_call_origination(): void
    {
        $this->receiveCdr($this->fixture('cdr-m1-answered', 'a.cloudonix.net', 'tok-normal', 'call-normal'), self::KEY_A);

        $this->assertNull($this->linkOf('tok-normal'));
    }

    public function test_the_show_endpoint_carries_the_origination_too(): void
    {
        $call = $this->origination($this->orgA, 'tok-show');
        $cdr = CallDetailRecord::factory()->create(['organization_id' => $this->orgA->id, 'session_token' => 'tok-show']);

        $this->actingAs($this->ownerA)->getJson('/api/v1/call-detail-records/'.$cdr->id)
            ->assertOk()
            ->assertJsonPath('data.call_origination.id', $call->uuid);
    }

    public function test_a_cdr_of_another_organization_with_the_same_token_is_not_linked(): void
    {
        $this->origination($this->orgA, 'tok-shared');

        $this->receiveCdr($this->fixture('cdr-m1-answered', 'b.cloudonix.net', 'tok-shared', 'call-b'), self::KEY_B);

        $cdrB = CallDetailRecord::withoutGlobalScopes()->where('organization_id', $this->orgB->id)->firstOrFail();
        $this->assertSame('tok-shared', $cdrB->session_token);

        $lazy = OrganizationScope::bypass(fn () => CallDetailRecord::withoutGlobalScopes()->find($cdrB->id)->callOrigination);
        $this->assertNull($lazy);

        $eager = OrganizationScope::bypass(fn () => CallDetailRecord::withoutGlobalScopes()->with('callOrigination')->find($cdrB->id));
        $this->assertNull($eager->callOrigination);
    }

    public function test_eager_loading_under_bypass_picks_each_cdrs_own_organization_row(): void
    {
        $callA = $this->origination($this->orgA, 'tok-both');
        $callB = $this->origination($this->orgB, 'tok-both');
        $cdrA = CallDetailRecord::factory()->create(['organization_id' => $this->orgA->id, 'session_token' => 'tok-both']);
        $cdrB = CallDetailRecord::factory()->create(['organization_id' => $this->orgB->id, 'session_token' => 'tok-both']);

        $loaded = OrganizationScope::bypass(fn () => CallDetailRecord::withoutGlobalScopes()->with('callOrigination')->whereIn('id', [$cdrA->id, $cdrB->id])->get()->keyBy('id'));

        $this->assertSame($callA->uuid, $loaded[$cdrA->id]->callOrigination->uuid);
        $this->assertSame($callB->uuid, $loaded[$cdrB->id]->callOrigination->uuid);
    }

    public function test_a_null_session_token_never_matches_a_row_with_a_null_token(): void
    {
        CallOrigination::factory()->create(['organization_id' => $this->orgA->id, 'status' => CallOriginationStatus::ORIGIN_RINGING, 'session_token' => null]);
        $cdr = CallDetailRecord::factory()->create(['organization_id' => $this->orgA->id, 'session_token' => null]);

        $this->assertNull(CallDetailRecord::withoutGlobalScopes()->with('callOrigination')->find($cdr->id)->callOrigination);
        $this->assertNull(CallDetailRecord::withoutGlobalScopes()->find($cdr->id)->callOrigination);
    }

    public function test_match_never_links_a_null_token_cdr_to_a_null_token_row(): void
    {
        $row = new CallOrigination(['organization_id' => $this->orgA->id]);
        $row->setAttribute('session_token', null);
        $row->setAttribute('organization_id', $this->orgA->id);
        $cdr = new CallDetailRecord(['organization_id' => $this->orgA->id]);

        $matched = $cdr->callOrigination()->match([$cdr], new EloquentCollection([$row]), 'callOrigination');

        $this->assertNull($matched[0]->callOrigination);
    }

    public function test_the_list_query_count_does_not_grow_with_the_number_of_cdrs(): void
    {
        $three = $this->listQueryCountWith(3);
        $ten = $this->listQueryCountWith(10);

        $this->assertSame($three, $ten);
    }

    private function listQueryCountWith(int $count): int
    {
        CallDetailRecord::query()->delete();
        foreach (range(1, $count) as $i) {
            $this->origination($this->orgA, "tok-n{$count}-{$i}");
            CallDetailRecord::factory()->create(['organization_id' => $this->orgA->id, 'session_token' => "tok-n{$count}-{$i}"]);
        }

        $this->actingAs($this->ownerA)->getJson('/api/v1/call-detail-records')->assertOk(); // warm-up: one-time lookups are not per-row cost
        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->getJson('/api/v1/call-detail-records?per_page=50')->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertCount($count, $response->json('data'));

        return $queries;
    }
}
