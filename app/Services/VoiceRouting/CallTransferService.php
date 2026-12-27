<?php

declare(strict_types=1);

namespace App\Services\VoiceRouting;

use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\SessionUpdate;
use App\Scopes\OrganizationScope;
use App\Services\CallQueue\QueueCallLifecycleService;
use App\Services\CallRecording\CallRecordingDecisionService;
use App\Services\CloudonixClient\CloudonixCallsClient;
use App\Services\CloudonixSettingsResolver;
use App\Services\ConferenceLegLinks;
use App\Services\CxmlBuilder\CxmlBuilder;
use App\Support\PhoneNumberMask;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;

/**
 * Blind transfer of a Web Phone call to an extension or an external number.
 *
 * The Web Phone identifies its call by its SIP Call-ID, which Cloudonix lists in the session's
 * call_ids (the caller's leg first). The party that stays on the line is sent to a signed CXML URL
 * that routes the destination exactly as if the transferring extension had dialled it, so extension
 * routing (voicemail, forwarding) and the outbound whitelist and caller ID rules all apply.
 *
 * - Conference-bridged call (simultaneous ring group, queue conference): the caller's own session
 *   is switched out of the room.
 * - The Web Phone placed the call, or an application call (click-to-call) dialled the Web Phone and
 *   then the other party: the voice application runs on the Web Phone's leg, so the session is
 *   forked; the Web Phone's leg hangs up and the dialled party goes to the destination.
 * - The Web Phone was dialled inside the caller's session: that session is switched.
 *
 * A destination that is a single dial and is not answered comes back to the transferring extension
 * once (withReturnOnNoAnswer, dialResult).
 *
 * The Web Phone hangs up its own leg once the transfer succeeds. An attended transfer
 * (AttendedTransferService) moves the same party the same way, to a room instead.
 */
final class CallTransferService
{
    private const SIGNATURE_VALID_SECONDS = 120;

    // A dial result arrives only when the dial ends, which after an answered call can be hours later.
    private const RESULT_SIGNATURE_VALID_SECONDS = self::LIVE_WINDOW_HOURS * 3600;

    private const RETURN_RING_SECONDS = 30;

    // Signing purposes: a signature for one route is never accepted by the other.
    private const TRANSFER_PURPOSE = 'transfer';

    private const RESULT_PURPOSE = 'transfer-result';

    // A session row older than this is not a call the Web Phone can still be on.
    private const LIVE_WINDOW_HOURS = 4;

    public function __construct(
        private readonly ConferenceLegLinks $legLinks,
        private readonly QueueCallLifecycleService $queueLifecycle,
    ) {}

    /**
     * The session update proving that the extension's own leg is this SIP Call-ID; null otherwise.
     * Every organization member can read live calls' call_ids, so the Call-ID alone does not prove
     * the call is the user's. Accepted proof, strongest first:
     *
     * - the session carries the extension's own Cloudonix subscriber (a caller ID can be spoofed by
     *   an outside caller, the subscriber cannot) and the Call-ID is either its first leg (the
     *   extension placed the call) or its newest leg (Cloudonix dialled the extension, e.g. a DID
     *   routed to it: the session's subscriber follows the last subscriber dialled, so a ring
     *   group member rung earlier cannot claim it);
     * - the extension was dialled: a leg carrying the Call-ID has the extension as its destination.
     */
    public function findSession(Extension $extension, string $callId): ?SessionUpdate
    {
        $rows = SessionUpdate::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $extension->organization_id)
            ->whereJsonContains('call_ids', $callId)
            ->whereNotNull('session_token')
            ->where('created_at', '>=', now()->subHours(self::LIVE_WINDOW_HOURS))
            ->latest('id')
            ->limit(100)
            ->get();

        $subscriberId = (string) $extension->cloudonix_subscriber_id;

        // Each row is a snapshot: test the subscriber against each session's current (newest) row
        // only, or an older snapshot from when this extension was the last one dialled would
        // still match after Cloudonix rang, and connected, someone else.
        $current = $rows->isEmpty() ? collect() : SessionUpdate::withoutGlobalScope(OrganizationScope::class)
            ->whereIn('id', fn ($query) => $query->selectRaw('max(id)')
                ->from('session_updates')
                ->where('organization_id', $extension->organization_id)
                ->whereIn('session_token', $rows->pluck('session_token')->unique())
                // The synthetic CDR row written after hangup is not a session snapshot.
                ->where(fn ($q) => $q->whereNull('action')->orWhere('action', '!=', 'cdr_final_status'))
                ->groupBy('session_token'))
            ->latest('id')
            ->get();

        return $current->first(fn (SessionUpdate $row) => $subscriberId !== ''
                && (string) $row->subscriber_id === $subscriberId
                && in_array($callId, [Arr::first($row->call_ids ?? []), Arr::last($row->call_ids ?? [])], true))
            ?? $rows->first(fn (SessionUpdate $row) => ltrim((string) $row->destination, '+') === (string) $extension->extension_number);
    }

    /**
     * Whether the proven row says the Web Phone placed the call (its Call-ID is the caller leg).
     */
    public function placedByWebPhone(SessionUpdate $session, string $callId, Extension $from): bool
    {
        return (string) $from->cloudonix_subscriber_id !== ''
            && ($session->call_ids[0] ?? null) === $callId
            && (string) $session->subscriber_id === (string) $from->cloudonix_subscriber_id;
    }

    /**
     * Whether an application call (click-to-call) dialled the Web Phone: the session started as an
     * application call and its destination is the extension. The voice application runs on the Web
     * Phone's leg and dialled the other party from it, so a switch would move the Web Phone itself.
     * A leg must follow the Web Phone's: without one (e.g. a queue agent leg whose conference link
     * is gone) a fork would hang up the Web Phone and send no one on.
     */
    private function calledByApplication(SessionUpdate $session, string $callId, Extension $from): bool
    {
        return ltrim((string) $session->destination, '+') === (string) $from->extension_number
            && Arr::last($session->call_ids ?? []) !== $callId
            && SessionUpdate::withoutGlobalScope(OrganizationScope::class)
                ->where('organization_id', $session->organization_id)
                ->where('session_token', $session->session_token)
                ->where('direction', 'application')
                ->exists();
    }

    /**
     * How the party that stays on the line is moved off the Web Phone's call (see the class comment).
     *
     * @return array{mode: 'conference'|'fork'|'fork-application'|'switch', caller_token: string|null}
     */
    public function moveFor(SessionUpdate $session, string $callId, Extension $from): array
    {
        $token = (string) $session->session_token;
        $callerToken = $this->legLinks->callersOf([$token])[$token] ?? null;

        $mode = match (true) {
            $callerToken !== null => 'conference',
            $this->placedByWebPhone($session, $callId, $from) => 'fork',
            $this->calledByApplication($session, $callId, $from) => 'fork-application',
            default => 'switch',
        };

        return ['mode' => $mode, 'caller_token' => $callerToken];
    }

    /**
     * Send the party that stays on the line to a signed CXML URL, as moveFor() decided; the Web
     * Phone's leg is hung up. False when Cloudonix refused or could not be reached.
     *
     * @param  array{mode: string, caller_token: string|null}  $move
     */
    public function move(CloudonixCallsClient $client, SessionUpdate $session, array $move, string $url): bool
    {
        $token = (string) $session->session_token;

        try {
            return match ($move['mode']) {
                'conference' => $client->switchVoiceApplication((string) $move['caller_token'], $url),
                // `caller` runs on the Web Phone's leg (where the voice application runs), `callee` on the dialled party.
                'fork', 'fork-application' => $client->forkCall($token, ['cxml' => CxmlBuilder::simpleHangup()], ['url' => $url, 'method' => 'POST']),
                'switch' => $client->switchVoiceApplication($token, $url),
            };
        } catch (\Throwable $e) {
            Log::warning('CallTransferService: Cloudonix REST call failed', ['mode' => $move['mode'], 'error' => $e->getMessage()]);

            return false;
        }
    }

    public function blindTransfer(SessionUpdate $session, string $callId, Extension $from, string $destination): bool
    {
        $organizationId = (int) $session->organization_id;
        $token = (string) $session->session_token;

        try {
            $client = new CloudonixCallsClient(CloudonixSettings::forOrganization($organizationId));
        } catch (\RuntimeException $e) {
            Log::warning('CallTransferService: Cloudonix not configured', ['organization_id' => $organizationId]);

            return false;
        }

        $url = $this->transferUrl($organizationId, (string) $from->extension_number, $destination);
        $move = $this->moveFor($session, $callId, $from);
        $callerToken = $move['caller_token'];
        $mode = $move['mode'];
        $transferred = $this->move($client, $session, $move, $url);

        Log::info('CallTransferService: Blind transfer', [
            'organization_id' => $organizationId,
            'session_token' => $token,
            'caller_token' => $callerToken,
            'mode' => $mode,
            'from_extension' => $from->extension_number,
            'destination' => PhoneNumberMask::mask($destination),
            'transferred' => $transferred,
        ]);

        if ($transferred && $from->user_id !== null) {
            $this->queueLifecycle->finalizeTransferred($organizationId, $callerToken ?? $token, (int) $from->user_id, $destination);
        }

        return $transferred;
    }

    /**
     * Make an unanswered transfer come back: a Dial of one target that has no action of its own gets a
     * signed one. Ring groups, queues, menus and the like answer for themselves and are left as they are.
     */
    public function withReturnOnNoAnswer(string $cxml, int $organizationId, string $from): string
    {
        $document = new DOMDocument;
        $document->preserveWhiteSpace = false;
        $document->formatOutput = true;
        $document->loadXML($cxml);

        $dials = (new DOMXPath($document))->query('/Response/Dial[not(@action)][count(Number|Sip|Service) = 1]');

        if ($dials->length !== 1) {
            return $cxml;
        }

        /** @var DOMElement $dial */
        $dial = $dials->item(0);
        $dial->setAttribute('action', $this->resultUrl($organizationId, $from, false));

        // As CxmlBuilder::endCallAfterDial(true): the pause lets the action win over the Hangup.
        $pause = $document->createElement('Pause');
        $pause->setAttribute('length', '3');
        $dial->parentNode->insertBefore($pause, $dial->nextSibling);

        return $document->saveXML();
    }

    /**
     * Whether a finished Dial was answered. Media proves a bridge; the status alone can read "completed"
     * for a dial nobody took.
     */
    public static function isAnswered(string $status, ?int $mediaSeconds): bool
    {
        return $mediaSeconds !== null ? $mediaSeconds > 0 : in_array($status, ['answered', 'completed', 'in-progress'], true);
    }

    /**
     * What follows a transfer's Dial: hang up after an answered call, otherwise ring the transferring
     * extension once; when that is not answered either, say so and hang up.
     *
     * @param  array{organization_id: int, from: string, returned: bool}  $context
     */
    public function dialResult(array $context, string $status, ?int $mediaSeconds): string
    {
        if (self::isAnswered($status, $mediaSeconds)) {
            return CxmlBuilder::simpleHangup();
        }

        $organizationId = (int) $context['organization_id'];
        $extension = $context['returned'] ? null : Extension::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $organizationId)
            ->where('extension_number', $context['from'])
            ->first();

        if (! $extension?->isActive()) {
            return CxmlBuilder::unavailable('Sorry, no one is available to take your call.');
        }

        $number = (string) $extension->extension_number;
        $recording = app(CallRecordingDecisionService::class)->resolve($organizationId, 'internal');

        return (new CxmlBuilder)
            ->say('There was no answer. Returning your call.')
            ->dial(
                $number,
                self::RETURN_RING_SECONDS,
                $this->resultUrl($organizationId, $number, true),
                record: $recording->record,
                recordingStatusCallback: $recording->recordingStatusCallback,
            )
            ->endCallAfterDial(true)
            ->build();
    }

    /**
     * Decode and verify a transfer URL's payload; null when invalid or expired.
     *
     * @return array{organization_id: int, from: string, to: string, exp: int}|null
     */
    public function verifiedContext(string $encoded, string $signature): ?array
    {
        return $this->verified(self::TRANSFER_PURPOSE, $encoded, $signature);
    }

    /**
     * As verifiedContext, for the dial result URL.
     *
     * @return array{organization_id: int, from: string, returned: bool, exp: int}|null
     */
    public function verifiedResultContext(string $encoded, string $signature): ?array
    {
        return $this->verified(self::RESULT_PURPOSE, $encoded, $signature);
    }

    /**
     * The transfer route: dials $to as if extension $from had dialled it.
     */
    public function transferUrl(int $organizationId, string $from, string $to): string
    {
        return $this->signedUrl('voice.transfer', self::TRANSFER_PURPOSE, self::SIGNATURE_VALID_SECONDS, [
            'organization_id' => $organizationId,
            'from' => $from,
            'to' => $to,
        ]);
    }

    private function resultUrl(int $organizationId, string $from, bool $returned): string
    {
        return $this->signedUrl('voice.transfer-result', self::RESULT_PURPOSE, self::RESULT_SIGNATURE_VALID_SECONDS, [
            'organization_id' => $organizationId,
            'from' => $from,
            'returned' => $returned,
        ]);
    }

    /**
     * HMAC-signed and self-validating: application-switched, forked and dial action fetches may not
     * carry the voice Bearer auth.
     *
     * @param  array{organization_id: int}&array<string, mixed>  $context
     */
    private function signedUrl(string $route, string $purpose, int $validSeconds, array $context): string
    {
        $payload = json_encode($context + ['exp' => now()->addSeconds($validSeconds)->getTimestamp()]);

        return app(CloudonixSettingsResolver::class)->webhookBaseUrl($context['organization_id'])
            .route($route, ['sd' => base64_encode($payload), 'sig' => $this->signature($purpose, $payload)], false);
    }

    private function verified(string $purpose, string $encoded, string $signature): ?array
    {
        $payload = base64_decode($encoded, true);

        if (! is_string($payload) || ! hash_equals($this->signature($purpose, $payload), $signature)) {
            return null;
        }

        $context = json_decode($payload, true);

        return is_array($context) && ($context['exp'] ?? 0) >= now()->getTimestamp() ? $context : null;
    }

    private function signature(string $purpose, string $payload): string
    {
        return hash_hmac('sha256', $purpose.':'.$payload, (string) config('app.key'));
    }
}
