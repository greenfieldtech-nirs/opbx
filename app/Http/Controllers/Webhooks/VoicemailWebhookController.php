<?php

declare(strict_types=1);

namespace App\Http\Controllers\Webhooks;

use App\Enums\ExtensionType;
use App\Enums\VoicemailStatus;
use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyCloudonixSignature;
use App\Http\Requests\Voice\NormalizesHiddenCaller;
use App\Jobs\DownloadVoicemailJob;
use App\Models\CloudonixSettings;
use App\Models\Extension;
use App\Models\VoicemailMessage;
use App\Scopes\OrganizationScope;
use App\Services\CxmlBuilder\CxmlBuilder;
use App\Services\Voicemail\VoicemailCallbackUrl;
use App\Services\VoiceRouting\CallTransferService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use RuntimeException;

/**
 * Voicemail callbacks (ADR-0006). Authenticated by a signed URL: `sd` and `sig` are read
 * from the query only, and no id is read from the body.
 */
final class VoicemailWebhookController extends Controller
{
    // Only for the caller number rule; prepareForValidation() is a FormRequest hook and never runs here.
    use NormalizesHiddenCaller;

    private const GREETING = 'The person you called is not available. Please leave a message after the beep.';

    /** The width of voicemail_messages.session_token. */
    private const MAX_SESSION_TOKEN_LENGTH = 191;

    /** What voicemail_messages.source_url (TEXT) holds. */
    private const MAX_ADDRESS_BYTES = 65535;

    public function __construct(private readonly VoicemailCallbackUrl $urls) {}

    /**
     * The action of the extension's Dial: a missed call gets the greeting and the beep.
     */
    public function dialResult(Request $request): Response
    {
        $context = $this->urls->verify(VoicemailCallbackUrl::PURPOSE_DIAL_RESULT, $request->query('sd'), $request->query('sig'));

        if ($context === null) {
            Log::warning('VoicemailWebhookController: invalid or expired dial result signature');

            return $this->hangup();
        }

        $mediaSeconds = $request->input('DialMediaDuration');

        if (CallTransferService::isAnswered(
            (string) ($request->input('DialCallStatus') ?? $request->input('CallStatus')),
            $mediaSeconds === null ? null : (int) $mediaSeconds,
        )) {
            return $this->hangup();
        }

        $token = $context['session_token'] ?: ($request->input('Session') ?: $request->input('CallSid'));

        if (! is_string($token) || mb_strlen($token) > self::MAX_SESSION_TOKEN_LENGTH) {
            Log::warning('VoicemailWebhookController: no usable session token', ['organization_id' => $context['organization_id']]);

            return $this->hangup();
        }

        $message = $this->openMessage(
            $context['organization_id'],
            $context['extension_id'],
            $token,
            self::callerNumber($request->input('From')),
        );

        if ($message === null) {
            return $this->hangup();
        }

        return $this->cxml(
            (new CxmlBuilder)->say(self::GREETING)->record($this->urls->recorded($message))->hangup()->build()
        );
    }

    /**
     * The Record verb's action and status callback. Only the notice of a completed recording stores anything.
     */
    public function recorded(Request $request, VerifyCloudonixSignature $bearer): Response
    {
        $context = $this->urls->verify(VoicemailCallbackUrl::PURPOSE_RECORDED, $request->query('sd'), $request->query('sig'));

        if ($context === null) {
            Log::warning('VoicemailWebhookController: invalid or expired recorded signature');

            return $this->hangup();
        }

        // The key is compared only when one is sent; without it the signature stands alone (SR-34).
        if ($request->headers->has('Authorization')) {
            $settings = CloudonixSettings::forOrganization($context['organization_id']);

            if ($settings === null || ! $bearer->authenticateRequest($request, $settings)['success']) {
                Log::warning('VoicemailWebhookController: wrong key on a recorded notice', ['organization_id' => $context['organization_id']]);

                return $this->hangup()->setStatusCode(401);
            }
        }

        // The body only: Cloudonix repeats every field in the query, which is ignored.
        $notice = $request->isJson() ? $request->json()->all() : $request->request->all();
        $address = $notice['RecordingUrl'] ?? null;
        $seconds = $notice['RecordingDuration'] ?? null;

        if (($notice['RecordingStatus'] ?? null) === 'completed'
            && is_string($address) && $address !== '' && strlen($address) <= self::MAX_ADDRESS_BYTES
            && is_numeric($seconds) && $seconds > 0
        ) {
            $this->acceptRecording($context['organization_id'], $context['message_id'], $address, (int) $seconds);
        }

        return $this->hangup();
    }

    /**
     * One guarded update, so only the first notice of a live message starts a download.
     */
    private function acceptRecording(
        int $organizationId,
        int $messageId,
        #[\SensitiveParameter] string $address,
        int $seconds,
    ): void {
        try {
            // The soft delete scope stays on: a deleted message takes no recording.
            $changed = VoicemailMessage::withoutGlobalScope(OrganizationScope::class)
                ->whereKey($messageId)
                ->where('organization_id', $organizationId)
                ->where('status', VoicemailStatus::RECORDING)
                ->whereNotNull('extension_id')
                ->update(['status' => VoicemailStatus::PENDING, 'source_url' => $address, 'duration_seconds' => $seconds]);
        } catch (PDOException $e) {
            // The original holds the bound values, the recording address among them (SR-40): it is not chained.
            throw new RuntimeException(sprintf(
                'Recording of voicemail message %d not saved: %s (SQLSTATE %s)',
                $messageId,
                $e::class,
                $e->getCode(),
            ));
        }

        if ($changed === 1) {
            DownloadVoicemailJob::dispatch($messageId);
        } else {
            Log::info('VoicemailWebhookController: recording notice ignored', ['voicemail_message_id' => $messageId]);
        }
    }

    /**
     * The row for this call, created at greeting time: the only place that knows the caller number.
     * Null when the extension takes no voicemail, or the token belongs to a deleted or another mailbox.
     */
    private function openMessage(
        int $organizationId,
        int $extensionId,
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] ?string $callerNumber,
    ): ?VoicemailMessage {
        try {
            return DB::transaction(function () use ($organizationId, $extensionId, $token, $callerNumber): ?VoicemailMessage {
                // Read fresh and locked, so a user change cannot slip in between.
                $extension = Extension::withoutGlobalScope(OrganizationScope::class)
                    ->where('organization_id', $organizationId)
                    ->lockForUpdate()
                    ->find($extensionId);

                if (! $extension?->isActive() || $extension->type !== ExtensionType::USER || ! $extension->voicemail_enabled) {
                    return null;
                }

                $existing = VoicemailMessage::withoutGlobalScope(OrganizationScope::class)
                    ->withTrashed()
                    ->where('organization_id', $organizationId)
                    ->where('session_token', $token)
                    ->first();

                if ($existing !== null) {
                    return ! $existing->trashed() && $existing->extension_id === $extension->id ? $existing : null;
                }

                return VoicemailMessage::create([
                    'organization_id' => $organizationId,
                    'extension_id' => $extension->id,
                    'left_for_user_id' => $extension->user_id,
                    'caller_number' => $callerNumber,
                    'session_token' => $token,
                    'status' => VoicemailStatus::RECORDING,
                ]);
            });
        } catch (PDOException $e) {
            // The original holds the bound values, the caller number among them (SR-40): it is not chained.
            throw new RuntimeException(sprintf(
                'Voicemail message not saved for extension %d: %s (SQLSTATE %s)',
                $extensionId,
                $e::class,
                $e->getCode(),
            ));
        }
    }

    private function hangup(): Response
    {
        return $this->cxml(CxmlBuilder::simpleHangup());
    }

    private function cxml(string $body): Response
    {
        return response($body, 200, ['Content-Type' => 'application/xml']);
    }
}
