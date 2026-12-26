<?php

declare(strict_types=1);

namespace App\Services\CloudonixClient;

use App\Support\PhoneNumberMask;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Cloudonix API client for call management operations.
 *
 * Handles call initiation, status retrieval, CDR fetching, and call controls
 * like hangup operations.
 *
 * @see https://developers.cloudonix.com/cloudonixRestOpenAPI#/operations/initiateCall
 */
class CloudonixCallsClient extends CloudonixBaseClient
{
    /**
     * Get call status by call ID.
     *
     * @param  string  $callId  The Cloudonix call ID
     * @return array<string, mixed>|null
     */
    public function getCallStatus(string $callId): ?array
    {
        $cacheKey = "cloudonix:call_status:{$callId}";

        return $this->withCircuitBreaker(
            callback: function () use ($callId, $cacheKey) {
                try {
                    $response = $this->client()
                        ->get("/calls/{$callId}");

                    if ($response->successful()) {
                        $data = $response->json();

                        // Cache successful responses for 30 seconds
                        Cache::put($cacheKey, $data, now()->addSeconds(30));

                        return $data;
                    }

                    Log::warning('Failed to get call status from Cloudonix', [
                        'call_id' => $callId,
                        'status' => $response->status(),
                        'body' => PhoneNumberMask::maskInText($response->body()),
                    ]);

                    return null;
                } catch (\Exception $e) {
                    Log::error('Exception while getting call status from Cloudonix', [
                        'call_id' => $callId,
                        'exception' => PhoneNumberMask::maskInText($e->getMessage()),
                    ]);

                    throw $e;
                }
            },
            cacheKey: $cacheKey,
            fallbackValue: null
        );
    }

    /**
     * Get CDR (Call Detail Record) by call ID.
     *
     * @param  string  $callId  The Cloudonix call ID
     * @return array<string, mixed>|null
     */
    public function getCallCdr(string $callId): ?array
    {
        $cacheKey = "cloudonix:cdr:{$callId}";

        return $this->withCircuitBreaker(
            callback: function () use ($callId, $cacheKey) {
                try {
                    $response = $this->client()
                        ->get("/calls/{$callId}/cdr");

                    if ($response->successful()) {
                        $data = $response->json();

                        // Cache CDRs for 5 minutes (they don't change once created)
                        Cache::put($cacheKey, $data, now()->addMinutes(5));

                        return $data;
                    }

                    Log::warning('Failed to get CDR from Cloudonix', [
                        'call_id' => $callId,
                        'status' => $response->status(),
                        'body' => PhoneNumberMask::maskInText($response->body()),
                    ]);

                    return null;
                } catch (\Exception $e) {
                    Log::error('Exception while getting CDR from Cloudonix', [
                        'call_id' => $callId,
                        'exception' => PhoneNumberMask::maskInText($e->getMessage()),
                    ]);

                    throw $e;
                }
            },
            cacheKey: $cacheKey,
            fallbackValue: null
        );
    }

    /**
     * Hangup a call.
     *
     * @param  string  $callId  The Cloudonix call ID
     */
    public function hangupCall(string $callId): bool
    {
        return $this->withCircuitBreaker(
            callback: function () use ($callId) {
                try {
                    $response = $this->client()
                        ->delete("/calls/{$callId}");

                    if ($response->successful()) {
                        Log::info('Successfully hung up call', [
                            'call_id' => $callId,
                        ]);

                        return true;
                    }

                    Log::warning('Failed to hangup call', [
                        'call_id' => $callId,
                        'status' => $response->status(),
                        'body' => PhoneNumberMask::maskInText($response->body()),
                    ]);

                    return false;
                } catch (\Exception $e) {
                    Log::error('Exception while hanging up call', [
                        'call_id' => $callId,
                        'exception' => PhoneNumberMask::maskInText($e->getMessage()),
                    ]);

                    throw $e;
                }
            },
            cacheKey: null, // No caching for write operations
            fallbackValue: false
        );
    }

    /**
     * Get list of calls with optional filters.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>|null
     */
    public function listCalls(array $filters = []): ?array
    {
        $cacheKey = 'cloudonix:calls:'.md5(json_encode($filters));

        return $this->withCircuitBreaker(
            callback: function () use ($filters, $cacheKey) {
                try {
                    $response = $this->client()
                        ->get('/calls', $filters);

                    if ($response->successful()) {
                        $data = $response->json();

                        // Cache call lists for 10 seconds (they change frequently)
                        Cache::put($cacheKey, $data, now()->addSeconds(10));

                        return $data;
                    }

                    Log::warning('Failed to list calls from Cloudonix', [
                        'filters' => PhoneNumberMask::maskInText(json_encode($filters)),
                        'status' => $response->status(),
                        'body' => PhoneNumberMask::maskInText($response->body()),
                    ]);

                    return null;
                } catch (\Exception $e) {
                    Log::error('Exception while listing calls from Cloudonix', [
                        'filters' => PhoneNumberMask::maskInText(json_encode($filters)),
                        'exception' => PhoneNumberMask::maskInText($e->getMessage()),
                    ]);

                    throw $e;
                }
            },
            cacheKey: $cacheKey,
            fallbackValue: []
        );
    }

    /**
     * Initiate an outbound call via Cloudonix API.
     *
     * Makes a POST request to /calls to initiate an outbound call.
     *
     * @see https://developers.cloudonix.com/cloudonixRestOpenAPI#/operations/initiateCall
     *
     * @param  string  $from  Caller ID (E.164 format)
     * @param  string  $to  Destination number (E.164 format)
     * @param  string  $trunk  Outbound trunk name
     * @param  array<string, mixed>  $options  Optional parameters:
     *                                         - timeout: int (1-300 seconds)
     *                                         - execute: string ('connected' or 'immediately')
     *                                         - timeLimit: int (30-14400 seconds)
     *                                         - recording: bool
     *                                         - recordingStatusCallback: string
     *                                         - recordingStatusCallbackEvent: string
     *                                         - trim: string
     *                                         - machineDetection: string ('Enabled' or 'DetectMessageEnd')
     *                                         - machineDetectionTimeout: int (5-120 seconds)
     *                                         - machineDetectionSpeechThreshold: int (500-5000 ms)
     *                                         - machineDetectionSpeechEndThreshold: int (500-5000 ms)
     *                                         - machineDetectionSilenceTimeout: int (500-10000 ms)
     * @return array<string, mixed>|null Call session data or null on failure
     */
    public function initiateCall(string $from, string $to, string $trunk, array $options = []): ?array
    {
        return $this->withCircuitBreaker(
            callback: function () use ($from, $to, $trunk, $options) {
                try {
                    $payload = [
                        'from' => $from,
                        'to' => $to,
                        'trunk' => $trunk,
                    ];

                    // Add optional parameters
                    if (isset($options['timeout'])) {
                        $payload['timeout'] = $options['timeout'];
                    }

                    if (isset($options['execute'])) {
                        $payload['execute'] = $options['execute'];
                    }

                    if (isset($options['timeLimit'])) {
                        $payload['timeLimit'] = $options['timeLimit'];
                    }

                    if (isset($options['deadline'])) {
                        $payload['deadline'] = $options['deadline'];
                    }

                    if (isset($options['recording'])) {
                        $payload['recording'] = $options['recording'];

                        if (isset($options['recordingStatusCallback'])) {
                            $payload['recordingStatusCallback'] = $options['recordingStatusCallback'];
                        }

                        if (isset($options['recordingStatusCallbackEvent'])) {
                            $payload['recordingStatusCallbackEvent'] = $options['recordingStatusCallbackEvent'];
                        }

                        if (isset($options['trim'])) {
                            $payload['trim'] = $options['trim'];
                        }
                    }

                    // Answering Machine Detection
                    if (isset($options['machineDetection'])) {
                        $payload['machineDetection'] = $options['machineDetection'];

                        if (isset($options['machineDetectionTimeout'])) {
                            $payload['machineDetectionTimeout'] = $options['machineDetectionTimeout'];
                        }

                        if (isset($options['machineDetectionSpeechThreshold'])) {
                            $payload['machineDetectionSpeechThreshold'] = $options['machineDetectionSpeechThreshold'];
                        }

                        if (isset($options['machineDetectionSpeechEndThreshold'])) {
                            $payload['machineDetectionSpeechEndThreshold'] = $options['machineDetectionSpeechEndThreshold'];
                        }

                        if (isset($options['machineDetectionSilenceTimeout'])) {
                            $payload['machineDetectionSilenceTimeout'] = $options['machineDetectionSilenceTimeout'];
                        }
                    }

                    Log::info('Initiating outbound call via Cloudonix', [
                        'from' => PhoneNumberMask::mask($from),
                        'to' => PhoneNumberMask::mask($to),
                        'trunk' => $trunk,
                        'has_amd' => isset($options['machineDetection']),
                        'has_recording' => isset($options['recording']),
                    ]);

                    $response = $this->client()
                        ->post('/calls', $payload);

                    if ($response->successful()) {
                        $data = $response->json();

                        Log::info('Successfully initiated outbound call', [
                            'from' => PhoneNumberMask::mask($from),
                            'to' => PhoneNumberMask::mask($to),
                            'call_id' => $data['callId'] ?? null,
                            'session_token' => $data['sessionToken'] ?? null,
                        ]);

                        return $data;
                    }

                    Log::warning('Failed to initiate outbound call', [
                        'from' => PhoneNumberMask::mask($from),
                        'to' => PhoneNumberMask::mask($to),
                        'status' => $response->status(),
                        'body' => PhoneNumberMask::maskInText($response->body()),
                    ]);

                    return null;
                } catch (\Exception $e) {
                    Log::error('Exception while initiating outbound call', [
                        'from' => PhoneNumberMask::mask($from),
                        'to' => PhoneNumberMask::mask($to),
                        'exception' => PhoneNumberMask::maskInText($e->getMessage()),
                    ]);

                    throw $e;
                }
            },
            cacheKey: null, // No caching for call initiation
            fallbackValue: null
        );
    }

    /**
     * Start an outbound call that runs a voice application once answered.
     *
     * POST /calls/{domain-id}/application. The call gets its own session;
     * its token is returned for later teardown.
     *
     * @see https://developers.cloudonix.com/cloudonixRestOpenAPI#/operations/initiateCall
     *
     * @param  array<string, mixed>  $payload  callObject: destination, caller-id, url, timeout, ...
     * @return array<string, mixed>|null callObjectResult (includes `token`) or null on failure
     */
    public function originateApplicationCall(array $payload): ?array
    {
        $this->requireDomainUuid();

        return $this->withCircuitBreaker(
            callback: function () use ($payload) {
                $response = $this->client()
                    ->post("/calls/{$this->getDomainUuid()}/application", $payload);

                if ($response->successful()) {
                    return $response->json();
                }

                Log::warning('CloudonixClient: Failed to originate application call', [
                    'destination' => PhoneNumberMask::mask($payload['destination'] ?? null),
                    'status' => $response->status(),
                ]);

                return null;
            },
            cacheKey: null, // No caching for write operations
            fallbackValue: null
        );
    }

    /**
     * Place an application call and report what the provider did with it.
     *
     * accepted: 2xx (token from the response). refused: any other status, or the
     * circuit breaker is open (no request sent). unknown: timeout or dropped
     * connection, the provider may still have placed the call.
     *
     * @param  array<string, mixed>  $payload  callObject
     * @param  int  $timeoutSeconds  Per-request timeout, replaces `cloudonix.api.timeout`
     */
    public function placeApplicationCall(array $payload, int $timeoutSeconds): ApplicationCallResult
    {
        $this->requireDomainUuid();

        try {
            return $this->withCircuitBreaker(
                callback: function () use ($payload, $timeoutSeconds): ApplicationCallResult {
                    $response = $this->client()
                        ->timeout($timeoutSeconds)
                        ->post("/calls/{$this->getDomainUuid()}/application", $payload);

                    if ($response->successful()) {
                        return ApplicationCallResult::accepted($response->json('token'));
                    }

                    // Status only: the body and the destination can carry caller data.
                    Log::warning('CloudonixClient: Application call refused', [
                        'status' => $response->status(),
                    ]);

                    return ApplicationCallResult::refused();
                },
                cacheKey: null,
                fallbackValue: ApplicationCallResult::refused()
            );
        } catch (ConnectionException) {
            Log::warning('CloudonixClient: Application call outcome unknown', [
                'timeout_seconds' => $timeoutSeconds,
            ]);

            return ApplicationCallResult::unknown();
        }
    }

    /**
     * Originate several application calls concurrently (one HTTP round trip of
     * latency instead of one per agent).
     *
     * @param  array<int, array<string, mixed>>  $payloads  callObjects
     * @return array<int, array<string, mixed>|null> callObjectResult per payload (same keys), null where it failed
     */
    public function originateApplicationCalls(array $payloads): array
    {
        $this->requireDomainUuid();

        if ($payloads === []) {
            return [];
        }

        return $this->withCircuitBreaker(
            callback: function () use ($payloads) {
                $path = "/calls/{$this->getDomainUuid()}/application";

                $responses = Http::pool(fn (Pool $pool) => array_map(
                    fn ($payload, $key) => $pool->as((string) $key)
                        ->timeout($this->timeout)
                        ->withToken($this->token)
                        ->acceptJson()
                        ->baseUrl($this->baseUrl)
                        ->post($path, $payload),
                    $payloads,
                    array_keys($payloads)
                ));

                $results = [];
                foreach ($payloads as $key => $payload) {
                    $response = $responses[(string) $key] ?? null;

                    if ($response instanceof Response && $response->successful()) {
                        $results[$key] = $response->json();

                        continue;
                    }

                    Log::warning('CloudonixClient: Failed to originate application call', [
                        'destination' => PhoneNumberMask::mask($payload['destination'] ?? null),
                        'status' => $response instanceof Response ? $response->status() : null,
                    ]);
                    $results[$key] = null;
                }

                return $results;
            },
            cacheKey: null,
            fallbackValue: array_fill_keys(array_keys($payloads), null)
        );
    }

    /**
     * Terminate a session (ringing or connected) by its token.
     *
     * DELETE /calls/{domain-id}/sessions/{token}. A 404 means the session is
     * already gone, which counts as success.
     */
    public function endSession(string $sessionToken): bool
    {
        $this->requireDomainUuid();

        return $this->withCircuitBreaker(
            callback: function () use ($sessionToken) {
                $response = $this->client()
                    ->delete("/calls/{$this->getDomainUuid()}/sessions/{$sessionToken}");

                if ($response->successful() || $response->status() === 404) {
                    return true;
                }

                Log::warning('CloudonixClient: Failed to end session', [
                    'session_token' => $sessionToken,
                    'status' => $response->status(),
                    'body' => PhoneNumberMask::maskInText($response->body()),
                ]);

                return false;
            },
            cacheKey: null, // No caching for write operations
            fallbackValue: false
        );
    }

    /**
     * Fork a connected call into two sessions, each running its own voice application
     * (POST /calls/{domain}/sessions/{token}/fork). Used for blind transfer of a call the Web Phone
     * placed. As measured live, `caller` is the voice application for the leg of the phone that placed
     * the call (the session's originator, e.g. the Web Phone) and `callee` the one for the party called.
     *
     * @param  array{cxml?: string, url?: string, method?: string, callback?: string}  $caller
     * @param  array{cxml?: string, url?: string, method?: string, callback?: string}  $callee
     */
    public function forkCall(string $sessionToken, array $caller, array $callee): bool
    {
        $this->requireDomainUuid();

        return $this->withCircuitBreaker(
            callback: function () use ($sessionToken, $caller, $callee) {
                $response = $this->client()
                    ->post("/calls/{$this->getDomainUuid()}/sessions/{$sessionToken}/fork", [
                        'caller' => $caller,
                        'callee' => $callee,
                    ]);

                if ($response->successful()) {
                    Log::info('CloudonixClient: Call forked', ['session_token' => $sessionToken]);

                    return true;
                }

                Log::warning('CloudonixClient: Failed to fork call', [
                    'session_token' => $sessionToken,
                    'status' => $response->status(),
                    'body' => PhoneNumberMask::maskInText($response->body()),
                ]);

                return false;
            },
            cacheKey: null, // No caching for write operations
            fallbackValue: false
        );
    }

    /**
     * Switch an active session to a new voice application.
     *
     * Makes a POST request to /calls/{domain-id}/sessions/{token}/application
     * to redirect the session to a new CXML endpoint.
     *
     * @see https://developers.cloudonix.com/cloudonixRestOpenAPI#/operations/switchVoiceApplication
     *
     * @param  string  $sessionToken  The Cloudonix session token
     * @param  string  $url  The URL of the new voice application CXML endpoint
     * @return bool True on success, false on failure
     */
    public function switchVoiceApplication(string $sessionToken, string $url): bool
    {
        $this->requireDomainUuid();

        return $this->withCircuitBreaker(
            callback: function () use ($sessionToken, $url) {
                try {
                    $apiUrl = "/calls/{$this->getDomainUuid()}/sessions/{$sessionToken}/application";
                    // Signed callback URLs carry numbers and a live signature in the query: log scheme, host and path only.
                    $loggedUrl = explode('?', $url, 2)[0];

                    Log::info('CloudonixClient: Switching voice application', [
                        'session_token' => $sessionToken,
                        'url' => $loggedUrl,
                        'api_url' => $this->getBaseUrl().$apiUrl,
                    ]);

                    $response = $this->client()
                        ->post($apiUrl, ['url' => $url]);

                    if ($response->successful()) {
                        Log::info('CloudonixClient: Voice application switched successfully', [
                            'session_token' => $sessionToken,
                            'url' => $loggedUrl,
                        ]);

                        return true;
                    }

                    Log::warning('CloudonixClient: Failed to switch voice application', [
                        'session_token' => $sessionToken,
                        'url' => $loggedUrl,
                        'status' => $response->status(),
                        'body' => PhoneNumberMask::maskInText($response->body()),
                    ]);

                    return false;
                } catch (\Exception $e) {
                    Log::error('CloudonixClient: Exception while switching voice application', [
                        'session_token' => $sessionToken,
                        'url' => $loggedUrl,
                        'exception' => PhoneNumberMask::maskInText($e->getMessage()),
                    ]);

                    throw $e;
                }
            },
            cacheKey: null, // No caching for write operations
            fallbackValue: false
        );
    }
}
