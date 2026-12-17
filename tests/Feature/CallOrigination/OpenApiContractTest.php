<?php

declare(strict_types=1);

namespace Tests\Feature\CallOrigination;

use App\Enums\ApiKeyPermissionLevel;
use App\Enums\CallOriginationErrorCode;
use App\Enums\CallOriginationOutcome;
use App\Enums\CallOriginationPartyType;
use App\Enums\CallOriginationStatus;
use App\Enums\GrantableResource;
use App\Http\Resources\CallOriginationResource;
use App\Models\CallOrigination;
use App\Services\CallOrigination\CallOriginationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * T-022: the published OpenAPI (docs/opbx-openapi) and the code must agree.
 * It reads only the tracked public spec. A missing spec file fails the test; nothing is skipped.
 */
final class OpenApiContractTest extends TestCase
{
    private const SPEC_DIR = 'docs/opbx-openapi';

    private const POST_PATH = '/v1/call-originations';

    private const SHOW_PATH = '/v1/call-originations/{callOrigination}';

    private const ENV_PREFIX = 'CALL_ORIGINATION_';

    /** Check (f): the feature test that makes the code appear in a real response. */
    private const CODE_TESTS = [
        'api_key_required' => 'OriginateCallAuthTest.php',
        'external_origin_not_permitted' => 'OriginateCallAuthTest.php',
        'unknown_extension' => 'OriginateCallUniformUnknownExtensionTest.php',
        'invalid_number' => 'OriginateCallValidationTest.php',
        'same_origin_and_destination' => 'OriginateCallValidationTest.php',
        'voice_not_configured' => 'OriginateCallValidationTest.php',
        'origin_not_allowed' => 'OriginateCallValidationTest.php',
        'origin_blocked' => 'OriginateCallM3Test.php',
        'outbound_route_misconfigured' => 'OriginateCallM3Test.php',
        'idempotency_key_reused' => 'OriginateCallIdempotencyTest.php',
        'concurrent_call_limit' => 'OriginateCallLimitsTest.php',
        'rate_limit' => 'OriginateCallLimitsTest.php',
        'service_busy' => 'OriginateCallLimitsTest.php',
    ];

    /** Check (f): the test that makes the call end with this outcome. */
    private const OUTCOME_TESTS = [
        'answered' => 'CallOriginationStateMachineTest.php',
        'no_answer' => 'CallOriginationStateMachineTest.php',
        'busy' => 'CallOriginationStateMachineTest.php',
        'failed' => 'CallOriginationStateMachineTest.php',
        'provider_error' => 'PlaceCallOriginationJobTest.php',
        'internal_error' => 'PlaceCallOriginationJobTest.php',
        'cancelled' => 'PlaceCallOriginationJobTest.php',
        'expired' => 'ExpireQueuedCallOriginationsTest.php',
        'destination_not_allowed' => 'PlaceCallOriginationJobTest.php',
        'destination_blocked' => 'PlaceCallOriginationJobTest.php',
        'outbound_route_misconfigured' => 'CallOriginationStateMachineTest.php',
        'origin_not_allowed' => 'PlaceCallOriginationJobTest.php',
        'origin_blocked' => 'CallOriginationStateMachineTest.php',
    ];

    /** @return array<string, mixed> */
    private function spec(string $relativePath): array
    {
        $file = base_path(self::SPEC_DIR.'/'.$relativePath);
        $this->assertFileExists($file, "The public spec file {$relativePath} is missing.");

        return Yaml::parseFile($file);
    }

    /** The path item that openapi.yaml points to, loaded from its own file. @return array<string, mixed> */
    private function pathItem(string $path): array
    {
        $ref = $this->spec('openapi.yaml')['paths'][$path]['$ref'] ?? null;
        $this->assertIsString($ref, "openapi.yaml has no entry for {$path}.");

        [$file, $pointer] = explode('#', $ref);
        $this->assertSame('/paths/'.str_replace('/', '~1', $path), $pointer);

        return $this->spec(ltrim($file, './'))['paths'][$path];
    }

    /** @return array<string, mixed> */
    private function postOperation(): array
    {
        return $this->pathItem(self::POST_PATH)['post'];
    }

    /** @return array<string, mixed> */
    private function showOperation(): array
    {
        return $this->pathItem(self::SHOW_PATH)['get'];
    }

    /** @return array<int, string> */
    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    /** @return array<string, mixed> */
    private function callOriginationSchema(): array
    {
        return $this->spec('components/schemas/CallOrigination.yaml');
    }

    public function test_the_error_code_enum_equals_the_code(): void
    {
        $schema = $this->postOperation()['responses']['409']['content']['application/json']['schema'];

        $this->assertSame(
            $this->sorted(array_column(CallOriginationErrorCode::cases(), 'value')),
            $this->sorted($schema['properties']['error']['properties']['code']['enum']),
        );
    }

    public function test_the_status_outcome_and_party_enums_equal_the_code(): void
    {
        $properties = $this->callOriginationSchema()['properties'];

        $this->assertSame($this->sorted(array_column(CallOriginationStatus::cases(), 'value')), $this->sorted($properties['status']['enum']));
        $this->assertSame(
            $this->sorted(array_column(CallOriginationOutcome::cases(), 'value')),
            $this->sorted(array_filter($properties['outcome']['enum'], fn ($value) => $value !== null)),
        );
        $this->assertSame(
            $this->sorted(array_column(CallOriginationPartyType::cases(), 'value')),
            $this->sorted($this->callOriginationSchema()['$defs']['Party']['properties']['type']['enum']),
        );
    }

    public function test_the_operation_description_names_every_code(): void
    {
        $description = $this->postOperation()['description'];

        foreach (CallOriginationErrorCode::cases() as $code) {
            $this->assertStringContainsString('`'.$code->value.'`', $description, "{$code->value} is not in the description.");
        }
    }

    public function test_the_operation_description_states_the_permissions_and_the_poll_and_retry_rules(): void
    {
        $description = $this->postOperation()['description'];

        $this->assertStringContainsString('`'.GrantableResource::CALL_ORIGINATIONS->value.'`', $description);
        $this->assertStringContainsString('`'.GrantableResource::CALL_ORIGINATIONS_EXTERNAL->value.'`', $description);
        $this->assertStringContainsString('Poll `GET /v1/call-originations/{id}` until `status` is `ended` or `failed`', $description);
        $this->assertStringContainsString('To try again after `failed`, send a new `Idempotency-Key`', $description);
    }

    public function test_the_api_key_scope_equals_what_the_routes_demand(): void
    {
        $operations = [
            'call-originations.store' => [self::POST_PATH, 'post', $this->postOperation()],
            'call-originations.show' => [self::SHOW_PATH, 'get', $this->showOperation()],
        ];

        foreach ($operations as $routeName => [$path, $method, $operation]) {
            $route = Route::getRoutes()->getByName($routeName);
            $this->assertNotNull($route, "Route {$routeName} is gone.");
            $this->assertSame('api'.$path, $route->uri());
            $this->assertContains(strtoupper($method), $route->methods());

            $resource = GrantableResource::fromRouteName($routeName);
            $level = collect(ApiKeyPermissionLevel::cases())->first(fn ($level) => $level->permitsMethod($method));

            $this->assertSame($resource->value.':'.$level->value, $operation['x-api-key-scope'], $routeName);
        }
    }

    public function test_the_env_names_and_defaults_equal_the_config(): void
    {
        $description = $this->postOperation()['description'];
        preg_match_all("/env\\('(".self::ENV_PREFIX."[A-Z_]+)'/", (string) file_get_contents(config_path('call_origination.php')), $matches);
        $this->assertNotEmpty($matches[1]);

        foreach ($matches[1] as $name) {
            $default = config('call_origination.'.strtolower(substr($name, strlen(self::ENV_PREFIX))));

            $this->assertStringContainsString("`{$name}` (default {$default})", $description, $name);
        }
    }

    public function test_the_examples_have_the_shape_of_real_error_responses(): void
    {
        $checked = 0;
        foreach ($this->postOperation()['responses'] as $status => $response) {
            foreach ($this->examplesOf($response) as $example) {
                if (! isset($example['error']['code'])) {
                    continue;
                }
                $real = $this->realRefusals()[$example['error']['code']] ?? null;
                $this->assertNotNull($real, "No real refusal for {$example['error']['code']}.");

                $body = $real->render();
                $this->assertSame((int) $status, $body->getStatusCode());
                // Key for key and message for message: a `retry_after` or `details.limit` in the example fails here.
                $this->assertEquals(json_decode((string) $body->getContent(), true), $example);
                $this->assertSame($body->headers->has('Retry-After'), isset($response['headers']['Retry-After']), "Retry-After on {$status}");
                $checked++;
            }
        }

        $this->assertGreaterThanOrEqual(8, $checked);
    }

    public function test_the_429_and_origin_not_allowed_examples_are_present_and_exact(): void
    {
        $responses = $this->postOperation()['responses'];

        $this->assertSame(
            ['error' => ['code' => 'concurrent_call_limit', 'message' => 'Too many calls are in progress. Retry later.', 'details' => null]],
            $responses['429']['content']['application/json']['examples']['concurrentCallLimit']['value'],
        );
        $this->assertSame(
            ['error' => ['code' => 'rate_limit', 'message' => 'Too many calls were placed in the last minute. Retry later.', 'details' => null]],
            $responses['429']['content']['application/json']['examples']['rateLimit']['value'],
        );
        $this->assertSame(
            ['error' => ['code' => 'origin_not_allowed', 'message' => 'This origin is not allowed.', 'details' => ['field' => 'origin']]],
            $responses['422']['content']['application/json']['examples']['originNotAllowed']['value'],
        );
    }

    public function test_the_success_examples_have_the_keys_of_the_resource(): void
    {
        $call = (new CallOrigination)->forceFill([
            'uuid' => '3f0c8d52-6f0e-4d8e-9a53-0b9f6c1a2e47',
            'status' => CallOriginationStatus::QUEUED,
            'origin_type' => CallOriginationPartyType::EXTENSION,
            'destination_type' => CallOriginationPartyType::EXTERNAL,
            'origin' => '101',
            'destination' => '+12025550102',
            'created_at' => now(),
        ]);
        $real = (new CallOriginationResource($call))->toArray(Request::create('/'));
        $schema = $this->callOriginationSchema();
        $examples = [
            $this->postOperation()['responses']['202']['content']['application/json']['example']['data'],
            $this->showOperation()['responses']['200']['content']['application/json']['example']['data'],
        ];

        $this->assertSame($this->sorted(array_keys($real)), $this->sorted(array_keys($schema['properties'])));
        $this->assertSame($this->sorted(array_keys($real)), $this->sorted($schema['required']));
        foreach ($examples as $example) {
            $this->assertSame($this->sorted(array_keys($real)), $this->sorted(array_keys($example)));
            $this->assertSame(array_keys($real['origin']), array_keys($example['origin']));
            $this->assertSame(array_keys($real['destination']), array_keys($example['destination']));
        }
    }

    public function test_every_code_and_outcome_maps_to_a_feature_test_that_produces_it(): void
    {
        $this->assertSame($this->sorted(array_column(CallOriginationErrorCode::cases(), 'value')), $this->sorted(array_keys(self::CODE_TESTS)));
        $this->assertSame($this->sorted(array_column(CallOriginationOutcome::cases(), 'value')), $this->sorted(array_keys(self::OUTCOME_TESTS)));

        foreach (self::CODE_TESTS as $code => $testFile) {
            $this->assertStringContainsString("'{$code}'", $this->featureTest($testFile), "{$testFile} does not emit {$code}.");
        }
        foreach (CallOriginationOutcome::cases() as $outcome) {
            $source = $this->featureTest(self::OUTCOME_TESTS[$outcome->value]);
            $this->assertTrue(
                str_contains($source, 'CallOriginationOutcome::'.$outcome->name) || str_contains($source, "'{$outcome->value}'"),
                "{$outcome->value} is not produced by ".self::OUTCOME_TESTS[$outcome->value],
            );
        }
    }

    public function test_the_cdr_schema_describes_the_call_origination_link(): void
    {
        $this->assertSame(
            ['id', 'api_key_id', 'origin', 'destination', 'outcome'],
            array_keys($this->spec('components/schemas/CallDetailRecord.yaml')['properties']['call_origination']['properties']),
        );
    }

    /** @return array<int, array<string, mixed>> */
    private function examplesOf(array $response): array
    {
        $content = $response['content']['application/json'] ?? [];
        $examples = array_column($content['examples'] ?? [], 'value');

        return isset($content['example']) ? [...$examples, $content['example']] : $examples;
    }

    /** @return array<string, CallOriginationException> one real refusal per code that the spec shows an example for */
    private function realRefusals(): array
    {
        return [
            'api_key_required' => CallOriginationException::apiKeyRequired(),
            'external_origin_not_permitted' => CallOriginationException::externalOriginNotPermitted(),
            'unknown_extension' => CallOriginationException::unknownExtension(),
            'origin_not_allowed' => CallOriginationException::originNotAllowed(),
            'idempotency_key_reused' => CallOriginationException::idempotencyKeyReused(),
            'concurrent_call_limit' => CallOriginationException::concurrentCallLimit(30),
            'rate_limit' => CallOriginationException::rateLimit(40),
            'service_busy' => CallOriginationException::serviceBusy(),
        ];
    }

    private function featureTest(string $file): string
    {
        $path = base_path('tests/Feature/CallOrigination/'.$file);
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
