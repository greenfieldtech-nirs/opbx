<?php

declare(strict_types=1);

namespace Tests\Feature\ApiKey;

use App\Enums\GrantableResource;
use App\Http\Middleware\EnforceApiKeyScope;
use App\Models\Organization;
use App\Services\ApiKeyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * ApiKeyCoverageTest lists the routes that have no grant. This sends each of them a request,
 * so the list is true of the running application and not only of the route names.
 */
class ApiKeyNotGrantableRoutesTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_key_enforced_route_without_a_grant_refuses_a_key_with_every_grant(): void
    {
        [, $token] = app(ApiKeyService::class)->create(
            organizationId: Organization::factory()->create()->id,
            name: 'everything',
            permissions: array_map(fn (string $slug): array => ['resource' => $slug, 'level' => 'write'], GrantableResource::slugs()),
            createdBy: null,
        );

        $routes = collect(Route::getRoutes()->getRoutes())->filter(
            fn (RoutingRoute $route): bool => in_array(EnforceApiKeyScope::class, app('router')->gatherRouteMiddleware($route), true)
                && GrantableResource::fromRouteName($route->getName()) === null
        );
        $this->assertNotEmpty($routes);

        $allowed = [];
        foreach ($routes as $route) {
            // No record is needed: the scope gate answers before any lookup.
            $url = '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri());
            $status = $this->withToken($token)->json($route->methods()[0], $url)->getStatusCode();

            if ($status !== 403) {
                $allowed[] = "{$route->methods()[0]} {$url} ({$route->getName()}) answered {$status}";
            }
        }

        $this->assertSame([], $allowed);
    }
}
