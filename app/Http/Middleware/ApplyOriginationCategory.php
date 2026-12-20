<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\CallOrigination\OriginationCategoryResolver;
use App\Services\CallOrigination\SessionTokenResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Follow-on voice callbacks of an API-originated call carry the session token but not the category the connect
 * set. The category is looked up on the server from the verified token; a value the caller sends is never used.
 * Runs after voice.webhook.auth, which sets `_organization_id`.
 */
class ApplyOriginationCategory
{
    private const ORDINARY_CATEGORY = 'inbound';

    public function __construct(
        private readonly SessionTokenResolver $tokens,
        private readonly OriginationCategoryResolver $categories,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->tokens->fromRequest($request);
        $organizationId = (int) $request->input('_organization_id');

        $category = $token !== null && $organizationId > 0
            ? $this->categories->forSession($organizationId, $token)
            : null;

        // Merge writes the input source, which also wins over a same-named query parameter.
        $request->merge(['_call_category' => $category ?? self::ORDINARY_CATEGORY]);
        $request->query->remove('_call_category');

        return $next($request);
    }
}
