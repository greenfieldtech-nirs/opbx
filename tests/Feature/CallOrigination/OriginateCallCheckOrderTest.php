<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Models\CallOrigination;
use App\Models\Extension;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\CallOrigination\Support\FakesCloudonixOrigination;
use Tests\TestCase;

/** When two refusals apply at once, the POST answers with the earlier one (ADR-0005 decision 1). */
final class OriginateCallCheckOrderTest extends TestCase
{
    use FakesCloudonixOrigination;
    use RefreshDatabase;

    private const EXTERNAL = '+12025550123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOrigination();
        $this->fakeProviderAccepts();
    }

    private function extension(string $number, array $attributes): void
    {
        Extension::factory()->create(['organization_id' => $this->org->id, 'extension_number' => $number, 'user_id' => null] + $attributes);
    }

    private function assertAnswers(array $body, int $status, string $code): void
    {
        $this->originate($this->grantedToken(), $body)->assertStatus($status)->assertJsonPath('error.code', $code);
        $this->assertNoProviderRequest();
        $this->assertSame(0, CallOrigination::count());
    }

    public function test_the_external_origin_grant_is_checked_before_same_origin_and_destination(): void
    {
        $this->assertAnswers(['origin' => self::EXTERNAL, 'destination' => self::EXTERNAL], 403, 'external_origin_not_permitted');
    }

    public function test_an_inactive_origin_extension_is_reported_before_its_type(): void
    {
        $this->extension('301', ['type' => 'ivr', 'status' => 'inactive']);

        $this->assertAnswers(['origin' => '301', 'destination' => '102'], 422, 'extension_inactive');
    }

    public function test_an_inactive_destination_extension_is_reported_before_the_outward_grant(): void
    {
        $this->extension('302', ['type' => 'forward', 'status' => 'inactive']);

        $this->assertAnswers(['origin' => '101', 'destination' => '302'], 422, 'extension_inactive');
    }
}
