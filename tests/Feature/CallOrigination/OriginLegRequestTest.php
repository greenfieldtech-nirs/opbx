<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\CallOriginationPartyType;
use App\Services\CallOrigination\OriginLegRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\CallOrigination\Support\BuildsOriginationCallbacks;
use Tests\TestCase;

/** The T-012 origin-leg payload, for an M1 (extension) and an M2 (external) row. */
final class OriginLegRequestTest extends TestCase
{
    use BuildsOriginationCallbacks;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = $this->createOrganizationWithExtensions();
    }

    /** @return array<string, array{string, CallOriginationPartyType}> */
    public static function rows(): array
    {
        return [
            'M1' => ['102', CallOriginationPartyType::EXTENSION],
            'M2' => ['+12025550123', CallOriginationPartyType::EXTERNAL],
        ];
    }

    #[DataProvider('rows')]
    public function test_the_payload_rings_the_origin_with_the_destination_as_caller_id(string $destination, CallOriginationPartyType $type): void
    {
        $call = $this->placingCall();
        $call->forceFill(['destination' => $destination, 'destination_type' => $type])->save();

        $payload = app(OriginLegRequest::class)->payload($call);

        $this->assertSame([
            'destination' => '101',
            'caller-id' => $destination,
            'timeout' => 30,
            'timeLimit' => $call->call_cap_seconds,
            'execute' => 'connected',
            'url' => $this->signer()->connectUrl($call),
            'callback' => $this->signer()->statusUrl($call),
        ], $payload);
    }

    public function test_an_external_origin_without_a_rule_never_builds_a_leg(): void
    {
        $call = $this->placingCall();
        $call->forceFill(['origin_type' => CallOriginationPartyType::EXTERNAL, 'origin' => '+12025550123'])->save();

        $this->expectException(\LogicException::class);

        app(OriginLegRequest::class)->payload($call);
    }

    public function test_the_urls_are_signed_for_their_own_purpose(): void
    {
        $call = $this->placingCall();

        $payload = app(OriginLegRequest::class)->payload($call);

        $this->assertStringContainsString('connect', $payload['url']);
        $this->assertStringContainsString('status', $payload['callback']);
        $this->assertStringContainsString('sig=', $payload['url']);
        $this->assertStringContainsString('sig=', $payload['callback']);
    }
}
