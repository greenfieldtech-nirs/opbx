<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Tests\Support\TestEnvironmentGuard;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        // Safety guard: must run BEFORE parent::setUp(), because RefreshDatabase
        // executes migrate:fresh inside it. A cached config (bootstrap/cache/config.php
        // is host-mounted into containers) or a leaked real env var would otherwise
        // wipe the production database. See phpunit.xml force="true" note.
        // The checks live in Tests\Support\TestEnvironmentGuard, shared with the
        // concurrency lane's child processes.
        TestEnvironmentGuard::assertEnvironment();

        parent::setUp();

        // No test may reach a real host: unfaked HTTP calls fail loudly instead of
        // hitting live Cloudonix/customer endpoints (and stay deterministic).
        Http::preventStrayRequests();

        // Redis is shared with the live stack (db0 holds acd:*/dialer:* keys the
        // workers read), so tests must stay on the dedicated test DBs before any
        // test code can write or flush.
        TestEnvironmentGuard::assertRedis();
    }

    /**
     * Runs after the app boots (config resolved incl. .env) and before RefreshDatabase migrates:
     * the cdr_archive connection must also point at opbx_test, never the live archive schema.
     */
    protected function refreshApplication(): void
    {
        parent::refreshApplication();

        TestEnvironmentGuard::assertConnections();
    }

    /**
     * @internal exposed only so the unit test can drive it without booting the app.
     *
     * @param  array<string, mixed>  $urls  label => value; any non-empty value is refused.
     */
    public static function refuseUrlOverrides(array $urls): void
    {
        TestEnvironmentGuard::refuseUrlOverrides($urls);
    }

    protected function tearDown(): void
    {
        // Ensure Mockery is closed before parent tearDown to prevent
        // errors in tearDown from skipping HandleExceptions::flushState().
        // This fixes PHPUnit 11 "did not remove its own error handlers" warnings.
        if (class_exists(\Mockery::class)) {
            try {
                \Mockery::close();
            } catch (\Throwable $e) {
                // Ignore Mockery exceptions – we must still run parent::tearDown()
                // so that HandleExceptions::flushState() cleans up error handlers.
            }
        }

        parent::tearDown();
    }
}
