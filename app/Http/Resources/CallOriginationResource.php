<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\CallOrigination;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CallOrigination */
class CallOriginationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->uuid,
            'status' => $this->status->value,
            'outcome' => $this->outcome?->value,
            'origin' => ['type' => $this->origin_type->value, 'number' => $this->origin],
            'destination' => ['type' => $this->destination_type->value, 'number' => $this->destination],
            'api_key_id' => $this->api_key_id,
            'created_at' => $this->created_at?->toIso8601String(),
            'answered_at' => $this->answered_at?->toIso8601String(),
            'ended_at' => $this->ended_at?->toIso8601String(),
        ];
    }
}
