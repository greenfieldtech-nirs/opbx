<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class PhpIniTest extends TestCase
{
    public function test_exception_traces_hide_argument_values(): void
    {
        $ini = file_get_contents(dirname(__DIR__, 2).'/docker/php/php.ini');

        $this->assertSame(1, preg_match('/^zend\.exception_ignore_args\s*=\s*(\S+)\s*$/m', $ini, $m));
        $this->assertSame('On', $m[1]);
    }
}
