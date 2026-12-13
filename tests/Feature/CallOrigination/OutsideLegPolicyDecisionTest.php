<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\CallOriginationOutcome;
use App\Models\InboundBlacklist;
use App\Models\Organization;
use App\Models\OutboundWhitelist;
use App\Services\CallOrigination\CallOriginationException;
use App\Services\CallOrigination\OutsideLegPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** evaluateDestination answers what checkDestination throws (T-015 matrix); the rule is the matching one when allowed. */
final class OutsideLegPolicyDecisionTest extends TestCase
{
    use RefreshDatabase;

    private const NUMBER = '+12025550123';

    private Organization $org;

    private OutsideLegPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = Organization::factory()->create();
        $this->policy = app(OutsideLegPolicy::class);
    }

    private function rule(array $attributes = []): OutboundWhitelist
    {
        return OutboundWhitelist::factory()->create($attributes + [
            'organization_id' => $this->org->id,
            'destination_country' => 'US',
            'destination_prefix' => null,
            'outbound_trunk_name' => 'carrier-a',
            'status' => 'active',
        ]);
    }

    private function block(): void
    {
        InboundBlacklist::create([
            'organization_id' => $this->org->id,
            'match_type' => 'exact',
            'caller_id_pattern' => self::NUMBER,
            'is_global' => true,
            'rejection_strategy' => 'drop',
            'status' => 'active',
        ]);
    }

    public function test_a_matching_rule_is_allowed_and_carried_in_the_decision(): void
    {
        $rule = $this->rule();

        $decision = $this->policy->evaluateDestination($this->org->id, self::NUMBER);

        $this->assertTrue($decision->isAllowed());
        $this->assertNull($decision->refusal);
        $this->assertTrue($rule->is($decision->rule));
        $this->policy->checkDestination($this->org->id, self::NUMBER);
    }

    public function test_no_rule_is_destination_not_allowed(): void
    {
        $decision = $this->policy->evaluateDestination($this->org->id, self::NUMBER);

        $this->assertSame(CallOriginationOutcome::DESTINATION_NOT_ALLOWED, $decision->refusal);
        $this->assertNull($decision->rule);
        $this->assertThrowsCode('destination_not_allowed');
    }

    public function test_a_rule_without_a_trunk_is_outbound_route_misconfigured_even_when_blocked(): void
    {
        $this->rule(['outbound_trunk_name' => '']);
        $this->block();

        $this->assertSame(CallOriginationOutcome::OUTBOUND_ROUTE_MISCONFIGURED, $this->policy->evaluateDestination($this->org->id, self::NUMBER)->refusal);
        $this->assertThrowsCode('outbound_route_misconfigured');
    }

    public function test_a_trunk_named_zero_is_valid(): void
    {
        $this->rule(['outbound_trunk_name' => '0']);

        $this->assertTrue($this->policy->evaluateDestination($this->org->id, self::NUMBER)->isAllowed());
    }

    public function test_a_blocked_number_with_a_rule_is_destination_blocked(): void
    {
        $this->rule();
        $this->block();

        $decision = $this->policy->evaluateDestination($this->org->id, self::NUMBER);

        $this->assertSame(CallOriginationOutcome::DESTINATION_BLOCKED, $decision->refusal);
        $this->assertNull($decision->rule);
        $this->assertThrowsCode('destination_blocked');
    }

    private function assertThrowsCode(string $code): void
    {
        try {
            $this->policy->checkDestination($this->org->id, self::NUMBER);
            $this->fail('checkDestination did not throw');
        } catch (CallOriginationException $e) {
            $this->assertSame($code, $e->errorCode->value);
        }
    }
}
