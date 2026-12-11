<?php

declare(strict_types=1);

namespace Tests\Unit\CloudonixClient;

use App\Models\CloudonixSettings;
use App\Services\CloudonixClient\ApplicationCallResult;
use App\Services\CloudonixClient\CloudonixCallsClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PlaceApplicationCallTest extends TestCase
{
    private const NUMBER = '+15551230001';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cloudonix.api.base_url' => 'https://cx.test',
            'cloudonix.api.timeout' => 30,
            'circuit-breaker.cloudonix.failure_threshold' => 1,
        ]);
        Cache::flush();
        Http::preventStrayRequests();
    }

    private function client(): CloudonixCallsClient
    {
        return new CloudonixCallsClient(
            new CloudonixSettings(['domain_uuid' => 'dom-1', 'domain_api_key' => 'XI-test-key'])
        );
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return ['destination' => self::NUMBER, 'caller-id' => '+15551230002', 'url' => 'https://app.test/cb'];
    }

    public function test_a_200_with_a_token_is_accepted_and_carries_the_token(): void
    {
        Http::fake(['cx.test/*' => Http::response(['token' => 'tok-1'], 200)]);

        $result = $this->client()->placeApplicationCall($this->payload(), 5);

        $this->assertSame(ApplicationCallResult::ACCEPTED, $result->outcome);
        $this->assertSame('tok-1', $result->token);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://cx.test/calls/dom-1/application'
            && $r['destination'] === self::NUMBER);
    }

    /** @return array<string, array{0: int, 1: string}> */
    public static function statusOutcomes(): array
    {
        return [
            '201' => [201, ApplicationCallResult::ACCEPTED],
            '202' => [202, ApplicationCallResult::ACCEPTED],
            '302' => [302, ApplicationCallResult::REFUSED],
        ];
    }

    #[DataProvider('statusOutcomes')]
    public function test_other_statuses_map_to_their_outcome(int $status, string $expected): void
    {
        Http::fake(['cx.test/*' => Http::response(['token' => 't'], $status)]);

        $result = $this->client()->placeApplicationCall($this->payload(), 5);

        $this->assertSame($expected, $result->outcome);
    }

    /** @return array<string, array{0: mixed}> */
    public static function tokenlessBodies(): array
    {
        return ['empty json object' => [[]], 'non-json body' => ['not json']];
    }

    #[DataProvider('tokenlessBodies')]
    public function test_a_2xx_without_a_token_is_accepted_with_a_null_token(mixed $body): void
    {
        Http::fake(['cx.test/*' => Http::response($body, 200)]);

        $result = $this->client()->placeApplicationCall($this->payload(), 5);

        $this->assertSame(ApplicationCallResult::ACCEPTED, $result->outcome);
        $this->assertNull($result->token);
    }

    public function test_a_4xx_is_refused(): void
    {
        Http::fake(['cx.test/*' => Http::response(['error' => 'bad'], 422)]);

        $result = $this->client()->placeApplicationCall($this->payload(), 5);

        $this->assertSame(ApplicationCallResult::REFUSED, $result->outcome);
        $this->assertNull($result->token);
    }

    public function test_a_5xx_is_refused(): void
    {
        Http::fake(['cx.test/*' => Http::response('down', 503)]);

        $result = $this->client()->placeApplicationCall($this->payload(), 5);

        $this->assertSame(ApplicationCallResult::REFUSED, $result->outcome);
    }

    public function test_an_open_breaker_is_refused_and_sends_no_request(): void
    {
        $attempts = 0;
        // A throwing fake is not recorded by Http::assertSentCount, so count attempts here.
        Http::fake(['cx.test/*' => function () use (&$attempts) {
            $attempts++;

            throw new ConnectionException('timed out');
        }]);
        $client = $this->client();
        $client->placeApplicationCall($this->payload(), 5); // one failure opens the breaker (threshold 1)

        $result = $client->placeApplicationCall($this->payload(), 5);

        $this->assertSame(ApplicationCallResult::REFUSED, $result->outcome);
        $this->assertSame(1, $attempts);
    }

    public function test_a_timeout_is_unknown_not_refused(): void
    {
        Http::fake(['cx.test/*' => fn () => throw new ConnectionException('cURL error 28: timed out')]);

        $result = $this->client()->placeApplicationCall($this->payload(), 5);

        $this->assertSame(ApplicationCallResult::UNKNOWN, $result->outcome);
        $this->assertNull($result->token);
    }

    public function test_the_given_timeout_replaces_the_configured_one(): void
    {
        $timeouts = [];
        Http::fake(['cx.test/*' => function (Request $request, array $options) use (&$timeouts) {
            $timeouts[] = $options['timeout'] ?? null;

            return Http::response(['token' => 't'], 200);
        }]);

        $this->client()->placeApplicationCall($this->payload(), 5);

        $this->assertSame([5], $timeouts);
    }

    public function test_the_base_url_follows_config_set_at_runtime(): void
    {
        config(['cloudonix.api.base_url' => 'https://other.test']);
        Http::fake(['other.test/*' => Http::response(['token' => 't'], 200)]);

        $this->client()->placeApplicationCall($this->payload(), 5);

        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://other.test/calls/dom-1/application'));
    }

    public function test_logs_hold_no_full_number_and_no_body(): void
    {
        $lines = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$lines): void {
            $lines[] = $log->message.' '.json_encode($log->context);
        });
        Http::fake(['cx.test/*' => Http::sequence()
            ->push(['detail' => 'SECRET-BODY +15551230001'], 422)
            ->pushFailedConnection('timed out'),
        ]);

        $client = $this->client();
        $client->placeApplicationCall($this->payload(), 5);
        $client->resetCircuitBreaker();
        $client->placeApplicationCall($this->payload(), 5);

        $logged = implode("\n", $lines);
        $this->assertNotSame('', $logged);
        $this->assertStringNotContainsString(self::NUMBER, $logged);
        $this->assertStringNotContainsString('SECRET-BODY', $logged);
    }
}
