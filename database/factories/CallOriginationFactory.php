<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationPartyType;
use App\Enums\CallOriginationStatus;
use App\Models\CallOrigination;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CallOrigination>
 */
class CallOriginationFactory extends Factory
{
    protected $model = CallOrigination::class;

    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'api_key_id' => null,
            'origin_type' => CallOriginationPartyType::EXTENSION,
            'destination_type' => CallOriginationPartyType::EXTENSION,
            'origin' => '101',
            'destination' => '102',
            'status' => CallOriginationStatus::PLACING,
            'outcome' => null,
            'call_cap_seconds' => 14400,
            'session_token' => null,
            'answered_at' => null,
            'ended_at' => null,
        ];
    }

    public function placing(): static
    {
        return $this->state(fn () => ['status' => CallOriginationStatus::PLACING]);
    }

    public function originRinging(): static
    {
        return $this->state(fn () => [
            'status' => CallOriginationStatus::ORIGIN_RINGING,
            'session_token' => 'session-'.$this->faker->unique()->numerify('########'),
        ]);
    }

    public function connected(): static
    {
        return $this->originRinging()->state(fn () => [
            'status' => CallOriginationStatus::CONNECTED,
            'answered_at' => now(),
        ]);
    }

    public function ended(): static
    {
        return $this->connected()->state(fn () => [
            'status' => CallOriginationStatus::ENDED,
            'outcome' => CallOriginationOutcome::ANSWERED,
            'ended_at' => now(),
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn () => [
            'status' => CallOriginationStatus::FAILED,
            'outcome' => CallOriginationOutcome::FAILED,
            'ended_at' => now(),
        ]);
    }
}
