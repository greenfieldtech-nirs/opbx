<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\PhoneNumberMask;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Logs the full inbound payload and outbound body for voice-application
 * endpoints (the ones that answer Cloudonix with a CXML document).
 *
 * Must run AFTER TagCallFlowLogs (log.callflow) so both entries inherit the
 * shared log_type=call_flow + session_token context and are picked up by the
 * Alloy/Loki call-flow pipeline.
 */
class LogVoiceRequests
{
    private const MAX_LOGGED_NUMBERS = 20;

    /** A standalone run of exactly 5 or 6 digits; the letter/digit boundary spares hex tokens and UUID groups. */
    private const SHORT_DIGIT_RUN_PATTERN = '/(?<![0-9A-Za-z])\d{5,6}(?![0-9A-Za-z])/';

    /** Raw keys that name an id: `id`, `ring_group_id`, `ring-group-ids`, `ringGroupId`; not `paid` or `valid`. */
    private const ID_KEY_PATTERN = '/(?:^|[_-])[Ii][Dd]s?$|[a-z](?:Id|ID)s?$/';

    private const EXTENSION_SUFFIX = 'extension';

    /**
     * Normalised keys that hold a PIN, entered digits, or a recording's address or id (the address opens
     * without a key; `app-call-data` can carry it). The whole value is masked, whatever its length.
     */
    private const SECRET_KEYS = ['digits', 'pin', 'otp', 'code', 'recordingurl', 'recordingsid', 'rawrecordings', 'recordings', 'appcalldata'];

    /** Normalised (lowercase, no _ or -) payload keys that always hold a phone number. */
    private const PHONE_KEYS = [
        'from', 'to', 'caller', 'called', 'forwardedfrom', 'destination', 'callerid',
        'callernumber', 'callednumber', 'fromnumber', 'tonumber', 'dialednumber', 'origin',
    ];

    /** Normalised keys the audit trail is searched by; never masked. */
    private const CORRELATION_KEYS = ['sessiontoken', 'callsid', 'callid', 'sessionid'];

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route()?->getName();

        Log::info('Voice app request received', [
            'type' => 'HTTP_REQUEST',
            'route' => $route,
            'method' => $request->method(),
            // path() not fullUrl(): queue-dial URLs carry an HMAC signature in the query string.
            'path' => $request->path(),
            // sd/sig/signature are the credentials of signed callback URLs (SR-12).
            'payload' => $this->maskNumbers($request->except(['sd', 'sig', 'signature'])),
        ]);

        $response = $next($request);

        $body = $response->getContent();

        // The CXML itself is not logged (SR-12): it carries dialed numbers. Length and masked numbers only.
        Log::info('Voice app response sent', [
            'type' => 'HTTP_RESPONSE',
            'route' => $route,
            'status' => $response->getStatusCode(),
            'content_type' => $response->headers->get('Content-Type'),
            'body_length' => is_string($body) ? strlen($body) : null,
            'numbers' => is_string($body) ? $this->maskedNumbersIn($body) : [],
        ]);

        return $response;
    }

    /**
     * Known phone keys are masked whole, whatever the value looks like; correlation keys are
     * left alone (the audit trail is searched by them); other strings have numbers masked in place.
     *
     * Secret keys (PIN, digits, ...) are masked whole. Id and extension keys keep short numbers readable,
     * and so do the elements of a list under such a key ($readable and $secret are inherited downwards).
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function maskNumbers(array $values, bool $readable = false, bool $secret = false): array
    {
        $masked = [];
        foreach ($values as $key => $value) {
            $name = strtolower(str_replace(['_', '-'], '', (string) $key));
            // As text, SessionData cannot be masked key by key, and it may hold a recording's address.
            $keyIsSecret = $secret || in_array($name, self::SECRET_KEYS, true) || ($name === 'sessiondata' && is_string($value));
            $keyIsReadable = $readable || $this->isIdOrExtensionKey((string) $key, $name);

            // The secret arms come first: nothing under a secret key stays readable, call ids included.
            $masked[$key] = match (true) {
                $keyIsSecret && is_array($value) => $this->maskNumbers($value, $keyIsReadable, true),
                $keyIsSecret && is_scalar($value) && $value !== '' => '***',
                in_array($name, self::CORRELATION_KEYS, true) => $value,
                in_array($name, self::PHONE_KEYS, true) && ! is_array($value) => PhoneNumberMask::mask($value),
                is_array($value) => $this->maskNumbers($value, $keyIsReadable, false),
                is_string($value) => $this->maskString($value, $keyIsReadable),
                is_int($value) => $this->maskInt($value, $keyIsReadable),
                is_float($value) => $this->maskNumericScalar($value),
                default => $value,
            };
        }

        return $masked;
    }

    /** Decided on the raw key so `paid` or `valid` do not count as ids; `ring_group_id`, `memberIds`, `dialed_extension` do. */
    private function isIdOrExtensionKey(string $rawKey, string $normalisedKey): bool
    {
        return preg_match(self::ID_KEY_PATTERN, $rawKey) === 1 || str_ends_with($normalisedKey, self::EXTENSION_SUFFIX);
    }

    /**
     * Masks phone numbers in free text, and 5-6 digit runs too unless the key is an id or extension key.
     * maskInText leaves those short runs alone (extensions); under an unknown key they may be a PIN or account number.
     */
    private function maskString(string $value, bool $readable): string
    {
        $masked = PhoneNumberMask::maskInText($value);

        if ($readable) {
            return $masked;
        }

        return preg_replace(self::SHORT_DIGIT_RUN_PATTERN, '***', $masked) ?? '***';
    }

    /** An int is masked like its string form; it stays an int when nothing in it is masked. */
    private function maskInt(int $value, bool $readable): int|string
    {
        $text = (string) $value;
        $masked = $this->maskString($text, $readable);

        return $masked === $text ? $value : $masked;
    }

    /** Keeps the numeric type when nothing in the value looks like a phone number. */
    private function maskNumericScalar(int|float $value): int|float|string
    {
        $text = (string) $value;
        $masked = PhoneNumberMask::maskInText($text);

        return $masked === $text ? $value : $masked;
    }

    /**
     * @return array<int, string>
     */
    private function maskedNumbersIn(string $text): array
    {
        return PhoneNumberMask::maskedNumbersIn($text, self::MAX_LOGGED_NUMBERS);
    }
}
