<?php

declare(strict_types=1);

namespace Tests\Unit\CallOrigination;

use App\Enums\CallOriginationErrorCode;
use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationStatus;
use Tests\TestCase;

class CallOriginationErrorCodeTest extends TestCase
{
    public function test_error_codes_are_exactly_the_nineteen_published_codes(): void
    {
        $this->assertSame([
            'api_key_required',
            'external_origin_not_permitted',
            'unknown_extension',
            'invalid_number',
            'extension_inactive',
            'extension_type_cannot_originate',
            'same_origin_and_destination',
            'voice_not_configured',
            'origin_not_allowed',
            'destination_not_allowed',
            'origin_blocked',
            'destination_blocked',
            'outbound_route_misconfigured',
            'idempotency_key_reused',
            'concurrent_call_limit',
            'rate_limit',
            'voice_provider_unavailable',
            'voice_provider_timeout',
            'service_busy',
        ], array_map(fn ($case) => $case->value, CallOriginationErrorCode::cases()));
    }

    public function test_status_and_outcome_values_are_the_published_ones(): void
    {
        $this->assertSame(
            ['queued', 'placing', 'origin_ringing', 'connected', 'ended', 'failed'],
            array_map(fn ($case) => $case->value, CallOriginationStatus::cases())
        );
        $this->assertSame(
            [
                'answered', 'no_answer', 'busy', 'failed', 'provider_error', 'internal_error', 'cancelled', 'expired',
                'destination_not_allowed', 'destination_blocked', 'outbound_route_misconfigured',
                'origin_not_allowed', 'origin_blocked',
            ],
            array_map(fn ($case) => $case->value, CallOriginationOutcome::cases())
        );
    }
}
