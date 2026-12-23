<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination\Support;

use App\Services\CallOrigination\CallOriginationTransitions;
use Illuminate\Support\Testing\Fakes\QueueFake;
use RuntimeException;

/**
 * A queue whose push fails like a dead Redis (F-1). With $claimFirst the push first runs the job's claim on the row,
 * the way a worker that picked the job up before the error reached the caller would.
 * Install with Queue::swap(new ClaimThenThrowQueue(app(), claimFirst: true)).
 */
final class ClaimThenThrowQueue extends QueueFake
{
    public function __construct($app, private readonly bool $claimFirst = true)
    {
        parent::__construct($app);
    }

    public function push($job, $data = '', $queue = null)
    {
        if ($this->claimFirst) {
            app(CallOriginationTransitions::class)->claim($job->callOriginationId, now()->subSeconds((int) config('call_origination.max_queue_seconds')));
        }

        throw new RuntimeException('queue unavailable');
    }
}
