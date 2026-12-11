<?php

declare(strict_types=1);

return [
    // Per-organization limits.
    'max_concurrent' => (int) env('CALL_ORIGINATION_MAX_CONCURRENT', 10),
    'max_per_minute' => (int) env('CALL_ORIGINATION_MAX_PER_MINUTE', 30),

    // Seconds the origin leg rings before the call is given up.
    'ring_timeout' => (int) env('CALL_ORIGINATION_RING_TIMEOUT', 30),

    // Seconds an Idempotency-Key is remembered.
    'idempotency_ttl' => (int) env('CALL_ORIGINATION_IDEMPOTENCY_TTL', 86400),

    // Call length caps in seconds: external origins get the lower cap.
    'max_call_seconds' => (int) env('CALL_ORIGINATION_MAX_CALL_SECONDS', 14400),
    'max_external_call_seconds' => (int) env('CALL_ORIGINATION_MAX_EXTERNAL_CALL_SECONDS', 3600),

    // Seconds to wait on the voice provider, and on the per-organization lock.
    'provider_timeout' => (int) env('CALL_ORIGINATION_PROVIDER_TIMEOUT', 5),
    'lock_wait_seconds' => (int) env('CALL_ORIGINATION_LOCK_WAIT_SECONDS', 3),
];
