<?php

declare(strict_types=1);

namespace App\Services\Email\Drivers;

use App\Services\Email\Contracts\TransactionalEmailInterface;
use App\Services\Email\DTOs\EmailMessage;
use App\Services\Email\DTOs\EmailRecipient;
use App\Services\Email\DTOs\EmailSendResult;
use App\Services\Email\Exceptions\DriverException;
use App\Services\Email\Exceptions\InvalidConfigurationException;
use App\Services\Email\Jobs\SendTransactionalEmailJob;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Abstract Email Driver
 *
 * Base class for all email service provider drivers.
 * Provides common functionality for HTTP clients, logging, and error handling.
 */
abstract class AbstractEmailDriver implements TransactionalEmailInterface
{
    /**
     * Configuration array.
     */
    protected array $config;

    /**
     * Create a new driver instance.
     */
    public function __construct(array $config)
    {
        $this->config = $config;
    }

    /**
     * Send an email asynchronously via queue.
     */
    public function sendAsync(EmailMessage $message): string
    {
        $job = new SendTransactionalEmailJob($message, $this->getDriverName());
        $jobId = (string) Str::uuid();

        dispatch($job)->onQueue($this->config['queue'] ?? 'default');

        return $jobId;
    }

    /**
     * Format an address for email headers.
     */
    protected function formatAddress(EmailRecipient $recipient): string
    {
        if ($recipient->name) {
            return sprintf('"%s" <%s>', $recipient->name, $recipient->email);
        }

        return $recipient->email;
    }

    /**
     * Format multiple addresses.
     */
    protected function formatAddresses(array $recipients): array
    {
        return array_map(fn (EmailRecipient $r) => $this->formatAddress($r), $recipients);
    }

    /**
     * Log an accepted send and build its result. A confidential message keeps nothing from the reply.
     * The ID comes from the reply, so any JSON type is accepted: the provider has the message.
     */
    protected function successResult(EmailMessage $message, mixed $messageId, array $metadata, array $logMetadata): EmailSendResult
    {
        if ($message->confidential) {
            $messageId = null;
            $metadata = $logMetadata = [];
        }

        $this->logSend($message, 'sent', $logMetadata);

        return EmailSendResult::success(
            providerUsed: $this->getDriverName(),
            messageId: is_scalar($messageId) ? (string) $messageId : null,
            metadata: $metadata
        );
    }

    /**
     * The error to raise for a refused request. The reply's error text is used only if it is text.
     */
    protected function replyError(Response $response, mixed $error, string $fallback): \Exception
    {
        return new \Exception(is_string($error) ? $error : $fallback, $response->status());
    }

    /**
     * Log a failed send and build the exception to throw. A confidential message keeps only the
     * driver name and HTTP status, with no previous exception: failed_jobs stores the whole chain.
     */
    protected function sendFailure(EmailMessage $message, \Exception $e, string $logMessage): DriverException
    {
        $failure = $message->confidential
            ? new DriverException(
                message: "{$this->getDriverName()} send failed (HTTP {$e->getCode()})",
                driver: $this->getDriverName(),
                code: (int) $e->getCode()
            )
            : $this->normalizeException($e);

        Log::error($logMessage, [
            'error' => $failure->getMessage(),
            'correlation_id' => $message->correlationId,
        ]);

        return $failure;
    }

    /**
     * Normalize a driver exception.
     */
    protected function normalizeException(\Exception $e): DriverException
    {
        return new DriverException(
            message: $e->getMessage(),
            driver: $this->getDriverName(),
            code: $e->getCode(),
            previous: $e
        );
    }

    /**
     * Log an email send attempt.
     */
    protected function logSend(EmailMessage $message, string $status, array $metadata = []): void
    {
        Log::info('Email send attempt', [
            'correlation_id' => $message->correlationId,
            'driver' => $this->getDriverName(),
            'status' => $status,
            'from' => $message->from->email,
            ...$this->recipientContext($message),
            'subject' => $message->subject,
            'metadata' => $metadata,
        ]);
    }

    /**
     * The recipients for a log line, left out for a confidential message.
     */
    protected function recipientContext(EmailMessage $message): array
    {
        return $message->confidential ? [] : ['to' => array_map(fn ($r) => $r->email, $message->to)];
    }

    /**
     * Log an outgoing API request.
     */
    protected function logApiCall(string $method, string $url, array $context): void
    {
        Log::info('Email provider API request', array_merge(
            [
                'method' => $method,
                'url' => $this->redactUrl($url),
                'driver' => $this->getDriverName(),
            ],
            $this->redactPayload($context)
        ));
    }

    /**
     * Log an API response.
     */
    protected function logApiResponse(Response $response, EmailMessage $message, bool $isError = false): void
    {
        $payload = [
            'status' => $response->status(),
            'correlation_id' => $message->correlationId,
            'driver' => $this->getDriverName(),
        ];

        if (! $message->confidential) {
            $payload['body'] = $this->formatResponseBody($response, ! $isError);
        }

        if ($isError) {
            Log::error('Email provider API error response', $payload);

            return;
        }

        Log::info('Email provider API response', $payload);
    }

    /**
     * Format a response body for logging.
     */
    private function formatResponseBody(Response $response, bool $truncate): array|string
    {
        $body = $response->body();
        $decoded = json_decode($body, true);

        if (is_array($decoded)) {
            $body = $this->redactPayload($decoded);
        }

        if (! $truncate) {
            return $body;
        }

        $string = is_array($body) ? json_encode($body) : (string) $body;

        return $this->truncate($string, 2000);
    }

    /**
     * Redact sensitive values from a payload.
     */
    protected function redactPayload(array $payload): array
    {
        $redacted = [];

        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $redacted[$key] = $this->redactPayload($value);

                continue;
            }

            if (is_string($key) && in_array(strtolower($key), ['secret', 'key', 'api_key', 'apikey', 'password', 'token'], true)) {
                $redacted[$key] = '***REDACTED***';

                continue;
            }

            $redacted[$key] = $value;
        }

        return $redacted;
    }

    /**
     * Redact secrets from a URL query string.
     */
    protected function redactUrl(string $url): string
    {
        return preg_replace('/((?:\?|&)(?:secret|key|api_key|apikey|password|token)=)[^&]*/i', '$1***REDACTED***', $url) ?? $url;
    }

    /**
     * Truncate a string to the given length.
     */
    protected function truncate(string $value, int $length): string
    {
        if (mb_strlen($value) <= $length) {
            return $value;
        }

        return mb_substr($value, 0, $length).'... [truncated]';
    }

    /**
     * Check if required configuration keys are present.
     *
     * @throws InvalidConfigurationException
     */
    protected function validateConfig(array $keys): void
    {
        foreach ($keys as $key) {
            if (empty($this->config[$key])) {
                Log::error('Email driver configuration missing required key', [
                    'driver' => $this->getDriverName(),
                    'missing_key' => $key,
                    'available_keys' => array_keys($this->config),
                ]);

                throw new InvalidConfigurationException(
                    "Missing required configuration key: {$key}",
                    "transactional_email.providers.{$this->getDriverName()}.{$key}"
                );
            }
        }
    }

    /**
     * Perform a health check on the driver.
     */
    abstract public function healthCheck(): bool;
}
