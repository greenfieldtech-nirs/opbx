<?php

declare(strict_types=1);

namespace Tests\Unit\CallOrigination;

use PHPUnit\Framework\TestCase;

class OriginationWorkerComposeTest extends TestCase
{
    private function service(): string
    {
        $compose = file_get_contents(dirname(__DIR__, 3).'/docker-compose.yml.example');
        $this->assertSame(1, preg_match('/^  queue-worker-origination:\n(.*?)(?=^  \S)/ms', $compose, $m));

        return $m[1];
    }

    public function test_worker_serves_the_call_origination_queue_with_two_processes(): void
    {
        $service = $this->service();

        // shortcut: literal queue name, T-053 switches it to PlaceCallOrigination::QUEUE (class does not exist yet)
        $this->assertStringContainsString('--queue=call-origination"', $service);
        $this->assertStringContainsString('replicas: 2', $service);
        $this->assertStringContainsString('--tries=1', $service);
        $this->assertStringNotContainsString('WORKER_API_TOKEN', $service);
    }
}
