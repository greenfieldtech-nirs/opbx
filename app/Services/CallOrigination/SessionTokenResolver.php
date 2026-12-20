<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use Illuminate\Http\Request;

/**
 * Reads the Cloudonix session token from a webhook request.
 *
 * Token locations differ per endpoint: voice webhooks use `Session`,
 * status/session-update webhooks use `token`, CDR nests it at
 * `session.token`, and queue callbacks carry it inside the `session_data`
 * JSON as `call_id` (QueueCall.call_id IS the session token).
 */
class SessionTokenResolver
{
    public function fromRequest(Request $request): ?string
    {
        $token = $request->input('Session')
            ?? $request->input('token')
            ?? $request->input('session.token')
            ?? $request->input('session_token');

        if (is_string($token) && $token !== '') {
            return $token;
        }

        // Queue callbacks: token lives in the session_data JSON blob.
        $sessionData = $request->input('session_data') ?? $request->input('SessionData');
        if (is_string($sessionData) && $sessionData !== '') {
            $decoded = json_decode($sessionData, true);
            $callId = is_array($decoded) ? ($decoded['call_id'] ?? null) : null;

            return is_string($callId) && $callId !== '' ? $callId : null;
        }

        return null;
    }
}
