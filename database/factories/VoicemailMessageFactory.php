<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\VoicemailStatus;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\VoicemailMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A stored message by default; the states cover the steps before and instead of it.
 *
 * @extends Factory<VoicemailMessage>
 */
class VoicemailMessageFactory extends Factory
{
    protected $model = VoicemailMessage::class;

    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'extension_id' => fn (array $attributes) => Extension::factory()->state([
                'organization_id' => $attributes['organization_id'],
            ]),
            'left_for_user_id' => null,
            'caller_number' => '+12025550100',
            'session_token' => 'session-'.$this->faker->unique()->numerify('########'),
            'status' => VoicemailStatus::AVAILABLE,
            'source_url' => null,
            'storage_path' => fn (array $attributes) => $attributes['organization_id'].'/voicemail/'.$this->faker->uuid().'.mp3',
            'mime_type' => 'audio/mpeg',
            'duration_seconds' => 12,
        ];
    }

    public function recording(): static
    {
        return $this->state(fn () => [
            'status' => VoicemailStatus::RECORDING,
            'storage_path' => null,
            'mime_type' => null,
            'duration_seconds' => 0,
        ]);
    }

    public function pending(): static
    {
        return $this->state(fn () => [
            'status' => VoicemailStatus::PENDING,
            'source_url' => 'https://recordings.example.com/message.mp3',
            'storage_path' => null,
            'mime_type' => null,
        ]);
    }

    public function unavailable(): static
    {
        return $this->state(fn () => [
            'status' => VoicemailStatus::UNAVAILABLE,
            'storage_path' => null,
            'mime_type' => null,
        ]);
    }
}
