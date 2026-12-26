<?php

declare(strict_types=1);

namespace App\Http\Controllers\Webhooks;

use App\Enums\ExtensionType;
use App\Enums\VoicemailStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Voice\NormalizesHiddenCaller;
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
     * The Record verb's action and status callback. Stores nothing yet.
     */
    public function recorded(): Response
    {
        return $this->hangup();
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
