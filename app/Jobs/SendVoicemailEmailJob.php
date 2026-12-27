<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\VoicemailStatus;
use App\Models\Extension;
use App\Models\Organization;
use App\Models\User;
use App\Models\VoicemailMessage;
use App\Scopes\OrganizationScope;
use App\Services\Email\Contracts\TransactionalEmailInterface;
use App\Services\Email\DTOs\EmailAttachment;
use App\Services\Email\DTOs\EmailMessage;
use App\Services\Email\DTOs\EmailRecipient;
use App\Services\Email\Exceptions\DriverException;
use App\Services\Email\Exceptions\EmailRateLimitException;
use App\Services\Email\Validation\ProviderConfigurationValidator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Sends the one email of a settled voicemail message, built when it is sent (ADR-0008). The payload
 * is the message id only: audio and addresses never reach the queue or failed jobs.
 */
class SendVoicemailEmailJob implements ShouldQueue
{
    use Queueable;

    private const MAX_SEND_ATTEMPTS = 3;

    private const LOCK_SECONDS = 120;

    private const BUSY_DELAY = 30;

    private const RATE_LIMIT_DELAY = 60;

    // More than any supported provider accepts, so such a file is never read into memory.
    private const MAX_ENCODED_AUDIO_BYTES = 25 * 1024 * 1024;

    private const ATTACHED = 'The recording is attached.';

    private const NOT_ATTACHED = 'The recording is not attached. Listen in OPBX.';

    private const NOT_AVAILABLE = 'The recording is not available.';

    public int $timeout = 90;

    // Every job declares it; the queue ignores it here because retryUntil() is set.
    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [300, 3600];

    public function __construct(private readonly int $messageId) {}

    /** Waiting for the rate limit uses up no attempt, so the job is bounded by time. */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(ProviderConfigurationValidator $providers): void
    {
        $lock = Cache::lock("voicemail:email:{$this->messageId}", self::LOCK_SECONDS);

        if (! $lock->get()) {
            $this->release(self::BUSY_DELAY);

            return;
        }

        try {
            $this->deliver($providers);
        } catch (\Throwable $e) {
            // The original may hold the caller number or the recipient (SR-40): not chained.
            throw new RuntimeException(sprintf('Voicemail email %d failed: %s', $this->messageId, $e::class));
        } finally {
            $lock->release();
        }
    }

    public function failed(\Throwable $exception): void
    {
        $this->giveUp($exception);
    }

    private function deliver(ProviderConfigurationValidator $providers): void
    {
        $message = $this->query()->first();

        if ($message === null) {
            $this->skip('the message is gone');

            return;
        }

        if ($message->email_settled_at !== null
            || in_array($message->status, [VoicemailStatus::RECORDING, VoicemailStatus::PENDING], true)) {
            return;
        }

        // A job killed after every send never reaches the error handling below.
        if ($message->email_attempts >= self::MAX_SEND_ATTEMPTS) {
            $this->giveUp(null);

            return;
        }

        $extension = $this->extension($message);
        $user = $extension === null ? null : $this->recipient($message, $extension);

        if ($message->trashed() || $user === null) {
            $this->skip('the message is deleted or its user cannot receive it');

            return;
        }

        if (! $providers->hasAnyProvider()) {
            $this->skip('no email provider is configured');

            return;
        }

        $email = app(TransactionalEmailInterface::class);

        if (! $email->supportsAttachments()) {
            $this->skip('the email provider takes no attachments');

            return;
        }

        $this->send($email, $message, $extension, $user);
    }

    private function send(
        TransactionalEmailInterface $email,
        VoicemailMessage $message,
        Extension $extension,
        User $user,
    ): void {
        [$attachment, $audioLine] = $this->audio($message, $extension);
        $compose = fn (?EmailAttachment $file, string $line): EmailMessage => $this->compose($message, $extension, $user, $file, $line);

        $this->query()->increment('email_attempts');
        $attempt = $message->email_attempts + 1;

        try {
            try {
                $email->send($compose($attachment, $audioLine));
            } catch (DriverException $e) {
                if ($attachment === null || ! $this->isRefusal((int) $e->getCode())) {
                    throw $e;
                }

                $email->send($compose(null, self::NOT_ATTACHED));
            }
        } catch (EmailRateLimitException) {
            $this->query()->decrement('email_attempts');
            $this->release(self::RATE_LIMIT_DELAY);

            return;
        } catch (\Exception $e) {
            if ($attempt < self::MAX_SEND_ATTEMPTS) {
                $this->release($this->backoff[$attempt - 1]);
            } else {
                $this->giveUp($e);
            }

            return;
        }

        $this->settle();
    }

    /** The provider will not take this message as it is; 401, 403 and 429 are about us, not the message. */
    private function isRefusal(int $status): bool
    {
        return $status >= 400 && $status < 500 && ! in_array($status, [401, 403, 429], true);
    }

    private function extension(VoicemailMessage $message): ?Extension
    {
        return Extension::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $message->organization_id)
            ->find($message->extension_id);
    }

    /** Only the extension's user the message was left for, and only while active (SR-38). */
    private function recipient(VoicemailMessage $message, Extension $extension): ?User
    {
        $userId = $extension->mailboxUserId();

        if ($userId === null || $userId !== (int) $message->left_for_user_id) {
            return null;
        }

        $user = User::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $message->organization_id)
            ->find($userId);

        return $user?->isActive() ? $user : null;
    }

    /** @return array{?EmailAttachment, string} the attachment and the line that tells about it */
    private function audio(VoicemailMessage $message, Extension $extension): array
    {
        $disk = Storage::disk('recordings');
        $path = (string) $message->storage_path;

        if ($message->status !== VoicemailStatus::AVAILABLE || $path === '' || ! $disk->exists($path)) {
            return [null, self::NOT_AVAILABLE];
        }

        if (4 * (int) ceil($disk->size($path) / 3) > self::MAX_ENCODED_AUDIO_BYTES) {
            return [null, self::NOT_ATTACHED];
        }

        $name = sprintf(
            'voicemail-%s-%s.%s',
            $extension->extension_number,
            $this->receivedAt($message)->format('Y-m-d-Hi'),
            pathinfo($path, PATHINFO_EXTENSION),
        );

        // The disk returns null instead of throwing; the job is tried again.
        $audio = $disk->get($path) ?? throw new RuntimeException('audio not read');

        return [new EmailAttachment($name, $audio, $message->mime_type), self::ATTACHED];
    }

    private function compose(
        VoicemailMessage $message,
        Extension $extension,
        User $user,
        ?EmailAttachment $attachment,
        string $audioLine,
    ): EmailMessage {
        $frontendUrl = rtrim(config('services.invitation.frontend_url', config('app.url', 'http://localhost')), '/');
        $receivedAt = $this->receivedAt($message);
        $subject = mb_substr("New voicemail for extension {$extension->extension_number}", 0, 255);

        $data = [
            'heading' => $subject,
            'caller' => $message->caller_number ?? 'Unknown number',
            'received' => $receivedAt->format('Y-m-d H:i').' '.$receivedAt->getTimezone()->getName(),
            'length' => sprintf('%dm %ds', intdiv((int) $message->duration_seconds, 60), $message->duration_seconds % 60),
            'audioLine' => $audioLine,
            'attached' => $attachment !== null,
            'link' => "{$frontendUrl}/ui/voicemail?message={$message->id}",
        ];

        $email = new EmailMessage(
            from: new EmailRecipient(config('mail.from.address', 'noreply@opbx.local'), config('mail.from.name', 'OPBX')),
            to: [new EmailRecipient($user->email)],
            subject: $subject,
            htmlContent: view('emails.voicemail', $data)->render(),
            textContent: view('emails.voicemail-text', $data)->render(),
            attachments: $attachment === null ? [] : [$attachment],
        );
        $email->confidential = true;

        return $email;
    }

    /** In the organization's time zone. */
    private function receivedAt(VoicemailMessage $message): \DateTimeInterface
    {
        $timezone = Organization::query()->whereKey($message->organization_id)->value('timezone');

        return $message->created_at->copy()->setTimezone($timezone ?: 'UTC');
    }

    private function skip(string $reason): void
    {
        $this->settle();

        Log::info('SendVoicemailEmailJob: no email', ['voicemail_message_id' => $this->messageId, 'reason' => $reason]);
    }

    private function giveUp(?\Throwable $e): void
    {
        $this->settle();

        Log::error('SendVoicemailEmailJob: email given up', [
            'voicemail_message_id' => $this->messageId,
            'error' => $e === null ? 'no attempt left' : $e::class,
        ]);
    }

    /** Sent, skipped or given up: nothing more will be tried. */
    private function settle(): void
    {
        $this->query()->whereNull('email_settled_at')->update(['email_settled_at' => now()]);
    }

    private function query(): Builder
    {
        return VoicemailMessage::withoutGlobalScope(OrganizationScope::class)->withTrashed()->whereKey($this->messageId);
    }
}
