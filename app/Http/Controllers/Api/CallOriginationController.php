<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CallOrigination\ShowCallOriginationRequest;
use App\Http\Requests\CallOrigination\StoreCallOriginationRequest;
use App\Http\Resources\CallOriginationResource;
use App\Models\ApiKey;
use App\Models\CallOrigination;
use App\Services\CallOrigination\CallOriginationService;
use Illuminate\Http\JsonResponse;

class CallOriginationController extends Controller
{
    public function __construct(private readonly CallOriginationService $originations) {}

    public function store(StoreCallOriginationRequest $request): JsonResponse
    {
        /** @var ApiKey $key authorize() admits nothing else */
        $key = $request->user();

        [$call, $replayed] = $this->originations->originate(
            $key,
            $request->validated('origin'),
            $request->validated('destination'),
            $request->validated('idempotency_key'),
        );

        $response = (new CallOriginationResource($call))->response()->setStatusCode(202);

        return $replayed ? $response->header('Idempotent-Replayed', 'true') : $response;
    }

    /** Another organization's id, an unknown id and a malformed id all fail the scoped binding the same way. */
    public function show(ShowCallOriginationRequest $request, CallOrigination $callOrigination): CallOriginationResource
    {
        return new CallOriginationResource($callOrigination);
    }
}
