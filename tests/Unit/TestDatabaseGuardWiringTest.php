<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase as PhpUnitTestCase;
use RuntimeException;
use Tests\TestCase;

/**
 * Proves the guard is wired into Tests\TestCase. Every path throws before any
 * database connection is opened: the setUp guard runs before parent::setUp(), and
 * the refreshApplication guard only boots the app and reads config.
 */
class TestDatabaseGuardWiringTest extends PhpUnitTestCase
{
    /** @var array<string, mixed> */
    private array $serverBackup;

    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
    }

    public function test_set_up_refuses_a_db_url_in_the_environment(): void
    {
        $_SERVER['DB_URL'] = 'mysql://u:p@other-host/other_db';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DB_URL');

        $this->guardedCase()->runSetUp();
    }

    public function test_set_up_refuses_a_redis_url_in_the_environment(): void
    {
        $_SERVER['REDIS_URL'] = 'redis://other-host:6379/0';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REDIS_URL');

        $this->guardedCase()->runSetUp();
    }

    public function test_refresh_application_refuses_a_non_test_db_host(): void
    {
        $_SERVER['DB_HOST'] = 'prod-db.example.com';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not the mysql test service');

        $this->guardedCase()->runRefreshApplication();
    }

    public function test_refresh_application_refuses_a_connection_url(): void
    {
        $_SERVER['DB_URL'] = 'mysql://u:p@other-host/other_db';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('connection URL');

        $this->guardedCase()->runRefreshApplication();
    }

    private function guardedCase(): object
    {
        return new class('wiring') extends TestCase
        {
            public function runSetUp(): void
            {
                $this->setUp();
            }

            public function runRefreshApplication(): void
            {
                try {
                    $this->refreshApplication();
                } finally {
                    // The app was booted before the guard threw: release its error/exception handlers.
                    $this->tearDown();
                }
            }
        };
    }
}
