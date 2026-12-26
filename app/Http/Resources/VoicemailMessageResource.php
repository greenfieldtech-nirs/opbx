<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\VoicemailStatus;
use App\Models\VoicemailMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The fields are listed one by one: the model holds a secret address and a storage path (SR-40).
 *
 * @mixin VoicemailMessage
 */
class VoicemailMessageResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'caller_number' => $this->caller_number,
            'extension' => [
                'id' => $this->extension->id,
                'extension_number' => $this->extension->extension_number,
                'has_user' => $this->extension->mailboxUserId() !== null,
            ],
            'received_at' => $this->created_at->toIso8601String(),
            'duration_seconds' => $this->duration_seconds,
            'state' => $this->heard_at === null ? 'new' : 'heard',
            'audio_available' => $this->status !== VoicemailStatus::UNAVAILABLE,
        ];
    }
}
