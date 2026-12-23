<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Masks phone numbers for log output (SR-12): only the last 4 digits survive.
 */
final class PhoneNumberMask
{
    private const VISIBLE_DIGITS = 4;

    private const MIN_NUMBER_DIGITS = 7;

    private const MASK = '***';

    private const REDACTED = '[redacted]';

    // Optional +, then at least 7 digits with spaces, dashes, dots, parentheses or their
    // percent-encoded forms (%20, %2D, ...) between them.
    // The leading branch skips encoded separators that start no number, to keep the mask fast on long input.
    private const NUMBER_PATTERN = '/(?:%20|%2D|%2E|%28|%29)++(*SKIP)(*FAIL)|(?:\+|%2B)?\(?\d(?:(?:[\s().-]|%20|%2D|%2E|%28|%29)*\d){6,}/iu';

    public static function mask(mixed $number): ?string
    {
        if ($number === null || $number === '') {
            return $number;
        }

        if (! is_scalar($number)) {
            return self::REDACTED;
        }

        $digits = preg_replace('/\D/', '', (string) $number) ?? '';

        if ($digits === '') {
            return self::MASK;
        }

        // A bare short number (extension, short code) is not personal data. Anything else
        // below the threshold (a name, a SIP URI) may carry other data and is masked.
        if (strlen($digits) < self::MIN_NUMBER_DIGITS) {
            return preg_match('/^\+?[\d\s().-]+$/', (string) $number) === 1 ? (string) $number : self::MASK;
        }

        return self::MASK.substr($digits, -self::VISIBLE_DIGITS);
    }

    /**
     * Masks every phone number (7+ digits, separators allowed) inside free text such as CXML or a provider body.
     */
    public static function maskInText(string $text): string
    {
        // The /u pattern fails on invalid UTF-8; scrub it so one bad byte does not blank the text.
        return preg_replace_callback(self::NUMBER_PATTERN, fn (array $m) => self::mask($m[0]), mb_scrub($text, 'UTF-8')) ?? self::REDACTED;
    }

    /**
     * @return array<int, string> the masked numbers found in the text, in order
     */
    public static function maskedNumbersIn(string $text, int $limit): array
    {
        preg_match_all(self::NUMBER_PATTERN, $text, $matches);

        return array_map(fn (string $number) => self::mask($number), array_slice($matches[0], 0, $limit));
    }
}
