<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\CallOrigination\CallOriginationTransitions;
use App\Services\CallOrigination\OriginationConfig;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/** Ends every queued call origination that waited past max_queue_seconds, whether or not its job ever ran (ADR-0005 decision 8). */
class ExpireQueuedCallOriginations extends Command
{
    protected $signature = 'call-origination:expire-queued';

    protected $description = 'Expire queued call originations older than the maximum queue time';

    public function handle(CallOriginationTransitions $transitions): int
    {
        $expired = $transitions->expireOlderThan(now()->subSeconds(OriginationConfig::maxQueueSeconds()));

        if ($expired > 0) {
            Log::info('Expired stale queued call originations', ['count' => $expired]);
        }

        return self::SUCCESS;
    }
}
