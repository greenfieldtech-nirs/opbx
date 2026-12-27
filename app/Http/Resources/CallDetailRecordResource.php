<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * API resource for CallDetailRecord model.
 *
 * Transforms CDR data into a standardized JSON response format.
 */
class CallDetailRecordResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'organization_id' => $this->organization_id,

            // Session information
            'session_timestamp' => $this->session_timestamp?->toIso8601String(),
            'session_token' => $this->session_token,
            'session_id' => $this->session_id,

            // Call participants: the extension the call belongs to; `from` is the Caller ID it presented
            'extension_number' => $this->extension_number,
            'from' => $this->from,
            'to' => $this->to,
            'direction' => $this->direction,

            // Call details
            'disposition' => $this->disposition,
            'duration' => $this->duration,
            'duration_formatted' => $this->formatted_duration,
            'billsec' => $this->billsec,
            'billsec_formatted' => $this->formatted_billsec,
            'call_id' => $this->call_id,

            // Session timing
            'call_start_time' => $this->call_start_time?->toIso8601String(),
            'call_end_time' => $this->call_end_time?->toIso8601String(),
            'call_answer_time' => $this->call_answer_time?->toIso8601String(),
            'status' => $this->status,
            'went_to_voicemail' => $this->went_to_voicemail,

            // Routing information
            'domain' => $this->domain,
            'subscriber' => $this->subscriber,
            'user_full_name' => $this->resource->relationLoaded('extension')
                ? ($this->extension?->user?->name ?? 'Unassigned User')
                : 'Unassigned User',
            'cx_trunk_id' => $this->cx_trunk_id,
            'application' => $this->application,
            'route' => $this->route,
            'vapp_server' => $this->vapp_server,

            // Cost information
            'rated_cost' => $this->rated_cost ? (float) $this->rated_cost : null,
            'approx_cost' => $this->approx_cost ? (float) $this->approx_cost : null,
            'sell_cost' => $this->sell_cost ? (float) $this->sell_cost : null,

            // AMD status indicator
            'amd_status' => $this->amd_status,
            'amd_result' => $this->amd_result,
            'amd_confidence' => $this->amd_confidence ? (float) $this->amd_confidence : null,

            // Call recording
            'recording_status' => $this->recording_status,
            'recording_duration' => $this->recording_duration,
            // Only roles allowed to play (D13) see the player.
            'has_recording' => $this->recording_status === 'available'
                && (bool) $request->user()?->can('playRecording', $this->resource),

            // Complete raw CDR (only when explicitly requested via ?include=raw_cdr)
            'raw_cdr' => $this->when(
                $request->input('include') === 'raw_cdr',
                $this->raw_cdr
            ),

            // API-originated call (T-020); null for a normal CDR
            'call_origination' => $this->when(
                $this->resource->relationLoaded('callOrigination'),
                fn () => $this->callOrigination === null ? null : [
                    'id' => $this->callOrigination->uuid,
                    'api_key_id' => $this->callOrigination->api_key_id,
                    'origin' => ['type' => $this->callOrigination->origin_type->value, 'number' => $this->callOrigination->origin],
                    'destination' => ['type' => $this->callOrigination->destination_type->value, 'number' => $this->callOrigination->destination],
                    'outcome' => $this->callOrigination->outcome?->value,
                ]
            ),

            // Timestamps
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
