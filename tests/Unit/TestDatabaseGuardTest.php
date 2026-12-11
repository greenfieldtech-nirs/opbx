<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase as PhpUnitTestCase;
use RuntimeException;
use Tests\TestCase;

/** Plain PHPUnit case on purpose: no app boot, no database or Redis connection. */
class TestDatabaseGuardTest extends PhpUnitTestCase
{
    public function test_empty_urls_are_accepted(): void
    {
        TestCase::assertNoUrlOverrides(['DB_URL (env source 0)' => null, 'REDIS_URL (env source 1)' => '']);

        $this->addToAssertionCount(1);
    }

    public function test_non_empty_db_url_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DB_URL');

        TestCase::assertNoUrlOverrides(['DB_URL (env source 0)' => 'mysql://u:p@other-host/other_db']);
    }

    public function test_non_empty_redis_url_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REDIS_URL');

        TestCase::assertNoUrlOverrides(['REDIS_URL (env source 0)' => 'redis://other-host:6379/0']);
    }

    public function test_non_empty_configured_connection_url_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('database.connections.mysql.url');

        TestCase::assertNoUrlOverrides(['database.connections.mysql.url' => 'mysql://x@y/z']);
    }
}
