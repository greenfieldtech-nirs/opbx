<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\CallOrigination\SessionTokenResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tags every log emitted while handling this request as call-flow, and
 * resolves the Cloudonix session token once so ALL entries emitted during
 * the request (controllers, services, worker clients) carry it — the log
 * stack prefixes those lines with "[<token>] ".
 *
 * Token locations differ per endpoint: voice webhooks use `Session`,
 * status/session-update webhooks use `token`, CDR nests it at
 * `session.token`, and queue callbacks carry it inside the `session_data`
 * JSON as `call_id` (QueueCall.call_id IS the session token).
 */
class TagCallFlowLogs
{
    public function __construct(private readonly SessionTokenResolver $tokens) {}

    public function handle(Request $request, Closure $next): Response
    {
        $context = ['log_type' => 'call_flow'];

        if ($token = $this->tokens->fromRequest($request)) {
            $context['session_token'] = $token;
        }

        Log::shareContext($context);

        return $next($request);
    }
}
