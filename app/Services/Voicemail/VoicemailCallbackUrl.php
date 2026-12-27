<?php

declare(strict_types=1);

namespace App\Services\Voicemail;

use App\Models\Extension;
use App\Models\VoicemailMessage;
use App\Services\CloudonixSettingsResolver;

/**
 * Purpose-bound signed voicemail callback URLs (ADR-0006 decision 7).
 *
 * The HMAC key is derived from APP_KEY with its own label, so a URL signed by any other
 * feature never verifies here. The signature covers the content of `sd` only: Cloudonix
 * adds its own fields to the query.
 */
final class VoicemailCallbackUrl
{
    public const PURPOSE_DIAL_RESULT = 'dial-result';

    public const PURPOSE_RECORDED = 'recorded';

    private const KEY_LABEL = 'voicemail-callback';

    private const VALID_SECONDS = 86400;

    private const ROUTES = [
        self::PURPOSE_DIAL_RESULT => 'voice.voicemail-dial-result',
        self::PURPOSE_RECORDED => 'voice.voicemail-recorded',
    ];

    public function __construct(private readonly CloudonixSettingsResolver $settings) {}

    public function dialResult(Extension $extension, #[\SensitiveParameter] ?string $sessionToken): string
    {
        return $this->url(self::PURPOSE_DIAL_RESULT, (int) $extension->organization_id, [
            'extension_id' => $extension->id,
            'session_token' => $sessionToken,
        ]);
    }

    public function recorded(VoicemailMessage $message): string
    {
        return $this->url(self::PURPOSE_RECORDED, (int) $message->organization_id, ['message_id' => $message->id]);
    }

    /**
     * Verify a callback's `sd` and `sig` for the route being served.
     *
     * @return array<string, mixed>|null the signed payload; null when invalid, expired or for another purpose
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

        return ($data['purpose'] ?? null) === $purpose && ($data['exp'] ?? 0) >= now()->getTimestamp() ? $data : null;
    }

    /**
     * @param  array<string, int|string|null>  $ids
     */
    private function url(string $purpose, int $organizationId, array $ids): string
    {
        $payload = json_encode($ids + [
            'purpose' => $purpose,
            'organization_id' => $organizationId,
            'exp' => now()->addSeconds(self::VALID_SECONDS)->getTimestamp(),
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);

        return $this->settings->webhookBaseUrl($organizationId).route(self::ROUTES[$purpose], [
            // URL-safe and unpadded: Cloudonix percent-encodes callback URLs again, which breaks a '%3D'.
            'sd' => rtrim(strtr(base64_encode($payload), '+/', '-_'), '='),
            'sig' => $this->signature($payload),
        ], false);
    }

    private function signature(string $payload): string
    {
        $key = hash_hmac('sha256', self::KEY_LABEL, (string) config('app.key'));

        return hash_hmac('sha256', $payload, $key);
    }
}
