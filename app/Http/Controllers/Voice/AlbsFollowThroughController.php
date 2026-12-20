<?php

declare(strict_types=1);

namespace App\Http\Controllers\Voice;

use App\Enums\AiAssistantStatus;
use App\Enums\AiCallAttemptSource;
use App\Enums\AlbsStatus;
use App\Enums\RingGroupFallbackAction;
use App\Http\Controllers\Controller;
use App\Models\AiAssistant;
use App\Models\AiAssistantLoadBalancer;
use App\Models\AutoDialerCallSession;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\IvrMenu;
use App\Scopes\OrganizationScope;
use App\Services\AiAssistant\ProviderRegistry;
use App\Services\AiAssistant\WebSocketUrlBuilder;
use App\Services\AiMonitor\AiCallRecorder;
use App\Services\AutoDialer\MetadataHelper;
use App\Services\CloudonixSettingsResolver;
use App\Services\CxmlBuilder\CxmlBuilder;
use App\Services\VoiceRouting\AlbsDistributionService;
use App\Services\VoiceRouting\Strategies\AiLoadBalancerRoutingStrategy;
use App\Services\VoiceRouting\Strategies\IvrRoutingStrategy;
use App\Support\PhoneNumberMask;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Controller for handling ALB Follow Through callbacks.
 *
 * When a call to an AI Assistant fails (busy, no-answer, etc.),
 * this controller selects the next available AI Assistant and redirects
 * the call accordingly.
 */
class AlbsFollowThroughController extends Controller
{
    private const TENTATIVE_ASSISTANTS_KEY = 'albs:tried:';

    private const CACHE_TTL_SECONDS = 3600;

    /** Set by cxmlErrorResponse(): the last hand-off produced an error instead of connecting the call. */
    private bool $handOffFailed = false;

    public function __construct(
        private readonly ProviderRegistry $providerRegistry,
        private readonly WebSocketUrlBuilder $urlBuilder,
        private readonly AlbsDistributionService $distribution
    ) {}

    /**
     * Handle the follow-through callback from Cloudonix.
     *
     * This endpoint is called when a call to an AI Assistant fails.
     * It selects the next available assistant and returns CXML to redirect.
     */
    public function handle(Request $request): Response
    {
        // A webhook has no user: strategies run unscoped, like VoiceRoutingController does.
        return OrganizationScope::bypass(fn () => $this->followThrough($request));
    }

    private function followThrough(Request $request): Response
    {
        $requestId = $this->getRequestId();

        // Keys and path only: values hold numbers and the signed query. LogVoiceRequests logs the request with numbers masked.
        Log::info('ALBS Follow Through: Raw request received', [
            'request_id' => $requestId,
            'path' => $request->path(),
            'method' => $request->method(),
            'input_keys' => array_keys($request->all()),
            'query_keys' => array_keys($request->query()),
            'headers' => [
                'X-Cx-Session' => $request->header('X-Cx-Session'),
                'Authorization' => $request->header('Authorization') ? 'present' : 'missing',
            ],
        ]);

        // Merge query string parameters into request for easier access. Never let the query
        // string override the organization the auth middleware resolved.
        $queryParams = Arr::except($request->query(), ['_organization_id']);
        if (! empty($queryParams)) {
            $request->merge($queryParams);
        }

        // Try multiple sources for CallSid
        $callSid = $request->input('CallSid')
            ?? $request->header('X-Cx-Session')
            ?? $request->input('SessionData.callSid')
            ?? $request->input('Session')
            ?? $request->input('session');

        // The ring group switch cap reads CallSid from the request, so a header-only id must reach it there.
        if (! $request->input('CallSid') && $callSid) {
            $request->merge(['CallSid' => $callSid]);
        }

        $metadata = $this->getMetadataFromCallSid($callSid, (int) $request->input('_organization_id'));

        Log::info('ALBS Follow Through: Loaded destination metadata', [
            'request_id' => $requestId,
            'call_sid' => $callSid,
            'metadata_keys' => array_keys($metadata),
        ]);

        // Get albs_id from query string or body
        $albsId = $request->query('albs_id') ?? $request->input('albs_id');

        // Get current_assistant_id from query string or body
        $failedAssistantId = $request->query('current_assistant_id') ?? $request->input('current_assistant_id');

        // Try multiple sources for status
        // Cloudonix sends 'DialCallStatus' in action callbacks, 'CallStatus' in initial requests
        $status = $request->input('DialCallStatus')
            ?? $request->input('CallStatus')
            ?? $request->input('status');

        // Log what we found
        Log::info('ALBS Follow Through: Parsed parameters', [
            'request_id' => $requestId,
            'call_sid' => $callSid,
            'albs_id' => $albsId,
            'current_assistant_id' => $failedAssistantId,
            'status' => $status,
            'call_status_raw' => $request->input('CallStatus'),
            'dial_call_status_raw' => $request->input('DialCallStatus'),
        ]);

        if (! $callSid || ! $albsId || ! $failedAssistantId) {
            Log::warning('ALBS Follow Through: Missing required parameters', [
                'request_id' => $requestId,
                'call_sid' => $callSid,
                'albs_id' => $albsId,
                'current_assistant_id' => $failedAssistantId,
            ]);

            return $this->cxmlErrorResponse('Missing required parameters');
        }

        // Check if this status should trigger follow-through
        // Include 'unknown' as it often indicates a failure to connect (busy, no-answer, etc.)
        $shouldFollowThrough = in_array($status, ['busy', 'no-answer', 'failed', 'canceled', 'unknown']);

        Log::info('ALBS Follow Through: Checking status for follow-through', [
            'request_id' => $requestId,
            'status' => $status,
            'should_follow_through' => $shouldFollowThrough,
        ]);

        if (! $shouldFollowThrough) {
            Log::info('ALBS Follow Through: Status does not require follow-through', [
                'request_id' => $requestId,
                'call_sid' => $callSid,
                'status' => $status,
            ]);

            // Return Hangup CXML to properly terminate the call
            $builder = new CxmlBuilder;
            $cxml = $builder->hangup()->build();

            return response($cxml, 200, ['Content-Type' => 'application/xml']);
        }

        // Load the AI Load Balancer
        $albs = AiAssistantLoadBalancer::withoutGlobalScope(OrganizationScope::class)
            ->with(['members' => function ($query) {
                $query->where('status', 'active')
                    ->whereHas('aiAssistant', function ($q) {
                        $q->withoutGlobalScope(OrganizationScope::class)
                            ->where('status', AiAssistantStatus::ACTIVE->value);
                    })
                    ->with(['aiAssistant' => function ($q) {
                        $q->withoutGlobalScope(OrganizationScope::class);
                    }]);
            }])
            ->where('id', $albsId)
            ->where('organization_id', (int) $request->input('_organization_id'))
            ->first();

        if (! $albs || $albs->status->value !== AlbsStatus::ACTIVE->value) {
            Log::warning('ALBS Follow Through: ALB not found or inactive', [
                'request_id' => $requestId,
                'albs_id' => $albsId,
                'albs_found' => $albs !== null,
                'albs_status' => $albs?->status?->value,
            ]);

            return $this->cxmlErrorResponse('Load balancer not available');
        }

        // Check if follow_through is enabled on the ALB
        Log::info('ALBS Follow Through: Checking follow-through setting', [
            'request_id' => $requestId,
            'albs_id' => $albsId,
            'follow_through_enabled' => $albs->follow_through,
            'follow_through_raw' => $albs->getRawOriginal('follow_through'),
        ]);

        if (! $albs->follow_through) {
            Log::info('ALBS Follow Through: Follow-through disabled, executing fallback', [
                'request_id' => $requestId,
                'call_sid' => $callSid,
                'albs_id' => $albsId,
                'failed_assistant_id' => $failedAssistantId,
            ]);

            // Follow-through is disabled, execute fallback action immediately
            app(AiCallRecorder::class)->failed((int) $albs->organization_id, $callSid, (int) $failedAssistantId, $status, fellBack: true);

            return $this->executeFallback($albs, $request, $metadata);
        }

        // Follow-through is enabled - try next member

        // Get already-tried assistants
        $triedAssistantIds = $this->getTriedAssistants($callSid);

        Log::info('ALBS Follow Through: Getting tried assistants', [
            'request_id' => $requestId,
            'call_sid' => $callSid,
            'already_tried' => $triedAssistantIds,
        ]);

        // Add failed assistant to tried list
        $triedAssistantIds[] = (int) $failedAssistantId;

        Log::info('ALBS Follow Through: Selecting next assistant', [
            'request_id' => $requestId,
            'albs_id' => $albsId,
            'strategy' => $albs->strategy->value,
            'tried_ids' => $triedAssistantIds,
            'total_members' => $albs->members->count(),
        ]);

        // Select next assistant
        $nextAssistant = $this->distribution->selectAssistant($albs, $triedAssistantIds);

        if (! $nextAssistant) {
            Log::info('ALBS Follow Through: No more assistants to try', [
                'request_id' => $requestId,
                'albs_id' => $albsId,
                'tried_count' => count($triedAssistantIds),
            ]);

            // All assistants tried, execute original fallback
            app(AiCallRecorder::class)->failed((int) $albs->organization_id, $callSid, (int) $failedAssistantId, $status, fellBack: true);

            return $this->executeFallback($albs, $request, $metadata);
        }

        // Store updated tried list
        $this->setTriedAssistants($callSid, $triedAssistantIds);

        Log::info('ALBS Follow Through: Routing to next assistant', [
            'request_id' => $requestId,
            'call_sid' => $callSid,
            'albs_id' => $albsId,
            'next_assistant_id' => $nextAssistant->id,
            'next_assistant_name' => $nextAssistant->name,
            'tried_count' => count($triedAssistantIds),
        ]);

        app(AiCallRecorder::class)->failed((int) $albs->organization_id, $callSid, (int) $failedAssistantId, $status, fellBack: false);

        // Generate CXML to route to next assistant
        return $this->routeToAssistant($nextAssistant, $albs, $request, $metadata);
    }

    /**
     * Get list of already-tried assistant IDs for a call.
     */
    private function getTriedAssistants(string $callSid): array
    {
        $key = self::TENTATIVE_ASSISTANTS_KEY.$callSid;
        $data = Cache::get($key);

        if ($data) {
            return json_decode($data, true) ?? [];
        }

        return [];
    }

    /**
     * Store list of tried assistant IDs for a call.
     */
    private function setTriedAssistants(string $callSid, array $assistantIds): void
    {
        $key = self::TENTATIVE_ASSISTANTS_KEY.$callSid;
        Cache::put($key, json_encode($assistantIds), self::CACHE_TTL_SECONDS);
    }

    /**
     * Load flattened metadata from the original auto-dialer destination.
     */
    private function getMetadataFromCallSid(?string $callSid, ?int $organizationId): array
    {
        if (! $callSid || ! $organizationId) {
            return [];
        }

        $session = OrganizationScope::bypass(fn () => AutoDialerCallSession::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organizationId)
            ->where(fn ($query) => $query
                ->where('call_id', $callSid)
                ->orWhere('session_token', $callSid)
            )
            ->with('destination')
            ->first());

        if (! $session || ! $session->destination) {
            return [];
        }

        return MetadataHelper::flatten($session->destination->metadata ?? []);
    }

    /**
     * Clear tried assistants cache for a call.
     */
    private function clearTriedAssistants(string $callSid): void
    {
        $key = self::TENTATIVE_ASSISTANTS_KEY.$callSid;
        Cache::forget($key);
    }

    /**
     * Generate CXML to route to an AI Assistant.
     */
    private function routeToAssistant(AiAssistant $aiAssistant, AiAssistantLoadBalancer $albs, Request $request, array $metadata = []): Response
    {
        return $this->recordHandOff(
            $aiAssistant, $albs, $request, AiCallAttemptSource::FAILOVER,
            fn () => $this->connectToMember($aiAssistant, $albs, $request, $metadata),
        );
    }

    private function connectToMember(AiAssistant $aiAssistant, AiAssistantLoadBalancer $albs, Request $request, array $metadata): Response
    {
        $config = $aiAssistant->configuration ?? [];
        $protocol = $aiAssistant->protocol;
        $provider = $aiAssistant->provider;
        $callSid = $request->input('CallSid');

        // Build follow-through callback URL
        $callbackUrl = $this->buildCallbackUrl($albs->id, $aiAssistant->id, $request);

        if ($protocol === 'websocket') {
            return $this->routeWebSocket($aiAssistant, $config, $provider, $callbackUrl, $request, $metadata);
        }

        if ($protocol === 'dummy') {
            return $this->routeDummy($aiAssistant, $metadata);
        }

        return $this->routeSip($aiAssistant, $config, $provider, $callbackUrl, $request, $metadata);
    }

    /**
     * Build the follow-through callback URL.
     *
     * Note: Cloudonix sends the dial status in the request body as 'DialCallStatus'
     * when calling the action URL. It does NOT replace {STATUS} placeholders.
     *
     * Uses the organization's configured webhook_base_url, or falls back to the
     * current request's scheme and host.
     */
    private function buildCallbackUrl(int $albsId, int $currentAssistantId, Request $request): string
    {
        // Get organization ID from request (set by middleware)
        $organizationId = $request->input('_organization_id');

        $baseUrl = app(CloudonixSettingsResolver::class)->webhookBaseUrl((int) $organizationId);

        // Build the relative URL using the named route
        $relativeUrl = route('voice.albs-follow-through', [
            'albs_id' => $albsId,
            'current_assistant_id' => $currentAssistantId,
        ], false);

        return $baseUrl.$relativeUrl;
    }

    /**
     * Route to WebSocket-based AI Assistant.
     */
    private function routeWebSocket(AiAssistant $aiAssistant, array $config, ?string $provider, string $callbackUrl, Request $request, array $metadata = []): Response
    {
        if (! $provider) {
            Log::error('ALBS Follow Through: WebSocket assistant missing provider', [
                'ai_assistant_id' => $aiAssistant->id,
            ]);

            return $this->cxmlErrorResponse('AI Assistant provider not configured');
        }

        $providerDef = $this->providerRegistry->getProvider($provider);

        if (! $providerDef || ! $providerDef->isWebSocketProvider()) {
            Log::error('ALBS Follow Through: Invalid WebSocket provider', [
                'ai_assistant_id' => $aiAssistant->id,
                'provider' => $provider,
            ]);

            return $this->cxmlErrorResponse('Invalid AI Assistant provider configuration');
        }

        $cloudonixParams = [
            'session' => $request->input('CallSid', ''),
            'from' => $request->input('From', ''),
            'to' => $request->input('To', ''),
        ];

        try {
            $websocketUrl = $this->urlBuilder->buildUrl(
                $providerDef->urlTemplate,
                $config,
                $cloudonixParams
            );

            Log::info('ALBS Follow Through: Routing to WebSocket assistant', [
                'ai_assistant_id' => $aiAssistant->id,
                'provider' => $provider,
                'call_sid' => $cloudonixParams['session'],
            ]);

            // Using action parameter on Connect verb for callback
            $builder = CxmlBuilder::streamToWebSocketWithAction($websocketUrl, $callbackUrl, $metadata);

            return response($builder, 200, ['Content-Type' => 'application/xml']);
        } catch (\InvalidArgumentException $e) {
            Log::error('ALBS Follow Through: Failed to build WebSocket URL', [
                'ai_assistant_id' => $aiAssistant->id,
                'provider' => $provider,
                'error' => $e->getMessage(),
            ]);

            return $this->cxmlErrorResponse('AI Assistant configuration error');
        }
    }

    /**
     * Route to SIP-based AI Assistant.
     */
    private function routeSip(AiAssistant $aiAssistant, array $config, ?string $provider, string $callbackUrl, Request $request, array $metadata = []): Response
    {
        $phoneNumber = $config['phone_number'] ?? null;

        if (! $provider || ! $phoneNumber) {
            Log::error('ALBS Follow Through: SIP assistant missing provider or phone number', [
                'ai_assistant_id' => $aiAssistant->id,
            ]);

            return $this->cxmlErrorResponse('AI Assistant configuration incomplete');
        }

        Log::info('ALBS Follow Through: Routing to SIP assistant', [
            'ai_assistant_id' => $aiAssistant->id,
            'provider' => $provider,
            'phone_number' => PhoneNumberMask::mask($phoneNumber),
        ]);

        $headers = MetadataHelper::toSipHeaders($metadata);
        $builder = CxmlBuilder::dialServiceProviderWithAction($provider, $phoneNumber, $callbackUrl, $headers);

        return response($builder, 200, ['Content-Type' => 'application/xml']);
    }

    /**
     * Execute the original fallback action when all assistants fail.
     */
    private function executeFallback(AiAssistantLoadBalancer $albs, Request $request, array $metadata = []): Response
    {
        $fallbackAction = $albs->fallback_action;

        Log::info('ALBS Follow Through: Executing fallback', [
            'albs_id' => $albs->id,
            'fallback_action' => $fallbackAction->value,
        ]);

        return match ($fallbackAction) {
            RingGroupFallbackAction::HANGUP => $this->hangupResponse(),
            RingGroupFallbackAction::UNAVAILABLE => response(CxmlBuilder::destinationUnavailable(), 200, ['Content-Type' => 'application/xml']),
            RingGroupFallbackAction::EXTENSION => $this->routeToExtension($albs, $request),
            RingGroupFallbackAction::RING_GROUP => app(AiLoadBalancerRoutingStrategy::class)->handleFallbackRingGroup($albs, $request),
            RingGroupFallbackAction::IVR_MENU => $this->routeToIvrMenu($albs, $request),
            RingGroupFallbackAction::AI_ASSISTANT => $this->routeToAiAssistant($albs, $request, $metadata),
            RingGroupFallbackAction::CALL_QUEUE => app(AiLoadBalancerRoutingStrategy::class)->handleFallbackCallQueue($albs, $request),
            RingGroupFallbackAction::AI_LOAD_BALANCER => app(AiLoadBalancerRoutingStrategy::class)->handleFallbackAiLoadBalancer($albs, $request),
            default => $this->hangupResponse(),
        };
    }

    /**
     * Return hangup CXML.
     */
    private function hangupResponse(): Response
    {
        return response(
            CxmlBuilder::unavailable('All AI assistants are unavailable. Goodbye.'),
            200,
            ['Content-Type' => 'application/xml']
        );
    }

    /**
     * Route to fallback extension.
     */
    private function routeToExtension(AiAssistantLoadBalancer $albs, Request $request): Response
    {
        $extensionId = $albs->fallback_extension_id;

        if (! $extensionId) {
            Log::warning('ALBS Follow Through: No fallback extension configured', [
                'albs_id' => $albs->id,
            ]);

            return $this->hangupResponse();
        }

        $extension = Extension::withoutGlobalScope(OrganizationScope::class)
            ->where('id', $extensionId)
            ->where('organization_id', $albs->organization_id)
            ->where('status', 'active')
            ->first();

        if (! $extension) {
            Log::warning('ALBS Follow Through: Fallback extension not found or inactive', [
                'albs_id' => $albs->id,
                'extension_id' => $extensionId,
            ]);

            return $this->hangupResponse();
        }

        $sipUri = $extension->getSipUri();

        if (! $sipUri) {
            Log::warning('ALBS Follow Through: Fallback extension has no SIP URI', [
                'albs_id' => $albs->id,
                'extension_id' => $extensionId,
            ]);

            return $this->hangupResponse();
        }

        Log::info('ALBS Follow Through: Routing to fallback extension', [
            'albs_id' => $albs->id,
            'extension_id' => $extensionId,
            'extension_number' => $extension->extension_number,
        ]);

        return response(
            CxmlBuilder::simpleDial($sipUri),
            200,
            ['Content-Type' => 'application/xml']
        );
    }

    /**
     * Route to fallback IVR menu.
     *
     * Uses the IvrRoutingStrategy to generate the Gather CXML for the IVR menu,
     * which presents the caller with options and collects DTMF input.
     */
    private function routeToIvrMenu(AiAssistantLoadBalancer $albs, Request $request): Response
    {
        $ivrMenuId = $albs->fallback_ivr_menu_id;

        if (! $ivrMenuId) {
            Log::warning('ALBS Follow Through: No fallback IVR menu configured', [
                'albs_id' => $albs->id,
            ]);

            return $this->hangupResponse();
        }

        $ivrMenu = IvrMenu::withoutGlobalScope(OrganizationScope::class)
            ->where('id', $ivrMenuId)
            ->where('organization_id', $albs->organization_id)
            ->where('status', 'active')
            ->first();

        if (! $ivrMenu) {
            Log::warning('ALBS Follow Through: Fallback IVR menu not found or inactive', [
                'albs_id' => $albs->id,
                'ivr_menu_id' => $ivrMenuId,
            ]);

            return $this->hangupResponse();
        }

        Log::info('ALBS Follow Through: Routing to fallback IVR menu', [
            'albs_id' => $albs->id,
            'ivr_menu_id' => $ivrMenuId,
            'ivr_menu_name' => $ivrMenu->name,
        ]);

        // Delegate to IvrRoutingStrategy via app container
        $ivrStrategy = app(IvrRoutingStrategy::class);
        $dummyDid = new DidNumber;

        return $ivrStrategy->route($request, $dummyDid, ['ivr_menu' => $ivrMenu]);
    }

    /**
     * Route to dummy AI Assistant.
     */
    private function routeDummy(AiAssistant $aiAssistant, array $metadata = []): Response
    {
        Log::info('ALBS Follow Through: Routing to Dummy AI provider', [
            'ai_assistant_id' => $aiAssistant->id,
            'ai_assistant_name' => $aiAssistant->name,
        ]);

        return response(
            CxmlBuilder::dummyAiMessage($metadata),
            200,
            ['Content-Type' => 'application/xml']
        );
    }

    /**
     * Route to fallback AI Assistant.
     *
     * Reuses the existing routeToAssistant() method which handles
     * both WebSocket and SIP-based AI assistant routing with CXML generation.
     */
    private function routeToAiAssistant(AiAssistantLoadBalancer $albs, Request $request, array $metadata = []): Response
    {
        $aiAssistantId = $albs->fallback_ai_assistant_id;

        if (! $aiAssistantId) {
            Log::warning('ALBS Follow Through: No fallback AI assistant configured', [
                'albs_id' => $albs->id,
            ]);

            return $this->hangupResponse();
        }

        $aiAssistant = AiAssistant::withoutGlobalScope(OrganizationScope::class)
            ->where('id', $aiAssistantId)
            ->where('organization_id', $albs->organization_id)
            ->where('status', AiAssistantStatus::ACTIVE->value)
            ->first();

        if (! $aiAssistant) {
            Log::warning('ALBS Follow Through: Fallback AI assistant not found or inactive', [
                'albs_id' => $albs->id,
                'ai_assistant_id' => $aiAssistantId,
            ]);

            return $this->hangupResponse();
        }

        Log::info('ALBS Follow Through: Routing to fallback AI assistant', [
            'albs_id' => $albs->id,
            'ai_assistant_id' => $aiAssistantId,
            'ai_assistant_name' => $aiAssistant->name,
        ]);

        // Reuse existing routing logic (no follow-through callback for the fallback itself)
        return $this->recordHandOff(
            $aiAssistant, $albs, $request, AiCallAttemptSource::ROUTING,
            fn () => $this->routeToAssistantDirect($aiAssistant, $request, $metadata),
        );
    }

    /** Route, and record the hand-off for the AI Real Time Monitor unless routing produced an error. */
    private function recordHandOff(AiAssistant $aiAssistant, AiAssistantLoadBalancer $albs, Request $request, AiCallAttemptSource $source, callable $route): Response
    {
        $this->handOffFailed = false;
        $response = $route();

        if (! $this->handOffFailed) {
            app(AiCallRecorder::class)->started($albs->organization_id, $aiAssistant->id, $albs->id, AiCallRecorder::callIdFrom($request), $source);
        }

        return $response;
    }

    /**
     * Route directly to an AI Assistant without follow-through callback.
     * Used for fallback routing where we don't want another ALB callback loop.
     */
    private function routeToAssistantDirect(AiAssistant $aiAssistant, Request $request, array $metadata = []): Response
    {
        $config = $aiAssistant->configuration ?? [];
        $protocol = $aiAssistant->protocol;
        $provider = $aiAssistant->provider;

        if ($protocol === 'websocket') {
            if (! $provider) {
                return $this->cxmlErrorResponse('Fallback AI Assistant provider not configured');
            }

            $providerDef = $this->providerRegistry->getProvider($provider);

            if (! $providerDef || ! $providerDef->isWebSocketProvider()) {
                return $this->cxmlErrorResponse('Invalid fallback AI Assistant provider');
            }

            $cloudonixParams = [
                'session' => $request->input('CallSid', ''),
                'from' => $request->input('From', ''),
                'to' => $request->input('To', ''),
            ];

            try {
                $websocketUrl = $this->urlBuilder->buildUrl(
                    $providerDef->urlTemplate,
                    $config,
                    $cloudonixParams
                );

                return response(
                    CxmlBuilder::streamToWebSocket($websocketUrl, $metadata),
                    200,
                    ['Content-Type' => 'application/xml']
                );
            } catch (\InvalidArgumentException $e) {
                Log::error('ALBS Follow Through: Failed to build fallback WebSocket URL', [
                    'ai_assistant_id' => $aiAssistant->id,
                    'error' => $e->getMessage(),
                ]);

                return $this->cxmlErrorResponse('Fallback AI Assistant configuration error');
            }
        }

        if ($protocol === 'dummy') {
            return $this->routeDummy($aiAssistant, $metadata);
        }

        // SIP-based routing
        $phoneNumber = $config['phone_number'] ?? null;

        if (! $provider || ! $phoneNumber) {
            return $this->cxmlErrorResponse('Fallback AI Assistant configuration incomplete');
        }

        $headers = MetadataHelper::toSipHeaders($metadata);

        return response(
            CxmlBuilder::dialServiceProvider($provider, $phoneNumber, $headers),
            200,
            ['Content-Type' => 'application/xml']
        );
    }

    /**
     * Return error CXML response.
     */
    private function cxmlErrorResponse(string $message): Response
    {
        $this->handOffFailed = true;

        return response(
            CxmlBuilder::unavailable($message),
            200,
            ['Content-Type' => 'application/xml']
        );
    }

    /**
     * Get unique request ID for logging.
     */
    private function getRequestId(): string
    {
        return uniqid('albs_ft_', true);
    }
}
