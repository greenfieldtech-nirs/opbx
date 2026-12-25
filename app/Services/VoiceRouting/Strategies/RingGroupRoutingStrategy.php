<?php

declare(strict_types=1);

namespace App\Services\VoiceRouting\Strategies;

use App\Enums\ExtensionType;
use App\Enums\RingGroupFallbackAction;
use App\Enums\RingGroupStrategy as StrategyEnum;
use App\Models\AiAssistant;
use App\Models\AiAssistantLoadBalancer;
use App\Models\CallQueue;
use App\Models\DidNumber;
use App\Models\Extension;
use App\Models\IvrMenu;
use App\Models\RingGroup;
use App\Scopes\OrganizationScope;
use App\Services\CallRecording\CallRecordingDecision;
use App\Services\CallRecording\CallRecordingDecisionService;
use App\Services\CloudonixSettingsResolver;
use App\Services\CxmlBuilder\CxmlBuilder;
use App\Services\VoiceRouting\AlbsDistributionService;
use App\Services\VoiceRouting\ForwardTargetPolicy;
use App\Services\VoiceRouting\RingGroupConferenceService;
use App\Services\VoiceRouting\RingGroupSwitchCap;
use App\Services\VoiceRouting\VoiceRoutingManager;
use App\Support\PhoneNumberMask;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class RingGroupRoutingStrategy implements RoutingStrategy
{
    private const VISITED_RING_GROUPS_ATTRIBUTE = 'visited_ring_group_ids';

    // Groups whose Forward member already hopped to another extension in this request; kept apart from the
    // visited list because marking a group visited at the hop would make its own later fallback hang up.
    private const FORWARD_HOP_RING_GROUPS_ATTRIBUTE = 'forward_hop_ring_group_ids';

    public function __construct(private readonly ForwardTargetPolicy $forwardPolicy) {}

    /**
     * Generate a callback URL for ring group follow-through/fallback.
     *
     * When all ring group members fail or don't answer, Cloudonix will call this URL
     * which will trigger the fallback action configured for the ring group.
     *
     * @param  RingGroup  $ringGroup  The ring group
     * @param  Request  $request  The original request
     * @param  int  $attemptNumber  The attempt number (for sequential routing)
     * @return string The full callback URL
     */
    private function getRingGroupCallbackUrl(RingGroup $ringGroup, Request $request, int $attemptNumber = 0): string
    {
        $organizationId = $request->input('_organization_id');
        $baseUrl = app(CloudonixSettingsResolver::class)->webhookBaseUrl((int) $organizationId);

        // Build session data with ring group context
        $sessionData = [
            'ring_group_id' => $ringGroup->id,
            'attempt_number' => $attemptNumber,
            'organization_id' => $ringGroup->organization_id,
            'callback_type' => 'ring_group_fallback',
        ];

        $relativeUrl = route('voice.ring-group-callback', [
            'ring_group_id' => $ringGroup->id,
            'attempt_number' => $attemptNumber,
            'session_data' => json_encode($sessionData),
        ], false);

        return $baseUrl.$relativeUrl;
    }

    public function canHandle(ExtensionType $type): bool
    {
        return $type === ExtensionType::RING_GROUP;
    }

    private function resolveRecording(Request $request): CallRecordingDecision
    {
        return app(CallRecordingDecisionService::class)->resolve(
            (int) $request->input('_organization_id'),
            $request->input('_call_category', 'inbound')
        );
    }

    public function route(Request $request, DidNumber $did, array $destination): Response
    {
        /** @var RingGroup $ringGroup */
        $ringGroup = $destination['ring_group'] ?? null;

        if (! $ringGroup) {
            return response(CxmlBuilder::unavailable('Ring group not found'), 200, ['Content-Type' => 'application/xml']);
        }

        if (! $ringGroup->isActive()) {
            return response(CxmlBuilder::unavailable('Ring group is inactive'), 200, ['Content-Type' => 'application/xml']);
        }

        // Check if this is a callback (subsequent attempt) or initial call
        $attempt = (int) $request->input('SessionData.attempt_number', 0);
        $callbackType = $request->input('SessionData.callback_type');

        // If attempt number is not in SessionData, try to get it from query params or session_data
        if ($attempt === 0) {
            $attempt = (int) $request->input('attempt_number', 0);
            if ($attempt === 0) {
                // Try to extract from session_data JSON
                $sessionDataJson = $request->input('session_data');
                if ($sessionDataJson) {
                    $sessionData = json_decode($sessionDataJson, true);
                    $attempt = (int) ($sessionData['attempt_number'] ?? 0);
                    $callbackType = $sessionData['callback_type'] ?? $callbackType;
                }
            }
        }

        // The attempt and rr_start in a callback belong to the group that built the URL: a group reached
        // through another group's fallback starts at its own first member.
        $callbackGroupId = $request->input('ring_group_id');
        if ($callbackGroupId !== null && (int) $callbackGroupId !== $ringGroup->id) {
            $attempt = 0;
            $request->merge(['rr_start' => null]);
        }

        // For simultaneous ring groups, if this is a callback (all targets failed),
        // immediately trigger fallback instead of re-dialing
        if ($ringGroup->strategy === StrategyEnum::SIMULTANEOUS && $callbackType === 'ring_group_fallback') {
            Log::info('RingGroupRoutingStrategy: Simultaneous ring callback received, triggering fallback', [
                'ring_group_id' => $ringGroup->id,
                'ring_group_name' => $ringGroup->name,
                'attempt' => $attempt,
            ]);

            return $this->handleFallback($ringGroup, $request);
        }

        if ($ringGroup->strategy === StrategyEnum::SIMULTANEOUS) {
            return $this->handleSimultaneous($ringGroup, $request);
        }

        return $this->handleSequential($ringGroup, $request, $attempt);
    }

    /**
     * Every member rings in its own session (RingGroupConferenceService) while the caller waits in a
     * conference room with hold music; the member who answers joins the room. Nothing could be rung:
     * fallback right away.
     */
    private function handleSimultaneous(RingGroup $ringGroup, Request $request): Response
    {
        // Member extension number => what its session rings: the extension itself, or a Forward member's target.
        $destinations = [];
        foreach ($ringGroup->getMembers() as $member) {
            $destination = $member->type === ExtensionType::FORWARD
                ? $this->forwardPolicy->dialTarget((string) ($member->configuration['forward_to'] ?? ''))
                : $member->extension_number;

            if (! $destination) {
                Log::warning('RingGroupRoutingStrategy: Forward extension has no destination configured', [
                    'ring_group_id' => $ringGroup->id,
                    'member_extension_number' => $member->extension_number,
                ]);

                continue;
            }

            // The offer hands this value to the provider as is, so only a strict E.164 number may pass.
            if ($member->type === ExtensionType::FORWARD && ! $this->forwardPolicy->allowsRawDialAtDial(
                (int) $ringGroup->organization_id,
                (string) $destination,
                $this->forwardLogContext($ringGroup, $member),
            )) {
                continue;
            }

            $destinations[$member->extension_number] = (string) $destination;
        }

        $callerToken = (string) ($request->input('Session') ?: $request->input('CallSid'));
        $conference = app(RingGroupConferenceService::class);

        if ($destinations === [] || $callerToken === ''
            || ! $conference->offer($ringGroup, $callerToken, (string) $request->input('From', ''), $destinations)) {
            Log::warning('RingGroupRoutingStrategy: No member of the simultaneous ring group could be rung', [
                'ring_group_id' => $ringGroup->id,
                'member_count' => count($destinations),
            ]);

            return $this->handleFallback($ringGroup, $request);
        }

        $recording = $this->resolveRecording($request);

        return (new CxmlBuilder)
            ->dialQueueConference(
                $conference->roomName($ringGroup->id, $callerToken),
                record: $recording->record !== null,
                recordingStatusCallback: $recording->recordingStatusCallback,
            )
            ->toResponse();
    }

    private function handleSequential(RingGroup $ringGroup, Request $request, int $attempt): Response
    {
        // Get all members
        $members = $ringGroup->getMembers();

        // If no members, fallback
        if ($members->isEmpty()) {
            return $this->handleFallback($ringGroup, $request);
        }

        // Get ring turns (default to 1 if not set)
        $ringTurns = max(1, $ringGroup->ring_turns ?? 1);
        $memberCount = $members->count();
        $totalAttemptsAllowed = $memberCount * $ringTurns;

        // If we've exhausted all ring turns, fallback
        if ($attempt >= $totalAttemptsAllowed) {
            Log::info('RingGroupRoutingStrategy: All ring attempts exhausted, triggering fallback', [
                'ring_group_id' => $ringGroup->id,
                'ring_group_name' => $ringGroup->name,
                'total_members' => $memberCount,
                'ring_turns' => $ringTurns,
                'total_attempts_allowed' => $totalAttemptsAllowed,
                'final_attempt' => $attempt,
                'fallback_action' => $ringGroup->fallback_action->value,
            ]);

            return $this->handleFallback($ringGroup, $request);
        }

        // Calculate which member to try in this attempt
        // Using modulo to cycle through members for each ring turn
        $memberIndex = ($this->roundRobinStart($ringGroup, $request, $attempt, $memberCount) + $attempt) % $memberCount;

        // Get the specific member
        $member = $members->values()->get($memberIndex);

        if (! $member) {
            return $this->handleFallback($ringGroup, $request);
        }

        // Check if member is a forward extension
        if ($member->type === ExtensionType::FORWARD) {
            return $this->handleMemberForwardExtension($ringGroup, $member, $request, $attempt);
        }

        $sipUri = $member->extension_number;

        // Build Action URL for next attempt
        // We need a URL that points back to the VoiceRoutingController callback handler
        // which will delegate back to this strategy via Manager.
        // Assuming /api/voice/callback/ring-group endpoint
        // And we need to pass state data.

        // Cloudonix CXML Dial Action supports params? Usually as URL query params.
        // But CxmlBuilder uses 'action' attribute.

        $nextAttempt = $attempt + 1;

        // Get the organization's webhook base URL for consistent callback URLs
        $organizationId = $request->input('_organization_id');
        $baseUrl = app(CloudonixSettingsResolver::class)->webhookBaseUrl((int) $organizationId);

        $relativeUrl = route('voice.ring-group-callback', [
            'ring_group_id' => $ringGroup->id,
            'attempt_number' => $nextAttempt,
            'rr_start' => $request->input('rr_start'),
            // The member this <Dial> rings: the callback credits it when the dial was answered.
            'dialed_extension' => $member->extension_number,
            // Pass necessary context
            'session_data' => json_encode(['ring_group_id' => $ringGroup->id, 'attempt_number' => $nextAttempt]),
        ], false); // Get relative URL
        $callbackUrl = $baseUrl.$relativeUrl;

        // Also need to construct SessionData xml element if strictly required,
        // but CxmlBuilder -> dial(...) takes 'action'.

        $recording = $this->resolveRecording($request);

        $builder = new CxmlBuilder;
        $builder->dial(
            $sipUri,
            $ringGroup->timeout ?? 20,
            $callbackUrl,
            record: $recording->record,
            recordingStatusCallback: $recording->recordingStatusCallback,
        );
        $builder->endCallAfterDial(true);

        return $builder->toResponse();
    }

    /**
     * Starting member offset for Round Robin: one shared counter advances per new call, and the
     * chosen offset travels in the callback URL (`rr_start`) so retries walk on from it.
     * Sequential groups always start at 0.
     */
    private function roundRobinStart(RingGroup $ringGroup, Request $request, int $attempt, int $memberCount): int
    {
        if ($ringGroup->strategy !== StrategyEnum::ROUND_ROBIN) {
            return 0;
        }

        if ($request->input('rr_start') === null) {
            $start = 0;
            if ($attempt === 0) {
                try {
                    $start = (app(AlbsDistributionService::class)->nextCounter("ringgroup:rr:{$ringGroup->id}") - 1) % $memberCount;
                } catch (\Throwable $e) {
                    Log::error('RingGroupRoutingStrategy: round robin counter unavailable, starting at first member', ['error' => $e->getMessage()]);
                }
            }
            // Pin it for the rest of this request (recursive attempts) and for the callback URLs.
            $request->merge(['rr_start' => $start]);
        }

        return (int) $request->input('rr_start');
    }

    /**
     * Handle a forward extension member in sequential ring group.
     *
     * For forward extensions, we need to route to the configured forward destination
     * rather than trying to dial the extension number itself.
     */
    private function handleMemberForwardExtension(RingGroup $ringGroup, Extension $member, Request $request, int $attempt): Response
    {
        $config = $member->configuration ?? [];
        $forwardTo = $this->forwardPolicy->dialTarget((string) ($config['forward_to'] ?? ''));

        Log::info('RingGroupRoutingStrategy: Handling forward extension member', [
            'ring_group_id' => $ringGroup->id,
            'member_extension_number' => $member->extension_number,
            'forward_to' => PhoneNumberMask::mask($forwardTo),
            'attempt' => $attempt,
        ]);

        if (! $forwardTo) {
            Log::warning('RingGroupRoutingStrategy: Forward extension has no forward destination configured', [
                'ring_group_id' => $ringGroup->id,
                'member_extension_number' => $member->extension_number,
            ]);

            // Try next member or fallback
            return $this->tryNextMemberOrFallback($ringGroup, $request, $attempt);
        }

        // A SIP address, or an outside number no whitelist rule matches, is never dialed: next member.
        if (! $this->forwardPolicy->allowsAtDial(
            (int) $ringGroup->organization_id,
            (string) $forwardTo,
            $this->forwardLogContext($ringGroup, $member),
        )) {
            return $this->tryNextMemberOrFallback($ringGroup, $request, $attempt);
        }

        // Generate callback URL for fallback/next attempt handling
        $nextAttempt = $attempt + 1;
        $callbackUrl = $this->getRingGroupCallbackUrl($ringGroup, $request, $nextAttempt);

        $recording = $this->resolveRecording($request);

        // Check if forwardTo is an E.164 phone number
        if ($this->forwardPolicy->isDialableE164((string) $forwardTo)) {
            // Dial the phone number directly with action callback
            $builder = new CxmlBuilder;
            $builder->dial(
                $forwardTo,
                $ringGroup->timeout ?? 20,
                $callbackUrl,
                record: $recording->record,
                recordingStatusCallback: $recording->recordingStatusCallback,
            );
            $builder->endCallAfterDial(true);

            return $builder->toResponse();
        }

        // Assume forwardTo is an internal extension number - route to it
        $targetExtension = Extension::where('organization_id', $ringGroup->organization_id)
            ->where('extension_number', $forwardTo)
            ->first();

        if (! $targetExtension) {
            Log::warning('RingGroupRoutingStrategy: Forward destination extension not found', [
                'ring_group_id' => $ringGroup->id,
                'member_extension_number' => $member->extension_number,
                'forward_to' => PhoneNumberMask::mask((string) $forwardTo),
            ]);

            return $this->tryNextMemberOrFallback($ringGroup, $request, $attempt);
        }

        if (! $targetExtension->isActive()) {
            Log::warning('RingGroupRoutingStrategy: Forward destination extension is inactive', [
                'ring_group_id' => $ringGroup->id,
                'member_extension_number' => $member->extension_number,
                'forward_to' => PhoneNumberMask::mask((string) $forwardTo),
            ]);

            return $this->tryNextMemberOrFallback($ringGroup, $request, $attempt);
        }

        // A group already on this hop path (self or mutual loop) skips the member instead of recursing.
        $hopped = $request->attributes->get(self::FORWARD_HOP_RING_GROUPS_ATTRIBUTE, []);
        if (in_array($ringGroup->id, $hopped, true)) {
            Log::warning('RingGroupRoutingStrategy: Forward member hop skipped, ring group already on the hop path', [
                'ring_group_id' => $ringGroup->id,
                'member_extension_number' => $member->extension_number,
            ]);

            return $this->tryNextMemberOrFallback($ringGroup, $request, $attempt);
        }
        $request->attributes->set(self::FORWARD_HOP_RING_GROUPS_ATTRIBUTE, [...$hopped, $ringGroup->id]);

        if ($this->switchCapReached($targetExtension, $ringGroup, $request)) {
            return $this->handleFallbackHangup($ringGroup);
        }

        return app(VoiceRoutingManager::class)->executeForExtension($targetExtension, $request);
    }

    /** A hand-over to a ring group or call queue extension counts as one switch of the call; other extension types do not. */
    private function switchCapReached(Extension $target, RingGroup $from, Request $request): bool
    {
        return in_array($target->type, [ExtensionType::RING_GROUP, ExtensionType::QUEUE], true)
            && ! app(RingGroupSwitchCap::class)->allows($from->organization_id, $request);
    }

    /** @return array<string, mixed> */
    private function forwardLogContext(RingGroup $ringGroup, Extension $member): array
    {
        return [
            'source' => 'ring_group_member',
            'ring_group_id' => $ringGroup->id,
            'member_extension_number' => $member->extension_number,
        ];
    }

    /**
     * Try the next member in sequential routing or fallback if no more members.
     */
    private function tryNextMemberOrFallback(RingGroup $ringGroup, Request $request, int $attempt): Response
    {
        // handleSequential falls back itself once members * ring_turns attempts are used up.
        return $this->handleSequential($ringGroup, $request, $attempt + 1);
    }

    public function handleFallback(RingGroup $ringGroup, Request $request): Response
    {
        // A group reached again by its own fallbacks within one webhook ends in a hangup, not another round.
        $visited = $request->attributes->get(self::VISITED_RING_GROUPS_ATTRIBUTE, []);
        if (in_array($ringGroup->id, $visited, true)) {
            return $this->handleFallbackHangup($ringGroup);
        }
        $request->attributes->set(self::VISITED_RING_GROUPS_ATTRIBUTE, [...$visited, $ringGroup->id]);

        $fallbackAction = $ringGroup->fallback_action;

        Log::info('RingGroupRoutingStrategy: Executing fallback action', [
            'ring_group_id' => $ringGroup->id,
            'ring_group_name' => $ringGroup->name,
            'fallback_action' => $fallbackAction->value,
        ]);

        return match ($fallbackAction) {
            RingGroupFallbackAction::EXTENSION => $this->handleFallbackExtension($ringGroup, $request),
            RingGroupFallbackAction::RING_GROUP => $this->handleFallbackRingGroup($ringGroup, $request),
            RingGroupFallbackAction::IVR_MENU => $this->handleFallbackIvrMenu($ringGroup, $request),
            RingGroupFallbackAction::AI_ASSISTANT => $this->handleFallbackAiAssistant($ringGroup, $request),
            RingGroupFallbackAction::AI_LOAD_BALANCER => $this->handleFallbackAiLoadBalancer($ringGroup, $request),
            RingGroupFallbackAction::CALL_QUEUE => $this->handleFallbackCallQueue($ringGroup, $request),
            RingGroupFallbackAction::HANGUP => $this->handleFallbackHangup($ringGroup),
            RingGroupFallbackAction::UNAVAILABLE => response(CxmlBuilder::destinationUnavailable(), 200, ['Content-Type' => 'application/xml']),
            default => $this->handleFallbackHangup($ringGroup), // Default to hangup for unknown actions
        };
    }

    private function handleFallbackExtension(RingGroup $ringGroup, Request $request): Response
    {
        $fallbackExtensionId = $ringGroup->fallback_extension_id;

        Log::info('RingGroupRoutingStrategy: Attempting fallback to extension', [
            'ring_group_id' => $ringGroup->id,
            'ring_group_name' => $ringGroup->name,
            'fallback_extension_id' => $fallbackExtensionId,
        ]);

        if (! $fallbackExtensionId) {
            Log::warning('RingGroupRoutingStrategy: No fallback extension configured, using hangup', [
                'ring_group_id' => $ringGroup->id,
                'ring_group_name' => $ringGroup->name,
            ]);

            return $this->handleFallbackHangup($ringGroup);
        }

        // Instead of manual lookup and CXML generation, use the same routing logic as normal extensions
        // This ensures consistency and uses all the proper validation and routing strategies
        $fallbackExtension = Extension::withoutGlobalScope(OrganizationScope::class)
            ->where('id', $fallbackExtensionId)
            ->where('organization_id', $ringGroup->organization_id)
            ->first();

        if (! $fallbackExtension) {
            Log::warning('RingGroupRoutingStrategy: Fallback extension not found', [
                'ring_group_id' => $ringGroup->id,
                'ring_group_name' => $ringGroup->name,
                'fallback_extension_id' => $fallbackExtensionId,
            ]);

            return $this->handleFallbackHangup($ringGroup);
        }

        if (! $fallbackExtension->isActive()) {
            Log::warning('RingGroupRoutingStrategy: Fallback extension is not active', [
                'ring_group_id' => $ringGroup->id,
                'ring_group_name' => $ringGroup->name,
                'fallback_extension_id' => $fallbackExtensionId,
                'extension_number' => $fallbackExtension->extension_number,
                'extension_status' => $fallbackExtension->status->value,
            ]);

            return $this->handleFallbackHangup($ringGroup);
        }

        Log::info('RingGroupRoutingStrategy: Routing to fallback extension using standard routing logic', [
            'ring_group_id' => $ringGroup->id,
            'ring_group_name' => $ringGroup->name,
            'fallback_extension_number' => $fallbackExtension->extension_number,
            'extension_type' => $fallbackExtension->type->value,
        ]);

        if ($this->switchCapReached($fallbackExtension, $ringGroup, $request)) {
            return $this->handleFallbackHangup($ringGroup);
        }

        // Resolves the extension's own destination, so ring group, IVR, queue and conference extensions work too.
        return app(VoiceRoutingManager::class)->executeForExtension($fallbackExtension, $request);
    }

    private function handleFallbackRingGroup(RingGroup $ringGroup, Request $request): Response
    {
        $fallbackRingGroupId = $ringGroup->fallback_ring_group_id;

        if (! $fallbackRingGroupId) {
            return $this->handleFallbackHangup($ringGroup);
        }

        $fallbackRingGroup = RingGroup::withoutGlobalScope(OrganizationScope::class)
            ->where('id', $fallbackRingGroupId)
            ->where('organization_id', $ringGroup->organization_id)
            ->first();

        if (! $fallbackRingGroup || ! $fallbackRingGroup->isActive()) {
            return $this->handleFallbackHangup($ringGroup);
        }

        if (! app(RingGroupSwitchCap::class)->allows($ringGroup->organization_id, $request)) {
            return $this->handleFallbackHangup($ringGroup);
        }

        // Use the same routing logic as normal ring group dialing
        $destination = ['ring_group' => $fallbackRingGroup];

        // Get the VoiceRoutingManager instance and delegate to it
        $voiceRoutingManager = app(VoiceRoutingManager::class);

        return $voiceRoutingManager->executeStrategy(ExtensionType::RING_GROUP, $request, new DidNumber, $destination);
    }

    private function handleFallbackIvrMenu(RingGroup $ringGroup, Request $request): Response
    {
        $fallbackIvrMenuId = $ringGroup->fallback_ivr_menu_id;

        if (! $fallbackIvrMenuId) {
            return $this->handleFallbackHangup($ringGroup);
        }

        $fallbackIvrMenu = IvrMenu::withoutGlobalScope(OrganizationScope::class)
            ->where('id', $fallbackIvrMenuId)
            ->where('organization_id', $ringGroup->organization_id)
            ->first();

        if (! $fallbackIvrMenu || ! $fallbackIvrMenu->isActive()) {
            return $this->handleFallbackHangup($ringGroup);
        }

        // Use the same routing logic as normal IVR menu dialing
        $destination = ['ivr_menu' => $fallbackIvrMenu];

        // Get the VoiceRoutingManager instance and delegate to it
        $voiceRoutingManager = app(VoiceRoutingManager::class);

        return $voiceRoutingManager->executeStrategy(ExtensionType::IVR, $request, new DidNumber, $destination);
    }

    private function handleFallbackAiAssistant(RingGroup $ringGroup, Request $request): Response
    {
        $fallbackAiAssistant = $ringGroup->fallback_ai_assistant_id
            ? AiAssistant::withoutGlobalScope(OrganizationScope::class)
                ->where('id', $ringGroup->fallback_ai_assistant_id)
                ->where('organization_id', $ringGroup->organization_id)
                ->first()
            : null;

        if (! $fallbackAiAssistant) {
            return $this->handleFallbackHangup($ringGroup);
        }

        // Same routing as any other path to an assistant: an inactive one ends the call with the unavailable message.
        return app(VoiceRoutingManager::class)->executeStrategy(ExtensionType::AI_ASSISTANT, $request, new DidNumber, ['ai_assistant' => $fallbackAiAssistant]);
    }

    private function handleFallbackAiLoadBalancer(RingGroup $ringGroup, Request $request): Response
    {
        $fallbackAiLoadBalancerId = $ringGroup->fallback_ai_load_balancer_id;

        if (! $fallbackAiLoadBalancerId) {
            return $this->handleFallbackHangup($ringGroup);
        }

        $aiLoadBalancer = AiAssistantLoadBalancer::withoutGlobalScope(OrganizationScope::class)
            ->where('id', $fallbackAiLoadBalancerId)
            ->where('organization_id', $ringGroup->organization_id)
            ->where('status', 'active')
            ->first();

        if (! $aiLoadBalancer) {
            return $this->handleFallbackHangup($ringGroup);
        }

        // Use the same routing logic as normal ALBS routing
        $destination = ['ai_load_balancer' => $aiLoadBalancer];

        // Get the VoiceRoutingManager instance and delegate to it
        $voiceRoutingManager = app(VoiceRoutingManager::class);

        return $voiceRoutingManager->executeStrategy(ExtensionType::AI_LOAD_BALANCER, $request, new DidNumber, $destination);
    }

    private function handleFallbackCallQueue(RingGroup $ringGroup, Request $request): Response
    {
        $fallbackCallQueueId = $ringGroup->fallback_call_queue_id;

        if (! $fallbackCallQueueId) {
            return $this->handleFallbackHangup($ringGroup);
        }

        $callQueue = CallQueue::withoutGlobalScope(OrganizationScope::class)
            ->where('id', $fallbackCallQueueId)
            ->where('organization_id', $ringGroup->organization_id)
            ->first();

        if (! $callQueue || ! $callQueue->isActive()) {
            return $this->handleFallbackHangup($ringGroup);
        }

        if (! app(RingGroupSwitchCap::class)->allows($ringGroup->organization_id, $request)) {
            return $this->handleFallbackHangup($ringGroup);
        }

        // Use the same routing logic as normal queue dialing
        $voiceRoutingManager = app(VoiceRoutingManager::class);

        return $voiceRoutingManager->executeStrategy(ExtensionType::QUEUE, $request, new DidNumber, ['call_queue' => $callQueue]);
    }

    private function handleFallbackHangup(RingGroup $ringGroup): Response
    {
        // Default fallback: hangup with message
        return response(
            CxmlBuilder::unavailable('No agents available. Goodbye.'),
            200,
            ['Content-Type' => 'application/xml']
        );
    }
}
