<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Requests;

use App\Http\Requests\Voice\NormalizesHiddenCaller;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NormalizesHiddenCallerTest extends TestCase
{
    /** @return array<string, array{mixed, ?string}> */
    public static function callers(): array
    {
        return [
            'number' => ['+12025550100', '+12025550100'],
            'extension' => ['1001', '1001'],
            'trailing line break' => ["+12025550100\n", null],
            'markup' => ['<b>1001</b>', null],
            'array' => [['1001'], null],
        ];
    }

    #[DataProvider('callers')]
    public function test_only_a_plain_number_is_a_caller_number(mixed $from, ?string $expected): void
    {
        $rule = new class
        {
            use NormalizesHiddenCaller;

            public static function check(mixed $from): ?string
            {
                return self::callerNumber($from);
            }
        };

        $this->assertSame($expected, $rule::check($from));
    }
}
