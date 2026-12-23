<?php

declare(strict_types=1);

namespace App\Logging;

use App\Support\PhoneNumberMask;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Throwable;

/**
 * Masks phone numbers (SR-12) in the record message and in exception text and error
 * values of the context, so a failed query that carries a dialed number cannot write
 * it to a log.
 *
 * Only the context keys in TEXT_KEYS are touched, at any depth, plus any exception under
 * any key. Every other value keeps its call-site masking.
 */
class MaskPhoneNumbersProcessor implements ProcessorInterface
{
    private const TEXT_KEYS = ['exception', 'exception_message', 'error', 'message', 'reason', 'trace'];

    private const FAILED = '[redacted]';

    public function __invoke(LogRecord $record): LogRecord
    {
        try {
            return $record->with(
                message: PhoneNumberMask::maskInText($record->message),
                context: $this->maskArray($record->context, false),
            );
        } catch (Throwable $e) {
            // A log call must never fail because of masking: keep the level, drop the text.
            return $record->with(message: self::FAILED, context: ['masking_failed' => $e::class]);
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  bool  $listed  true when the array sits under one of the text keys
     * @return array<array-key, mixed>
     */
    private function maskArray(array $data, bool $listed): array
    {
        foreach ($data as $key => $value) {
            $underTextKey = $listed || (is_string($key) && in_array($key, self::TEXT_KEYS, true));
            $data[$key] = $this->maskValue($value, $underTextKey);
        }

        return $data;
    }

    private function maskValue(mixed $value, bool $underTextKey): mixed
    {
        return match (true) {
            is_array($value) => $this->maskArray($value, $underTextKey),
            $value instanceof Throwable => $this->maskThrowable($value),
            ! $underTextKey || $value === null || is_bool($value) => $value,
            is_string($value), $value instanceof \Stringable => PhoneNumberMask::maskInText((string) $value),
            is_object($value) => PhoneNumberMask::maskInText(json_encode($value, JSON_PARTIAL_OUTPUT_ON_ERROR) ?: $value::class),
            default => strlen((string) $value) >= 7 ? PhoneNumberMask::maskInText((string) $value) : $value,
        };
    }

    /**
     * Same field names as Monolog's JsonFormatter writes for an exception; trace frames
     * carry file, line and function only, never call arguments.
     *
     * @return array<string, mixed>
     */
    private function maskThrowable(Throwable $e): array
    {
        $masked = [
            'class' => $e::class,
            'message' => PhoneNumberMask::maskInText($e->getMessage()),
            'code' => $e->getCode(),
            'file' => $e->getFile().':'.$e->getLine(),
            'trace' => array_map(
                fn (array $frame): string => PhoneNumberMask::maskInText(sprintf(
                    '%s:%s %s%s%s',
                    $frame['file'] ?? '[internal]',
                    $frame['line'] ?? '',
                    $frame['class'] ?? '',
                    $frame['type'] ?? '',
                    $frame['function'] ?? '',
                )),
                $e->getTrace(),
            ),
        ];

        if ($e->getPrevious() !== null) {
            $masked['previous'] = $this->maskThrowable($e->getPrevious());
        }

        return $masked;
    }
}
