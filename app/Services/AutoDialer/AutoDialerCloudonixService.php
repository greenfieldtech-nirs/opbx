<?php

declare(strict_types=1);

namespace App\Services\AutoDialer;

use App\Enums\RoutingDestinationType;
use App\Exceptions\DestinationNotWhitelistedException;
use App\Http\Controllers\Voice\CampaignRouteController;
use App\Models\AiAssistant;
use App\Models\AiAssistantLoadBalancer;
use App\Models\AutoDialerCampaign;
use App\Models\AutoDialerDestination;
use App\Models\CloudonixSettings;
use App\Models\ConferenceRoom;
use App\Models\Extension;
use App\Models\IvrMenu;
use App\Scopes\OrganizationScope;
use App\Services\AiAssistant\ProviderRegistry;
use App\Services\AiAssistant\WebSocketUrlBuilder;
use App\Services\CloudonixClient\CloudonixCallsClient;
use App\Services\CloudonixClient\CloudonixDomainsClient;
use App\Services\CxmlBuilder\CxmlBuilder;
use App\Services\PhoneNumberService;
use App\Services\VoiceRouting\AlbsDistributionService;
use App\Services\VoiceRouting\OutboundRoutingService;
use App\Support\PhoneNumberMask;
use Illuminate\Support\Facades\Log;

/**
 * Auto Dialer Cloudonix Integration Service
 *
 * Handles outbound call initiation and management via Cloudonix API.
 * Uses organization-specific Cloudonix credentials and outbound whitelist routing.
 *
 * @see https://developers.cloudonix.com/Documentation/apiWorkflow/callControlAndSessionManagement#outbound-call-from-application
 */
class AutoDialerCloudonixService
{
    private OutboundRoutingService $outboundRouting;

    private PhoneNumberService $phoneNumberService;

    /** The AI assistant (and load balancer) the call being built is routed to, for the AI Real Time Monitor. */
    private ?array $aiTarget = null;

    public function __construct(
        OutboundRoutingService $outboundRouting,
        PhoneNumberService $phoneNumberService
    ) {
        $this->outboundRouting = $outboundRouting;
        $this->phoneNumberService = $phoneNumberService;
    }

    /**
     * Initiate an outbound call for a campaign destination.
     *
     * Uses organization's Cloudonix credentials and outbound whitelist rules
     * to determine the appropriate trunk.
     *
     * @see https://developers.cloudonix.com/Documentation/apiWorkflow/callControlAndSessionManagement#outbound-call-from-application
     *
     * @param  AutoDialerCampaign  $campaign  The campaign initiating the call
     * @param  AutoDialerDestination  $destination  The destination to call
     * @param  CloudonixSettings  $settings  Organization's Cloudonix settings
     * @param  string  $webhookUrl  The webhook URL for call status updates
     * @return array{success: bool, call_id: string|null, session_token: string|null, error: string|null, ai_target?: array{ai_assistant_id: int, ai_load_balancer_id: int|null}|null}
     */
    public function initiateCall(
        AutoDialerCampaign $campaign,
        AutoDialerDestination $destination,
        CloudonixSettings $settings,
        string $webhookUrl,
        ?string $selectedCallerId = null,
        ?int $selectedCallerDidId = null
    ): array {
        $this->aiTarget = null;

        try {
            // Validate that Cloudonix is configured for this organization
            if (! $settings->isConfigured()) {
                Log::error('AutoDialer: Cloudonix not configured for organization', [
                    'campaign_id' => $campaign->id,
                    'organization_id' => $campaign->organization_id,
                ]);

                return [
                    'success' => false,
                    'call_id' => null,
                    'session_token' => null,
                    'error' => 'Cloudonix not configured for this organization',
                ];
            }

            // Build the payload according to Cloudonix API specification
            $payload = $this->buildPayload($campaign, $destination, $webhookUrl, $selectedCallerId);

            Log::info('AutoDialer: Initiating call via Cloudonix', [
                'campaign_id' => $campaign->id,
                'destination_id' => $destination->id,
                'phone_number' => PhoneNumberMask::mask($destination->phone_number),
                'routing_type' => $campaign->routing_destination_type,
                'amd_actions' => [
                    'voicemail' => $campaign->action_voicemail,
                    'human' => $campaign->action_human,
                    'unknown' => $campaign->action_unknown,
                ],
            ]);

            // Make the API call
            $result = $this->makeApiCall($settings, $payload);

            if ($result === null) {
                Log::error('AutoDialer: Failed to initiate call', [
                    'campaign_id' => $campaign->id,
                    'destination_id' => $destination->id,
                ]);

                return [
                    'success' => false,
                    'call_id' => null,
                    'session_token' => null,
                    'error' => 'Failed to initiate call via Cloudonix API',
                ];
            }

            Log::info('AutoDialer: Call initiated successfully', [
                'campaign_id' => $campaign->id,
                'destination_id' => $destination->id,
                'call_id' => $result['callId'] ?? null,
                'session_token' => $result['token'] ?? null,
            ]);

            return [
                'success' => true,
                'call_id' => $result['id'] ?? null,
                'session_token' => $result['token'] ?? null,
                'error' => null,
                'ai_target' => $this->aiTarget,
            ];

        } catch (DestinationNotWhitelistedException $e) {
            Log::warning('AutoDialer: Destination refused, no active outbound whitelist rule allows it', [
                'campaign_id' => $campaign->id,
                'destination_id' => $destination->id,
                'destination' => PhoneNumberMask::mask($destination->phone_number),
                'organization_id' => $campaign->organization_id,
            ]);

            return [
                'success' => false,
                'call_id' => null,
                'session_token' => null,
                'error' => DestinationNotWhitelistedException::REASON,
            ];
        } catch (\Exception $e) {
            Log::error('AutoDialer: Exception while initiating call', [
                'campaign_id' => $campaign->id,
                'destination_id' => $destination->id,
                'exception' => PhoneNumberMask::maskInText($e->getMessage()),
            ]);

            return [
                'success' => false,
                'call_id' => null,
                'session_token' => null,
                'error' => PhoneNumberMask::maskInText($e->getMessage()),
            ];
        }
    }

    /**
     * Build the API payload according to Cloudonix specification.
     *
     * @see https://developers.cloudonix.com/Documentation/apiWorkflow/callControlAndSessionManagement#outbound-call-from-application
     *
     * @return array<string, mixed>
     */
    private function buildPayload(
        AutoDialerCampaign $campaign,
        AutoDialerDestination $destination,
        string $webhookUrl,
        ?string $selectedCallerId = null
    ): array {
        // Whitelist gate first: a refused destination must not reach any provider request.
        $trunk = $this->determineOutboundTrunk($campaign, $destination);

        // Use selected Caller ID from pool if provided, otherwise fall back to campaign default
        $callerId = $selectedCallerId ?? $campaign->caller_id;

        // Mandatory fields
        $payload = [
            'destination' => $destination->phone_number,
            'caller-id' => $callerId,
        ];

        // Add routing destination (application, url, or cxml)
        $routingPayload = $this->buildRoutingPayload($campaign, $destination);
        $payload = array_merge($payload, $routingPayload);

        if ($trunk !== null) {
            $payload['trunk'] = $trunk;
        }

        // Optional: Timeout
        if ($campaign->dial_timeout) {
            $payload['timeout'] = $campaign->dial_timeout;
        }

        // "Connect when": 'connected' (default) runs the application on answer, 'immediately' while ringing.
        $payload['execute'] = $campaign->destination_connect === 'immediately' ? 'immediately' : 'connected';

        // Optional: Time limit
        if ($campaign->time_limit) {
            $payload['timeLimit'] = $campaign->time_limit;
        }

        // Optional: Recording
        if ($campaign->record_calls) {
            $payload['record'] = true;
            $payload['recordingStatusCallback'] = $webhookUrl;
            $payload['recordingStatusCallbackEvent'] = 'completed';
        }

        // Optional: Callback URL for session status updates
        $payload['callback'] = $webhookUrl;

        // Deadline: reject the call if it has not started within 5 minutes.
        // Cloudonix expects an ISO-8601 timestamp for this field.
        $payload['deadline'] = now()->addMinutes(5)->toIso8601String();

        return $payload;
    }

    /**
     * Build routing payload (application, url, or cxml).
     *
     * @return array<string, mixed>
     */
    private function buildRoutingPayload(AutoDialerCampaign $campaign, AutoDialerDestination $destination): array
    {
        // Generate CXML based on campaign routing type
        $cxml = $this->generateCxmlForCampaign($campaign, $destination);

        return ['cxml' => $cxml];
    }

    /**
     * Generate CXML for a campaign based on its routing destination type.
     *
     * @param  AutoDialerCampaign  $campaign  The campaign to generate CXML for
     * @return string The generated CXML
     */
    private function generateCxmlForCampaign(AutoDialerCampaign $campaign, AutoDialerDestination $destination): string
    {
        try {
            // Handle both enum and string values
            $routingType = $campaign->routing_destination_type;
            if ($routingType instanceof RoutingDestinationType) {
                $routingType = $routingType->value;
            } elseif (is_object($routingType)) {
                // Handle enum objects that may be passed from database
                $routingType = (string) $routingType;
            }

            // Build Cloudonix-style parameters for WebSocket URL substitution
            $cloudonixParams = [
                'session' => uniqid('ad-', true),
                'from' => $campaign->caller_id ?? '',
                'to' => $destination->phone_number ?? '',
            ];

            switch ($routingType) {
                case 'ai_assistant':
                    $innerCxml = $this->generateAiAssistantCxml($campaign, $destination, $cloudonixParams);
                    break;

                case 'ai_load_balancer':
                    $innerCxml = $this->generateAiLoadBalancerCxml($campaign, $destination, $cloudonixParams);
                    break;

                case 'extension':
                    $innerCxml = $this->generateExtensionCxml($campaign);
                    break;

                case 'ring_group':
                case 'call_queue':
                    // Routed once answered, when the live session exists (queues and ring groups need it).
                    $innerCxml = (new CxmlBuilder)->redirect(CampaignRouteController::signedUrl(
                        $campaign->organization_id,
                        RoutingDestinationType::from($routingType),
                        (int) $campaign->routing_destination_id
                    ))->build();
                    break;

                case 'conference_room':
                    $innerCxml = $this->generateConferenceRoomCxml($campaign);
                    break;

                case 'ivr_menu':
                    $innerCxml = $this->generateIvrMenuCxml($campaign);
                    break;

                case 'hangup':
                    $innerCxml = $this->buildHangupCxml();
                    break;

                default:
                    Log::warning('AutoDialer: Unknown routing destination type', [
                        'campaign_id' => $campaign->id,
                        'routing_type' => $routingType,
                    ]);

                    $innerCxml = $this->buildHangupCxml();
            }

            // Wrap with WebSocket-based AMD stream if actions are configured
            return $this->wrapCxmlWithAmdStream($campaign, $innerCxml);
        } catch (\Exception $e) {
            Log::error('AutoDialer: Failed to generate CXML for campaign', [
                'campaign_id' => $campaign->id,
                'routing_type' => $campaign->routing_destination_type?->value ?? 'unknown',
                'error' => PhoneNumberMask::maskInText($e->getMessage()),
            ]);

            return $this->buildHangupCxml();
        }
    }

    /**
     * Generate CXML for AI Assistant routing.
     *
     * @param  AutoDialerCampaign  $campaign  The campaign
     * @param  AutoDialerDestination  $destination  The destination being dialed
     * @param  array<string, string>  $cloudonixParams  Runtime params (session, from, to)
     * @return string The generated CXML
     */
    private function generateAiAssistantCxml(AutoDialerCampaign $campaign, AutoDialerDestination $destination, array $cloudonixParams): string
    {
        $aiAssistant = AiAssistant::withoutGlobalScope(OrganizationScope::class)
            ->where('id', $campaign->routing_destination_id)
            ->where('organization_id', $campaign->organization_id)
            ->first();

        if (! $aiAssistant) {
            Log::error('AutoDialer: AI Assistant not found for campaign', [
                'campaign_id' => $campaign->id,
                'ai_assistant_id' => $campaign->routing_destination_id,
            ]);

            return $this->buildHangupCxml();
        }

        $this->aiTarget = ['ai_assistant_id' => $aiAssistant->id, 'ai_load_balancer_id' => null];

        $config = $aiAssistant->configuration ?? [];
        $protocol = $aiAssistant->protocol;
        $provider = $aiAssistant->provider;
        $metadata = MetadataHelper::flatten($destination->metadata ?? []);

        if ($protocol === 'websocket') {
            return $this->generateWebSocketCxml($aiAssistant, $config, $provider, $cloudonixParams, $metadata);
        }

        if ($protocol === 'dummy') {
            return $this->generateDummyCxml($aiAssistant, $metadata);
        }

        return $this->generateSipCxml($aiAssistant, $config, $provider, $metadata);
    }

    /**
     * Generate CXML for WebSocket-based AI Assistant.
     *
     * @param  AiAssistant  $aiAssistant  The AI assistant
     * @param  array<string, mixed>  $config  The assistant configuration
     * @param  string|null  $provider  The provider name
     * @param  array<string, string>  $cloudonixParams  Runtime params (session, from, to)
     * @param  array<string, string>  $metadata  Flattened destination metadata
     * @return string The generated CXML
     */
    private function generateWebSocketCxml(AiAssistant $aiAssistant, array $config, ?string $provider, array $cloudonixParams, array $metadata = []): string
    {
        if (! $provider) {
            Log::error('AutoDialer: AI Assistant provider not configured', [
                'ai_assistant_id' => $aiAssistant->id,
            ]);

            return $this->buildHangupCxml();
        }

        // Get provider registry to resolve URL template
        $providerRegistry = app(ProviderRegistry::class);
        $providerDef = $providerRegistry->getProvider($provider);

        if (! $providerDef || ! $providerDef->isWebSocketProvider()) {
            Log::error('AutoDialer: Invalid WebSocket provider configuration', [
                'ai_assistant_id' => $aiAssistant->id,
                'provider' => $provider,
            ]);

            return $this->buildHangupCxml();
        }

        // Build WebSocket URL — substitute both config values and Cloudonix params
        $urlBuilder = app(WebSocketUrlBuilder::class);
        $websocketUrl = $urlBuilder->buildUrl(
            $providerDef->urlTemplate,
            $config,
            $cloudonixParams
        );

        Log::debug('AutoDialer: Generated WebSocket URL for AI Assistant', [
            'ai_assistant_id' => $aiAssistant->id,
            'provider' => $provider,
            'websocket_url' => $websocketUrl,
        ]);

        // Generate CXML with Connect>Stream verb
        return CxmlBuilder::streamToWebSocket($websocketUrl, $metadata);
    }

    /**
     * Generate CXML for dummy AI Assistant.
     *
     * @param  AiAssistant  $aiAssistant  The AI assistant
     * @param  array<string, string>  $metadata  Flattened destination metadata
     * @return string The generated CXML
     */
    private function generateDummyCxml(AiAssistant $aiAssistant, array $metadata = []): string
    {
        Log::debug('AutoDialer: Using dummy AI provider', [
            'ai_assistant_id' => $aiAssistant->id,
        ]);

        return CxmlBuilder::dummyAiMessage($metadata);
    }

    /**
     * Generate CXML for SIP-based AI Assistant.
     *
     * @param  AiAssistant  $aiAssistant  The AI assistant
     * @param  array<string, mixed>  $config  The assistant configuration
     * @param  string|null  $provider  The provider name
     * @param  array<string, string>  $metadata  Flattened destination metadata
     * @return string The generated CXML
     */
    private function generateSipCxml(AiAssistant $aiAssistant, array $config, ?string $provider, array $metadata = []): string
    {
        $headers = MetadataHelper::toSipHeaders($metadata);

        // Check if AI Assistant has service URL (preferred for generic service URLs)
        $extension = Extension::withoutGlobalScope(OrganizationScope::class)
            ->where('ai_assistant_id', $aiAssistant->id)
            ->where('organization_id', $aiAssistant->organization_id)
            ->first();

        if ($extension && $extension->service_url) {
            Log::debug('AutoDialer: Using extension service URL for SIP routing', [
                'ai_assistant_id' => $aiAssistant->id,
                'extension_id' => $extension->id,
                'service_url' => $extension->service_url,
            ]);

            return CxmlBuilder::dialService(
                $extension->service_url,
                $extension->service_token,
                $extension->service_params ?? [],
                $headers
            );
        }

        // Fall back to legacy provider + phone number format
        $phoneNumber = $config['phone_number'] ?? null;

        if (! $provider || ! $phoneNumber) {
            Log::error('AutoDialer: SIP AI Assistant missing provider or phone number', [
                'ai_assistant_id' => $aiAssistant->id,
                'provider' => $provider,
                'has_phone_number' => ! empty($phoneNumber),
            ]);

            return $this->buildHangupCxml();
        }

        Log::debug('AutoDialer: Using provider format for SIP routing', [
            'ai_assistant_id' => $aiAssistant->id,
            'provider' => $provider,
            'phone_number' => $phoneNumber,
        ]);

        return CxmlBuilder::dialServiceProvider($provider, $phoneNumber, $headers);
    }

    /**
     * Generate CXML for AI Load Balancer routing.
     *
     * @param  AutoDialerCampaign  $campaign  The campaign
     * @param  AutoDialerDestination  $destination  The destination being dialed
     * @param  array<string, string>  $cloudonixParams  Runtime params (session, from, to)
     * @return string The generated CXML
     */
    private function generateAiLoadBalancerCxml(AutoDialerCampaign $campaign, AutoDialerDestination $destination, array $cloudonixParams): string
    {
        $loadBalancer = AiAssistantLoadBalancer::withoutGlobalScope(OrganizationScope::class)
            ->with(['members' => function ($query) {
                $query->where('status', 'active')
                    ->whereHas('aiAssistant', function ($q) {
                        $q->withoutGlobalScope(OrganizationScope::class)
                            ->where('status', 'active');
                    })
                    ->with(['aiAssistant' => function ($q) {
                        $q->withoutGlobalScope(OrganizationScope::class);
                    }]);
            }])
            ->where('id', $campaign->routing_destination_id)
            ->where('organization_id', $campaign->organization_id)
            ->first();

        if (! $loadBalancer) {
            Log::error('AutoDialer: AI Load Balancer not found for campaign', [
                'campaign_id' => $campaign->id,
                'load_balancer_id' => $campaign->routing_destination_id,
            ]);

            return $this->buildHangupCxml();
        }

        // Select AI assistant using the distribution service (respects strategy)
        $distributionService = app(AlbsDistributionService::class);
        $aiAssistant = $distributionService->selectAssistant($loadBalancer);

        if (! $aiAssistant) {
            Log::error('AutoDialer: No active AI Assistant found in load balancer', [
                'campaign_id' => $campaign->id,
                'load_balancer_id' => $loadBalancer->id,
            ]);

            return $this->buildHangupCxml();
        }

        // Build the follow-through callback URL so Cloudonix can try the next
        // assistant if this one fails (busy, no-answer, etc.)
        $callbackUrl = $this->buildAlbFollowThroughUrl($loadBalancer, $aiAssistant, $campaign);
        $this->aiTarget = ['ai_assistant_id' => $aiAssistant->id, 'ai_load_balancer_id' => $loadBalancer->id];

        $config = $aiAssistant->configuration ?? [];
        $protocol = $aiAssistant->protocol;
        $provider = $aiAssistant->provider;
        $metadata = MetadataHelper::flatten($destination->metadata ?? []);

        Log::info('AutoDialer: Routing to AI Load Balancer assistant', [
            'campaign_id' => $campaign->id,
            'load_balancer_id' => $loadBalancer->id,
            'assistant_id' => $aiAssistant->id,
            'assistant_name' => $aiAssistant->name,
            'protocol' => $protocol,
            'callback_url' => $callbackUrl,
        ]);

        if ($protocol === 'websocket') {
            return $this->generateWebSocketCxmlWithAction($aiAssistant, $config, $provider, $cloudonixParams, $callbackUrl, $metadata);
        }

        if ($protocol === 'dummy') {
            return $this->generateDummyCxml($aiAssistant, $metadata);
        }

        return $this->generateSipCxmlWithAction($aiAssistant, $config, $provider, $callbackUrl, $metadata);
    }

    /**
     * Build the ALB follow-through callback URL.
     */
    private function buildAlbFollowThroughUrl(
        AiAssistantLoadBalancer $loadBalancer,
        AiAssistant $currentAssistant,
        AutoDialerCampaign $campaign
    ): string {
        $cloudonixSettings = CloudonixSettings::forOrganization($campaign->organization_id);

        $baseUrl = $cloudonixSettings
            ? rtrim($cloudonixSettings->effective_webhook_base_url ?? config('app.url'), '/')
            : rtrim(config('app.url'), '/');

        $relativeUrl = route('voice.albs-follow-through', [
            'albs_id' => $loadBalancer->id,
            'current_assistant_id' => $currentAssistant->id,
        ], false);

        return $baseUrl.$relativeUrl;
    }

    /**
     * Generate WebSocket CXML with follow-through action callback.
     */
    private function generateWebSocketCxmlWithAction(
        AiAssistant $aiAssistant,
        array $config,
        ?string $provider,
        array $cloudonixParams,
        string $callbackUrl,
        array $metadata = []
    ): string {
        if (! $provider) {
            return $this->buildHangupCxml();
        }

        $providerRegistry = app(ProviderRegistry::class);
        $providerDef = $providerRegistry->getProvider($provider);

        if (! $providerDef || ! $providerDef->isWebSocketProvider()) {
            return $this->buildHangupCxml();
        }

        try {
            $urlBuilder = app(WebSocketUrlBuilder::class);
            $websocketUrl = $urlBuilder->buildUrl($providerDef->urlTemplate, $config, $cloudonixParams);

            return CxmlBuilder::streamToWebSocketWithAction($websocketUrl, $callbackUrl, $metadata);
        } catch (\InvalidArgumentException $e) {
            Log::error('AutoDialer: Failed to build WebSocket URL for ALB', [
                'ai_assistant_id' => $aiAssistant->id,
                'error' => PhoneNumberMask::maskInText($e->getMessage()),
            ]);

            return $this->buildHangupCxml();
        }
    }

    /**
     * Generate SIP CXML with follow-through action callback.
     */
    private function generateSipCxmlWithAction(
        AiAssistant $aiAssistant,
        array $config,
        ?string $provider,
        string $callbackUrl,
        array $metadata = []
    ): string {
        $phoneNumber = $config['phone_number'] ?? null;

        if (! $provider || ! $phoneNumber) {
            return $this->buildHangupCxml();
        }

        $headers = MetadataHelper::toSipHeaders($metadata);

        return CxmlBuilder::dialServiceProviderWithAction($provider, $phoneNumber, $callbackUrl, $headers);
    }

    /**
     * Get active AI assistant from load balancer.
     *
     * @param  AiAssistantLoadBalancer  $loadBalancer  The load balancer
     * @return AiAssistant|null The active AI assistant or null
     */
    private function getActiveAssistantFromLoadBalancer(AiAssistantLoadBalancer $loadBalancer): ?AiAssistant
    {
        // Get active members
        $activeMembers = $loadBalancer->members()
            ->where('status', 'active')
            ->whereHas('aiAssistant', fn ($q) => $q->where('status', 'active'))
            ->orderBy('position')
            ->get();

        if ($activeMembers->isEmpty()) {
            return null;
        }

        // Simple round-robin: get the first active member
        // In a production environment, you might want to track last used member
        $member = $activeMembers->first();

        return $member?->aiAssistant;
    }

    /**
     * Generate CXML for Extension routing.
     *
     * @param  AutoDialerCampaign  $campaign  The campaign
     * @return string The generated CXML
     */
    private function generateExtensionCxml(AutoDialerCampaign $campaign): string
    {
        $extension = Extension::withoutGlobalScope(OrganizationScope::class)
            ->where('id', $campaign->routing_destination_id)
            ->where('organization_id', $campaign->organization_id)
            ->first();

        if (! $extension) {
            Log::error('AutoDialer: Extension not found for campaign', [
                'campaign_id' => $campaign->id,
                'extension_id' => $campaign->routing_destination_id,
            ]);

            return $this->buildHangupCxml();
        }

        if (! $extension->isActive()) {
            Log::error('AutoDialer: Extension is not active', [
                'campaign_id' => $campaign->id,
                'extension_id' => $extension->id,
                'extension_number' => $extension->extension_number,
            ]);

            return $this->buildHangupCxml();
        }

        $sipUri = $extension->getSipUri();

        if (! $sipUri) {
            Log::error('AutoDialer: Extension has no valid SIP URI', [
                'campaign_id' => $campaign->id,
                'extension_id' => $extension->id,
                'extension_number' => $extension->extension_number,
            ]);

            return $this->buildHangupCxml();
        }

        Log::debug('AutoDialer: Generated extension CXML', [
            'campaign_id' => $campaign->id,
            'extension_id' => $extension->id,
            'extension_number' => $extension->extension_number,
        ]);

        return CxmlBuilder::dialExtension($sipUri, $campaign->dial_timeout ?? 30);
    }

    /**
     * Generate CXML for Conference Room routing.
     *
     * @param  AutoDialerCampaign  $campaign  The campaign
     * @return string The generated CXML
     */
    private function generateConferenceRoomCxml(AutoDialerCampaign $campaign): string
    {
        $conferenceRoom = ConferenceRoom::withoutGlobalScope(OrganizationScope::class)
            ->where('id', $campaign->routing_destination_id)
            ->where('organization_id', $campaign->organization_id)
            ->first();

        if (! $conferenceRoom) {
            Log::error('AutoDialer: Conference room not found for campaign', [
                'campaign_id' => $campaign->id,
                'conference_room_id' => $campaign->routing_destination_id,
            ]);

            return $this->buildHangupCxml();
        }

        if (! $conferenceRoom->isActive()) {
            Log::error('AutoDialer: Conference room is not active', [
                'campaign_id' => $campaign->id,
                'conference_room_id' => $conferenceRoom->id,
            ]);

            return $this->buildHangupCxml();
        }

        Log::debug('AutoDialer: Generated conference room CXML', [
            'campaign_id' => $campaign->id,
            'conference_room_id' => $conferenceRoom->id,
            'conference_room_name' => $conferenceRoom->name,
        ]);

        return CxmlBuilder::joinConference(
            'room_'.$conferenceRoom->id,
            $conferenceRoom->max_participants,
            $conferenceRoom->mute_on_entry,
            $conferenceRoom->announce_join_leave
        );
    }

    /**
     * Generate CXML for IVR Menu routing.
     *
     * @param  AutoDialerCampaign  $campaign  The campaign
     * @return string The generated CXML
     */
    private function generateIvrMenuCxml(AutoDialerCampaign $campaign): string
    {
        $ivrMenu = IvrMenu::withoutGlobalScope(OrganizationScope::class)
            ->where('id', $campaign->routing_destination_id)
            ->where('organization_id', $campaign->organization_id)
            ->first();

        if (! $ivrMenu) {
            Log::error('AutoDialer: IVR menu not found for campaign', [
                'campaign_id' => $campaign->id,
                'ivr_menu_id' => $campaign->routing_destination_id,
            ]);

            return $this->buildHangupCxml();
        }

        if (! $ivrMenu->isActive()) {
            Log::error('AutoDialer: IVR menu is not active', [
                'campaign_id' => $campaign->id,
                'ivr_menu_id' => $ivrMenu->id,
            ]);

            return $this->buildHangupCxml();
        }

        // Generate webhook URL for IVR input handling
        $webhookBaseUrl = config('app.webhook_base_url') ?? config('app.url');
        $actionUrl = rtrim($webhookBaseUrl, '/').'/api/voice/ivr-input?menu_id='.$ivrMenu->id;

        // Build the IVR prompt
        $nestedVerbs = '';
        if ($ivrMenu->audio_file_path) {
            $nestedVerbs .= CxmlBuilder::playXml($ivrMenu->audio_file_path);
        } elseif ($ivrMenu->tts_text) {
            $nestedVerbs .= CxmlBuilder::sayXml($ivrMenu->tts_text, $ivrMenu->tts_voice ?? null);
        }

        Log::debug('AutoDialer: Generated IVR menu CXML', [
            'campaign_id' => $campaign->id,
            'ivr_menu_id' => $ivrMenu->id,
            'has_audio' => (bool) $ivrMenu->audio_file_path,
        ]);

        return CxmlBuilder::gather(
            $nestedVerbs,
            $actionUrl,
            $ivrMenu->inter_digit_timeout ?? 5,
            '#',
            1,
            1,
            $ivrMenu->max_timeout ?? null
        );
    }

    /**
     * Get the dialer application ID for the campaign's organization.
     *
     * @deprecated This method is no longer used. CXML is now generated inline.
     */
    private function getDialerApplicationId(AutoDialerCampaign $campaign): int
    {
        // For now, return the default application from Cloudonix settings
        // This should be the application's voice application ID
        // In a real implementation, you might want to store this per-campaign
        // or use a specific dialer application

        // Get the organization's default voice application
        $settings = CloudonixSettings::forOrganization($campaign->organization_id);

        if ($settings && $settings->voice_application_id) {
            return $settings->voice_application_id;
        }

        // Fallback - this should be configured
        Log::warning('AutoDialer: No voice application configured for organization', [
            'campaign_id' => $campaign->id,
            'organization_id' => $campaign->organization_id,
        ]);

        return 0;
    }

    /**
     * Build hangup CXML for invalid/unknown routing types.
     */
    private function buildHangupCxml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><Response><Hangup/></Response>';
    }

    /**
     * Wrap CXML with WebSocket-based AMD stream if campaign has actions configured.
     *
     * Extracts inner content from the existing CXML and rebuilds with
     * <Start><Stream url="..."><Parameter .../></Stream></Start> prepended.
     */
    private function wrapCxmlWithAmdStream(AutoDialerCampaign $campaign, string $cxml): string
    {
        // If no AMD actions are configured, return CXML as-is
        if (empty($campaign->action_voicemail) && empty($campaign->action_human) && empty($campaign->action_unknown)) {
            return $cxml;
        }

        $streamUrl = $this->buildAmdStreamUrl($campaign);
        if (! $streamUrl) {
            Log::warning('AutoDialer: Cannot build AMD stream URL, returning CXML without AMD', [
                'campaign_id' => $campaign->id,
            ]);

            return $cxml;
        }

        // Extract inner content from existing <Response>...</Response>
        $innerContent = $this->extractResponseInnerContent($cxml);

        // Build AMD stream parameters
        $params = [];
        if ($campaign->action_voicemail) {
            $params[] = $this->buildAmdParameter('action_voicemail', $campaign->action_voicemail);
        }
        if ($campaign->action_human) {
            $params[] = $this->buildAmdParameter('action_human', $campaign->action_human);
        }
        if ($campaign->action_unknown) {
            $params[] = $this->buildAmdParameter('action_unknown', $campaign->action_unknown);
        }

        $parametersXml = implode("\n        ", $params);

        return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<Response>
  <Start>
    <Stream url="{$streamUrl}">
        {$parametersXml}
    </Stream>
  </Start>
  {$innerContent}
</Response>
XML;
    }

    /**
     * Build the AMD stream WebSocket URL from Cloudonix settings.
     */
    private function buildAmdStreamUrl(AutoDialerCampaign $campaign): ?string
    {
        $settings = CloudonixSettings::forOrganization($campaign->organization_id);
        if (! $settings) {
            return null;
        }

        $baseUrl = rtrim($settings->webhook_base_url ?? config('app.url'), '/');
        // Convert https:// to wss:// and http:// to ws://
        $baseUrl = preg_replace('/^https:\/\//', 'wss://', $baseUrl);
        $baseUrl = preg_replace('/^http:\/\//', 'ws://', $baseUrl);

        return "{$baseUrl}/ws/amd/detect";
    }

    /**
     * Extract inner content from a <Response>...</Response> XML string.
     */
    private function extractResponseInnerContent(string $cxml): string
    {
        // Strip XML declaration
        $cxml = preg_replace('/<\?xml[^?]*\?>/', '', $cxml);
        // Strip <Response> and </Response> tags
        $cxml = preg_replace('/<Response>\s*/', '', $cxml);
        $cxml = preg_replace('/\s*<\/Response>/', '', $cxml);

        return trim($cxml);
    }

    /**
     * Build a single AMD action parameter XML element.
     */
    private function buildAmdParameter(string $name, string $value): string
    {
        $escapedValue = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        return "<Parameter name=\"{$name}\" value=\"{$escapedValue}\" />";
    }

    /**
     * Determine the outbound trunk from the whitelist rule that allows this destination.
     *
     * @return string|null The rule's trunk, or null when the rule has none (Cloudonix default routing)
     *
     * @throws DestinationNotWhitelistedException when no active rule allows the destination
     */
    private function determineOutboundTrunk(
        AutoDialerCampaign $campaign,
        AutoDialerDestination $destination
    ): ?string {
        $whitelistEntry = $this->outboundRouting->findOutboundWhitelistEntry(
            $campaign->organization_id,
            $destination->phone_number
        );

        if ($whitelistEntry === null) {
            throw new DestinationNotWhitelistedException;
        }

        if (empty($whitelistEntry->outbound_trunk_name)) {
            Log::warning('AutoDialer: Whitelist entry has no trunk configured', [
                'campaign_id' => $campaign->id,
                'whitelist_entry_id' => $whitelistEntry->id,
            ]);

            return null;
        }

        Log::info('AutoDialer: Using outbound trunk from whitelist', [
            'campaign_id' => $campaign->id,
            'destination' => PhoneNumberMask::mask($destination->phone_number),
            'trunk' => $whitelistEntry->outbound_trunk_name,
            'whitelist_entry_id' => $whitelistEntry->id,
        ]);

        return $whitelistEntry->outbound_trunk_name;
    }

    /**
     * Make the API call to Cloudonix.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    private function makeApiCall(CloudonixSettings $settings, array $payload): ?array
    {
        Log::debug('AutoDialer: Making Cloudonix API call', [
            'payload' => $payload,
        ]);

        $data = (new CloudonixCallsClient($settings))->originateApplicationCall($payload);

        if ($data !== null) {
            Log::info('AutoDialer: Cloudonix API call successful', [
                'call_id' => $data['id'] ?? $data['callId'] ?? null,
                'session_token' => $data['token'] ?? null,
            ]);
        }

        return $data;
    }

    /**
     * Validate Cloudonix credentials.
     *
     * @return array{valid: bool, profile: array<string, mixed>|null}
     */
    public static function validateCredentials(string $domainUuid, string $apiKey): array
    {
        return CloudonixDomainsClient::validateDomainCredentials($domainUuid, $apiKey);
    }
}
