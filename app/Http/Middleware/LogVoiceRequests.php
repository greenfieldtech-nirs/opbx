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
            // sd/sig are the credentials of signed callback URLs (SR-12).
            'payload' => $this->maskNumbers($request->except(['sd', 'sig'])),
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
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function maskNumbers(array $values): array
    {
        $masked = [];
        foreach ($values as $key => $value) {
            $name = strtolower(str_replace(['_', '-'], '', (string) $key));

            $masked[$key] = match (true) {
                in_array($name, self::CORRELATION_KEYS, true) => $value,
                in_array($name, self::PHONE_KEYS, true) && ! is_array($value) => PhoneNumberMask::mask($value),
                is_array($value) => $this->maskNumbers($value),
                is_string($value) => $this->maskString($value, $name),
                is_int($value) || is_float($value) => $this->maskNumericScalar($value),
                default => $value,
            };
        }

        return $masked;
    }

    /**
     * Masks phone numbers in free text, and 5-6 digit runs too unless the key carries an id or an extension.
     * maskInText leaves those short runs alone (extensions); under an unknown key they may be a PIN or account number.
     */
    private function maskString(string $value, string $normalisedKey): string
    {
        $masked = PhoneNumberMask::maskInText($value);

        if (str_ends_with($normalisedKey, 'id') || str_ends_with($normalisedKey, 'extension')) {
            return $masked;
        }

        return preg_replace(self::SHORT_DIGIT_RUN_PATTERN, '***', $masked) ?? '***';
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
