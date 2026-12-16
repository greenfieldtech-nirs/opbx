<?php

declare(strict_types=1);

namespace Tests\Unit\Logging;

use App\Logging\MaskPhoneNumbersProcessor;
use Illuminate\Database\QueryException;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\TestCase;

class MaskPhoneNumbersProcessorTest extends TestCase
{
    private const NUMBER = '5550100123';

    private function record(array $context = [], string $message = 'test', Level $level = Level::Error): LogRecord
    {
        return new LogRecord(
            datetime: new \DateTimeImmutable,
            channel: 'test',
            level: $level,
            message: $message,
            context: $context,
        );
    }

    private function queryException(): QueryException
    {
        return new QueryException(
            'mysql',
            'select * from extensions where extension_number = ?',
            [self::NUMBER],
            new \PDOException('SQLSTATE[HY000]: General error'),
        );
    }

    public function test_masks_a_number_in_the_record_message_and_keeps_the_level(): void
    {
        $record = (new MaskPhoneNumbersProcessor)($this->record([], 'lookup failed for '.self::NUMBER, Level::Warning));

        $this->assertSame('lookup failed for ***0123', $record->message);
        $this->assertSame(Level::Warning, $record->level);
    }

    public function test_replaces_an_exception_by_a_masked_array_that_keeps_class_code_file_and_line(): void
    {
        $exception = $this->queryException();

        $masked = (new MaskPhoneNumbersProcessor)($this->record(['exception' => $exception, 'call_id' => 'c-1']))->context['exception'];

        $this->assertSame(QueryException::class, $masked['class']);
        $this->assertSame((int) $exception->getCode(), $masked['code']);
        $this->assertSame($exception->getFile().':'.$exception->getLine(), $masked['file']);
        $this->assertStringContainsString('***0123', $masked['message']);
        $this->assertStringNotContainsString(self::NUMBER, json_encode($masked));
        $this->assertNotEmpty($masked['trace']);
        $this->assertContainsOnlyString($masked['trace']);
    }

    public function test_masks_a_number_inside_a_trace_frame(): void
    {
        $exception = new \RuntimeException('x');
        (new \ReflectionProperty(\Exception::class, 'trace'))->setValue($exception, [['file' => '/app/'.self::NUMBER.'.php', 'line' => 3, 'function' => 'run']]);

        $masked = (new MaskPhoneNumbersProcessor)($this->record(['exception' => $exception]))->context['exception'];

        $this->assertSame(['/app/***0123.php:3 run'], $masked['trace']);
    }

    public function test_masks_a_previous_exception(): void
    {
        $exception = new \RuntimeException('outer', 2, new \LogicException('inner '.self::NUMBER, 7));

        $masked = (new MaskPhoneNumbersProcessor)($this->record(['exception' => $exception]))->context['exception'];

        $this->assertSame(\LogicException::class, $masked['previous']['class']);
        $this->assertSame(7, $masked['previous']['code']);
        $this->assertSame('inner ***0123', $masked['previous']['message']);
        $this->assertStringNotContainsString(self::NUMBER, json_encode($masked));
    }

    public function test_masks_an_error_string_and_the_other_listed_keys(): void
    {
        $context = (new MaskPhoneNumbersProcessor)($this->record([
            'error' => 'cannot reach '.self::NUMBER,
            'message' => 'to '.self::NUMBER,
            'reason' => 'busy '.self::NUMBER,
        ]))->context;

        $this->assertSame('cannot reach ***0123', $context['error']);
        $this->assertSame('to ***0123', $context['message']);
        $this->assertSame('busy ***0123', $context['reason']);
    }

    public function test_masks_a_nested_error_at_any_depth(): void
    {
        $context = (new MaskPhoneNumbersProcessor)($this->record([
            'response' => ['error' => ['detail' => 'no route '.self::NUMBER]],
            'error' => ['items' => ['one '.self::NUMBER]],
        ]))->context;

        $this->assertSame('no route ***0123', $context['response']['error']['detail']);
        $this->assertSame('one ***0123', $context['error']['items'][0]);
    }

    public function test_leaves_other_keys_short_values_and_non_text_values_alone(): void
    {
        $context = (new MaskPhoneNumbersProcessor)($this->record([
            'from_extension' => '1001',
            'to' => self::NUMBER,
            'error' => 'extension 101 busy',
            'reason' => 42,
            'message' => null,
        ]))->context;

        $this->assertSame('1001', $context['from_extension']);
        $this->assertSame(self::NUMBER, $context['to'], 'other keys keep their call-site masking');
        $this->assertSame('extension 101 busy', $context['error']);
        $this->assertSame(42, $context['reason']);
        $this->assertNull($context['message']);
    }

    public function test_an_ip_address_is_masked_only_inside_the_listed_keys(): void
    {
        $context = (new MaskPhoneNumbersProcessor)($this->record([
            'ip' => '10.0.12.34',
            'error' => 'connect to 10.0.12.34 refused',
        ]))->context;

        $this->assertSame('10.0.12.34', $context['ip']);
        $this->assertSame('connect to ***1234 refused', $context['error']);
    }
}
