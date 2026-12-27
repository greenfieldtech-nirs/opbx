<?php

declare(strict_types=1);

namespace App\Services\VoiceRouting;

use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\SessionUpdate;
use App\Scopes\OrganizationScope;
use App\Services\CallOrigination\OriginationCategoryResolver;
use App\Services\CallQueue\QueueCallLifecycleService;
use App\Services\CloudonixClient\CloudonixCallsClient;
use App\Services\CloudonixSettingsResolver;
use App\Services\CxmlBuilder\CxmlBuilder;
use App\Support\PhoneNumberMask;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

/**
 * Attended transfer from the Web Phone: joins the caller and the consulted target in a two-party
 * Cloudonix room and ends the user's legs.
 *
 * The consult call is forked first and the target polls until the caller arrives; the caller is then
 * moved as a blind transfer would move it. The first outcome wins (SET NX): joined, failed or
 * abandoned. A caller arriving after the target left is sent to it as a blind transfer.
 *
 * Redis: xfer:{id} (live), xfer:{id}:end (outcome), xfer:{id}:seen (target's last poll).
 */
final class AttendedTransferService
{
    // The target polls about once a second.
    public const CONSULT_CHECKS = 15;

    // A target silent for this long has hung up.
    private const TARGET_SILENT_SECONDS = 4;

    private const TTL_SECONDS = 600;

    private const SIGNATURE_VALID_SECONDS = 120;

    // Wait for the target's first poll after its fork.
    private const TARGET_WAIT_SECONDS = 5.0;

    public function __construct(
        private readonly CallTransferService $transfers,
        private readonly QueueCallLifecycleService $queueLifecycle,
        private readonly OriginationCategoryResolver $originations,
        private readonly float $targetWaitSeconds = self::TARGET_WAIT_SECONDS,
    ) {}

    /**
     * @return array{transferred: bool, message: string}
     */
    public function complete(Extension $from, SessionUpdate $caller, string $callerCallId, SessionUpdate $consult): array
    {
        $organizationId = (int) $caller->organization_id;

        try {
            $client = new CloudonixCallsClient(CloudonixSettings::forOrganization($organizationId));
        } catch (\RuntimeException $e) {
            Log::warning('AttendedTransferService: Cloudonix not configured', ['organization_id' => $organizationId]);

            return ['transferred' => false, 'message' => 'The transfer failed. Both calls are still connected.'];
        }

        $id = bin2hex(random_bytes(8));
        $target = $this->target($organizationId, $consult);
        $move = $this->transfers->moveFor($caller, $callerCallId, $from);
        Redis::setex($this->key($id), self::TTL_SECONDS, 'live');

        $consultUrl = $this->signedUrl('voice.attended-transfer-consult', [
            'organization_id' => $organizationId,
            'transfer' => $id,
            'party' => 'consult',
            'check' => 1,
        ]);

        try {
            // `caller` is the Web Phone's leg, `callee` the target.
            $targetMoved = $client->forkCall((string) $consult->session_token, ['cxml' => CxmlBuilder::simpleHangup()], ['url' => $consultUrl, 'method' => 'POST']);
        } catch (\Throwable $e) {
            Log::warning('AttendedTransferService: Cloudonix REST call failed', ['step' => 'target', 'error' => $e->getMessage()]);
            $targetMoved = false;
        }

        if (! $targetMoved) {
            Redis::del($this->key($id));
            $this->log($id, $from, $caller, $consult, $move, $target, ['target_moved' => false]);

            return ['transferred' => false, 'message' => 'The transfer failed. Both calls are still connected.'];
        }

        if (! $this->targetWaiting($id)) {
            // The target is not waiting: the caller stays with the user.
            $this->settle($id, 'failed');
            $this->log($id, $from, $caller, $consult, $move, $target, ['target_moved' => true, 'target_waiting' => false]);

            return ['transferred' => false, 'message' => "The transfer failed. {$target} was disconnected; the caller is still on the line."];
        }

        $callerUrl = $this->signedUrl('voice.attended-transfer-caller', [
            'organization_id' => $organizationId,
            'transfer' => $id,
            'party' => 'caller',
            'from' => (string) $from->extension_number,
            'to' => $target,
            'category' => $this->recordingCategory($caller, $move),
        ]);
        $callerMoved = $this->transfers->move($client, $caller, $move, $callerUrl);

        if (! $callerMoved) {
            // The target's next poll hangs up.
            $this->settle($id, 'failed');
        }

        $this->log($id, $from, $caller, $consult, $move, $target, ['target_moved' => true, 'target_waiting' => true, 'caller_moved' => $callerMoved]);

        if (! $callerMoved) {
            return ['transferred' => false, 'message' => "The transfer failed. {$target} was disconnected; the caller is still on the line."];
        }

        if ($from->user_id !== null) {
            $this->queueLifecycle->finalizeTransferred($organizationId, $move['caller_token'] ?? (string) $caller->session_token, (int) $from->user_id, $target);
        }

        return ['transferred' => true, 'message' => ''];
    }

    /**
     * Whether the caller may join the room (false once the transfer ended or the target left).
     */
    public function callerArrived(string $id): bool
    {
        $seen = Redis::get($this->seenKey($id));

        if ($seen !== null && now()->getTimestamp() - (int) $seen > self::TARGET_SILENT_SECONDS) {
            $this->settle($id, 'abandoned');
        }

        return $this->settle($id, 'joined') || Redis::get($this->endKey($id)) === 'joined';
    }

    /**
     * The target's poll: 'join', 'wait' or 'end'.
     */
    public function consultStatus(string $id, int $check): string
    {
        Redis::setex($this->seenKey($id), self::TTL_SECONDS, (string) now()->getTimestamp());
        $end = Redis::get($this->endKey($id));

        if ($end === 'joined') {
            return 'join';
        }

        if ($end !== null || ! Redis::exists($this->key($id))) {
            return 'end';
        }

        if ($check < self::CONSULT_CHECKS) {
            return 'wait';
        }

        // Out of time, unless the caller has just arrived.
        return $this->settle($id, 'abandoned') ? 'end' : $this->consultStatus($id, $check);
    }

    /**
     * 16 characters, Cloudonix's conference name limit.
     */
    public function roomName(string $id): string
    {
        return 'x'.substr(hash('sha256', 'xfer:'.$id), 0, 15);
    }

    /**
     * @param  array<string, mixed>  $context  verified consult URL context
     */
    public function nextConsultUrl(array $context): string
    {
        return $this->signedUrl('voice.attended-transfer-consult', [
            'organization_id' => (int) $context['organization_id'],
            'transfer' => (string) $context['transfer'],
            'party' => 'consult',
            'check' => (int) ($context['check'] ?? 1) + 1,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function verifiedContext(string $encoded, string $signature): ?array
    {
        $payload = base64_decode($encoded, true);

        if (! is_string($payload) || ! hash_equals($this->signature($payload), $signature)) {
            return null;
        }

        $context = json_decode($payload, true);

        return is_array($context) && ($context['exp'] ?? 0) >= now()->getTimestamp() ? $context : null;
    }

    /**
     * The extension number, or the number as the consult call dialled it.
     */
    private function target(int $organizationId, SessionUpdate $consult): string
    {
        $destination = (string) $consult->destination;
        $number = ltrim($destination, '+');

        return $this->isExtension($organizationId, $number) ? $number : $destination;
    }

    /**
     * Recording category of the room, as for the caller's call: an API-originated call keeps its
     * origination category (D-3). The call's session is the caller's in a conference, else the user's own.
     *
     * @param  array{mode: string, caller_token: string|null}  $move
     */
    private function recordingCategory(SessionUpdate $caller, array $move): string
    {
        $originated = $this->originations->forSession((int) $caller->organization_id, $move['caller_token'] ?? (string) $caller->session_token);

        return $originated ?? match ($move['mode']) {
            'fork-application' => 'outbound',
            'conference' => 'inbound',
            'fork' => $this->isExtension((int) $caller->organization_id, ltrim((string) $caller->destination, '+')) ? 'internal' : 'outbound',
            default => SessionUpdate::withoutGlobalScope(OrganizationScope::class)
                ->where('organization_id', $caller->organization_id)
                ->where('session_token', $caller->session_token)
                ->where('direction', 'incoming')
                ->exists() ? 'inbound' : 'internal',
        };
    }

    private function isExtension(int $organizationId, string $number): bool
    {
        return $number !== '' && OrganizationScope::bypass(fn () => Extension::where('organization_id', $organizationId)
            ->where('extension_number', $number)
            ->exists());
    }

    /**
     * Whether the target has fetched its consult URL.
     */
    private function targetWaiting(string $id): bool
    {
        $deadline = microtime(true) + $this->targetWaitSeconds;

        do {
            if (Redis::exists($this->seenKey($id))) {
                return true;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);

        return false;
    }

    private function settle(string $id, string $outcome): bool
    {
        return (bool) Redis::set($this->endKey($id), $outcome, 'EX', self::TTL_SECONDS, 'NX');
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function signedUrl(string $routeName, array $context): string
    {
        $payload = json_encode($context + ['exp' => now()->addSeconds(self::SIGNATURE_VALID_SECONDS)->getTimestamp()]);

        return app(CloudonixSettingsResolver::class)->webhookBaseUrl((int) $context['organization_id'])
            .route($routeName, ['sd' => base64_encode($payload), 'sig' => $this->signature($payload)], false);
    }

    private function signature(string $payload): string
    {
        return hash_hmac('sha256', 'attended-transfer:'.$payload, (string) config('app.key'));
    }

    private function key(string $id): string
    {
        return 'xfer:'.$id;
    }

    private function endKey(string $id): string
    {
        return 'xfer:'.$id.':end';
    }

    private function seenKey(string $id): string
    {
        return 'xfer:'.$id.':seen';
    }

    /**
     * @param  array{mode: string, caller_token: string|null}  $move
     * @param  array<string, bool>  $outcome
     */
    private function log(string $id, Extension $from, SessionUpdate $caller, SessionUpdate $consult, array $move, string $target, array $outcome): void
    {
        Log::info('AttendedTransferService: Attended transfer', [
            'organization_id' => (int) $caller->organization_id,
            'transfer' => $id,
            'session_token' => (string) $caller->session_token,
            'caller_token' => $move['caller_token'],
            'consult_token' => (string) $consult->session_token,
            'mode' => $move['mode'],
            'from_extension' => $from->extension_number,
            'target' => PhoneNumberMask::mask($target),
        ] + $outcome + ['caller_moved' => false]);
    }
}
