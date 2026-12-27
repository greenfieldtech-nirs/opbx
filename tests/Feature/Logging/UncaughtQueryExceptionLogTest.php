<?php

declare(strict_types=1);

namespace Tests\Feature\Logging;

use App\Models\CloudonixSettings;
use App\Models\Organization;
use App\Services\VoiceRouting\VoiceRoutingCacheService;
use App\Services\VoiceRouting\VoiceRoutingManager;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * SR-12 / T-072: a number inside an exception or an error value never reaches the
 * files the real `single`, `daily` and `json` channels write.
 */
class UncaughtQueryExceptionLogTest extends TestCase
{
    use RefreshDatabase;

    private const DOMAIN = 'log-mask.cloudonix.net';

    private const KEY = 'log-mask-requests-api-key-1234567890';

    private const DIGITS = '5550100123';

    private string $logDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logDir = sys_get_temp_dir().'/t072-'.bin2hex(random_bytes(6));
        mkdir($this->logDir);

        config([
            'logging.default' => 'stack',
            'logging.channels.stack.channels' => ['single', 'json'],
            'logging.channels.single.path' => $this->logDir.'/single.log',
            'logging.channels.daily.path' => $this->logDir.'/daily.log',
            'logging.channels.json.with.stream' => $this->logDir.'/json.log',
        ]);
        $this->app->forgetInstance('log');
        Log::clearResolvedInstance('log');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->logDir.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->logDir);

        parent::tearDown();
    }

    private function queryException(): QueryException
    {
        return new QueryException(
            'mysql',
            'select * from extensions where extension_number = ?',
            [self::DIGITS],
            new \PDOException('SQLSTATE[HY000]: General error'),
        );
    }

    /** @return string everything the test wrote to the given channel files, or all of them */
    private function written(string ...$names): string
    {
        $files = $names === [] ? glob($this->logDir.'/*') : array_map(fn (string $n) => glob($this->logDir.'/'.$n.'*.log')[0] ?? '', $names);

        return implode("\n", array_map(fn (string $f) => $f === '' ? '' : (string) file_get_contents($f), $files ?: []));
    }

    /** @return array<string, array{string}> */
    public static function channels(): array
    {
        return ['single' => ['single'], 'daily' => ['daily'], 'json' => ['json']];
    }

    #[DataProvider('channels')]
    public function test_an_error_string_is_masked_on_the_channel(string $channel): void
    {
        Log::channel($channel)->warning('lookup failed '.self::DIGITS, ['error' => 'no route for '.self::DIGITS, 'call_id' => 'c-1']);

        $written = $this->written($channel);
        $this->assertStringNotContainsString(self::DIGITS, $written);
        $this->assertStringContainsString('***0123', $written);
        $this->assertStringContainsString('c-1', $written);
    }

    #[DataProvider('channels')]
    public function test_an_exception_is_masked_on_the_channel_and_keeps_class_and_file(string $channel): void
    {
        Log::channel($channel)->error('lookup failed', ['exception' => $this->queryException()]);

        $written = $this->written($channel);
        $this->assertStringNotContainsString(self::DIGITS, $written);
        $this->assertStringContainsString('***0123', $written);
        $this->assertStringContainsString('QueryException', $written);
        $this->assertStringContainsString('UncaughtQueryExceptionLogTest.php', $written);
    }

    /** @return array<string, array{string}> */
    public static function fileChannels(): array
    {
        return ['single' => ['single'], 'daily' => ['daily']];
    }

    #[DataProvider('fileChannels')]
    public function test_a_placeholder_is_filled_before_the_mask_runs(string $channel): void
    {
        Log::channel($channel)->info('dialed {to}', ['to' => self::DIGITS]);

        $line = strtok($this->written($channel), "\n");
        $this->assertStringContainsString('dialed ***0123', $line);
        $this->assertStringNotContainsString('dialed '.self::DIGITS, $line);
    }

    public function test_single_keeps_a_readable_stack_trace(): void
    {
        Log::channel('single')->error('lookup failed', ['exception' => $this->queryException()]);

        $written = $this->written('single');
        $this->assertStringContainsString('.ERROR: lookup failed', $written);
        $this->assertMatchesRegularExpression('#"trace":\["[^"]+\.php:\d+ #', $written);
    }

    public function test_json_keeps_the_fields_the_log_pipeline_reads_and_the_exception_fields(): void
    {
        Log::channel('json')->error('lookup failed', ['exception' => $this->queryException(), 'call_id' => 'c-1', 'org_id' => 7]);

        $line = json_decode(trim($this->written('json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('error', $line['level']);
        $this->assertSame('c-1', $line['call_id']);
        $this->assertSame(7, $line['org_id']);
        $this->assertNotEmpty($line['ts']);
        $this->assertSame(QueryException::class, $line['exception']['class']);
        $this->assertNotEmpty($line['exception']['trace']);
        $this->assertStringContainsString('UncaughtQueryExceptionLogTest.php', $line['exception']['file']);
    }

    public function test_a_plain_warning_with_an_error_string_is_masked_on_every_stack_channel(): void
    {
        Log::warning('x', ['error' => 'cannot reach '.self::DIGITS]);

        $this->assertStringNotContainsString(self::DIGITS, $this->written());
        $this->assertStringContainsString('***0123', $this->written('single'));
        $this->assertStringContainsString('***0123', $this->written('json'));
    }

    public function test_a_database_fault_in_the_voice_route_answers_cxml_and_logs_no_full_number(): void
    {
        CloudonixSettings::factory()->create([
            'organization_id' => Organization::factory()->create()->id,
            'domain_name' => self::DOMAIN,
            'domain_requests_api_key' => self::KEY,
        ]);
        $exception = $this->queryException();
        $this->mock(VoiceRoutingManager::class, function ($mock) use ($exception): void {
            $mock->shouldReceive('handleInbound')->andThrow($exception);
        });

        $response = $this->postJson('/api/voice/route', [
            'CallSid' => 'mask-call-1', 'From' => '1001', 'To' => '+1'.self::DIGITS, 'Domain' => self::DOMAIN, 'Direction' => 'subscriber',
        ], ['Authorization' => 'Bearer '.self::KEY]);

        $response->assertOk();
        $this->assertStringContainsString('<Hangup', $response->getContent());
        $written = $this->written();
        $this->assertStringContainsString('QueryException', $written);
        $this->assertStringNotContainsString(self::DIGITS, $written);
        $this->assertStringContainsString('***0123', $this->written('single'));
        $this->assertStringContainsString('***0123', $this->written('json'));
    }

    public function test_the_extension_lookup_fallback_warning_is_masked(): void
    {
        Cache::shouldReceive('remember')->once()->andThrow($this->queryException());

        app(VoiceRoutingCacheService::class)->getExtension(1, '1001');

        $written = $this->written();
        $this->assertStringContainsString('Cache unavailable, falling back to database', $written);
        $this->assertStringNotContainsString(self::DIGITS, $written);
    }
}
