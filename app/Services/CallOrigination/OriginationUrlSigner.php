<?php

declare(strict_types=1);

namespace App\Services\CallOrigination;

use App\Models\CallOrigination;
use App\Services\CloudonixSettingsResolver;

/**
 * Purpose-bound signed callback URLs for a call origination (ADR-0001 decision 4).
 *
 * The HMAC key is derived from APP_KEY with its own label, so a URL signed by any other
 * feature (which signs with APP_KEY itself) never verifies here.
 */
final class OriginationUrlSigner
{
    public const PURPOSE_CONNECT = 'connect';

    public const PURPOSE_STATUS = 'status';

    private const KEY_LABEL = 'call-origination-callback';

    private const GRACE_SECONDS = 60;

    private const ROUTES = [
        self::PURPOSE_CONNECT => 'voice.call-origination-connect',
        self::PURPOSE_STATUS => 'voice.call-origination-status',
    ];

    public function __construct(private readonly CloudonixSettingsResolver $settings) {}

    public function connectUrl(CallOrigination $call): string
    {
        return $this->url(self::PURPOSE_CONNECT, $call, $this->ringWindow());
    }

    public function statusUrl(CallOrigination $call): string
    {
        return $this->url(self::PURPOSE_STATUS, $call, $call->call_cap_seconds + $this->ringWindow());
    }

    /**
     * Verify a callback's `sd` and `sig` for the route being served.
     *
     * @return array{call_origination_id: int, organization_id: int}|null null when invalid, expired or for another purpose
     */
    public function verify(string $purpose, mixed $encodedPayload, mixed $signature): ?array
    {
        // The values come straight from the query string, so an array (?sd[]=x) must be refused, not cast.
        if (! is_string($encodedPayload) || ! is_string($signature)) {
            return null;
        }

        $payload = base64_decode(strtr($encodedPayload, '-_', '+/'), true);

        if (! is_string($payload) || ! hash_equals($this->signature($payload), $signature)) {
            return null;
        }

        $data = json_decode($payload, true);

        if (! is_array($data)
            || ($data['purpose'] ?? null) !== $purpose
            || ! is_int($data['call_origination_id'] ?? null)
            || ! is_int($data['organization_id'] ?? null)
            || ! is_int($data['exp'] ?? null)
            || $data['exp'] < now()->getTimestamp()) {
            return null;
        }

        return [
            'call_origination_id' => $data['call_origination_id'],
            'organization_id' => $data['organization_id'],
        ];
    }

    private function url(string $purpose, CallOrigination $call, int $lifetimeSeconds): string
    {
        $payload = json_encode([
            'purpose' => $purpose,
            'call_origination_id' => $call->id,
            'organization_id' => $call->organization_id,
            'exp' => now()->addSeconds($lifetimeSeconds)->getTimestamp(),
        ], JSON_THROW_ON_ERROR);

        return $this->settings->webhookBaseUrl($call->organization_id).route(self::ROUTES[$purpose], [
            // URL-safe and unpadded: Cloudonix percent-encodes the callback URL again, which breaks a '%3D'.
            'sd' => rtrim(strtr(base64_encode($payload), '+/', '-_'), '='),
            'sig' => $this->signature($payload),
        ], false);
    }

    private function ringWindow(): int
    {
        return (int) config('call_origination.ring_timeout') + self::GRACE_SECONDS;
    }

    private function signature(string $payload): string
    {
        $key = hash_hmac('sha256', self::KEY_LABEL, (string) config('app.key'));

        return hash_hmac('sha256', $payload, $key);
    }
}
