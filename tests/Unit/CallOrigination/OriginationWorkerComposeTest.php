<?php

declare(strict_types=1);

namespace Tests\Unit\CallOrigination;

use PHPUnit\Framework\TestCase;

class OriginationWorkerComposeTest extends TestCase
{
    /** Non-comment, non-blank lines of the service block, trimmed. */
    private function lines(): array
    {
        $compose = file_get_contents(dirname(__DIR__, 3).'/docker-compose.yml.example');
        $this->assertSame(1, preg_match('/^  queue-worker-origination:\n(.*?)(?=^  \S)/ms', $compose, $m));

        return array_values(array_filter(
            array_map('trim', explode("\n", $m[1])),
            static fn (string $l): bool => $l !== '' && $l[0] !== '#',
        ));
    }

    public function test_worker_serves_the_call_origination_queue_with_two_replicas(): void
    {
        $lines = $this->lines();

        $command = current(array_filter($lines, static fn (string $l): bool => str_starts_with($l, 'command:')));
        $this->assertNotFalse($command);
        // shortcut: literal queue name, T-053 switches it to PlaceCallOrigination::QUEUE (class does not exist yet)
        $this->assertStringContainsString('"--queue=call-origination"', $command);
        $this->assertStringContainsString('"--tries=1"', $command);
        $this->assertStringContainsString('"--timeout=20"', $command);

        $this->assertContains('stop_grace_period: 30s', $lines);
        $this->assertContains('replicas: 2', $lines);
        $this->assertContains('memory: 256M', $lines);
        $this->assertContains('memory: 128M', $lines);
        $this->assertContains('- QUEUE_CONNECTION=redis', $lines);
        $this->assertTrue((bool) preg_grep('/^test: \[.*pgrep -f \'artisan queue:work\'/', $lines), 'healthcheck');
        $this->assertContains('restart: unless-stopped', $lines);
    }

    public function test_worker_has_no_tokens_and_no_inherited_environment(): void
    {
        $lines = $this->lines();

        foreach (['DIALER_WORKER_API_TOKEN', 'DIALER_WORKER_API_TOKEN_SECONDARY', 'AMD_WORKER_API_TOKEN', 'ACD_WORKER_API_TOKEN'] as $name) {
            $this->assertContains("- {$name}=", $lines, "{$name} must be overridden empty");
        }
        $this->assertSame([], preg_grep('/TOKEN[A-Z_]*=\S/', $lines), 'a token has a value');
        $this->assertSame([], preg_grep('/^(env_file:|<<:|extends:)/', $lines));
    }
}
