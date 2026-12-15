<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Models\CallOrigination;
use App\Models\OutboundWhitelist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\CallOrigination\Support\FakesCloudonixOrigination;
use Tests\TestCase;

/** M4 gaps the feature test leaves: a destination whose rule does not cover its region never reaches a Dial (S-007, SR-05). */
final class OriginateCallM4GapsTest extends TestCase
{
    use FakesCloudonixOrigination;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrigination();
        $this->fakeProviderAccepts();
    }

    private function rule(string $country, array $attributes = []): void
    {
        OutboundWhitelist::factory()->create($attributes + [
            'organization_id' => $this->org->id,
            'destination_country' => $country,
            'destination_prefix' => null,
            'outbound_trunk_name' => 'carrier-'.strtolower($country),
            'status' => 'active',
        ]);
    }

    public function test_a_destination_whose_region_has_no_active_rule_fails_in_the_job_with_no_provider_request(): void
    {
        [, $token] = $this->keyWith([
            ['resource' => 'call-originations', 'level' => 'write'],
            ['resource' => 'call-originations-external', 'level' => 'write'],
        ]);
        $this->rule('US');
        $this->rule('FR');
        $this->rule('GB', ['status' => 'inactive']);

        $this->originate($token, ['origin' => '+12025550123', 'destination' => '+442071234567'])->assertStatus(202);

        $call = CallOrigination::firstOrFail();
        $this->assertSame('failed', $call->status->value);
        $this->assertSame('destination_not_allowed', $call->outcome->value);
        $this->assertNoProviderRequest();
    }
}
