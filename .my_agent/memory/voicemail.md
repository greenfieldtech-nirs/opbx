# Voicemail (Extension Messages)

> **Last Updated**: 2026-12-27
> **Status**: ACTIVE. Built as epic E-02; live tested with one call and one Mailgun email.
> **Not this module**: detecting an answering machine on outbound campaign calls is the [AMD Worker](amd-worker.md).

## What it does

A **PBX User** extension with voicemail on (`voicemail_enabled`, default `false`) takes a message when it is busy, does not answer or is not registered. Ring group members, queue agents and the origin of a click-to-call never go to voicemail. A blind transfer to such an extension goes to voicemail instead of coming back.

## Flow

1. The Dial to the extension carries a signed `action`: `POST /api/callbacks/voice/voicemail-dial-result`.
2. Answered: hang up. Any unanswered status: greeting, beep, `<Record>`. Hanging up during the greeting leaves no message.
3. `POST /api/callbacks/voice/voicemail-recorded` stores the message and queues `DownloadVoicemailJob` (wav or mp3).
4. `SendVoicemailEmailJob` emails the extension's user with the audio attached (3 attempts). MailerLite sends no voicemail email.
5. The call record gets `went_to_voicemail`; Call Logs shows a badge.

## Backend

| File | Purpose |
|------|---------|
| `app/Http/Controllers/Webhooks/VoicemailWebhookController.php` | `dialResult` and `recorded` callbacks (signed URLs, no Bearer) |
| `app/Http/Controllers/Api/VoicemailMessageController.php` | `/api/v1/voicemail-messages`: index, show, update, destroy, audio. API keys are refused |
| `app/Http/Requests/Voicemail/UpdateVoicemailMessageRequest.php` | Mark as heard or new |
| `app/Http/Resources/VoicemailMessageResource.php` | API shape |
| `app/Services/Voicemail/VoicemailAccess.php` | The one rule for who may reach a message. Every read, play, mark and delete starts here |
| `app/Services/Voicemail/VoicemailCallbackUrl.php` | Signs and checks the callback URLs |
| `app/Services/Voicemail/VoicemailEraser.php` | Deletes a message and its audio |
| `app/Jobs/DownloadVoicemailJob.php`, `app/Jobs/SendVoicemailEmailJob.php` | Fetch the audio, send the email |
| `app/Console/Commands/CleanupVoicemail.php` | `voicemail:cleanup` (scheduled): finishes deletions, applies retention, restarts stuck downloads and lost emails |
| `app/Models/VoicemailMessage.php`, `app/Enums/VoicemailStatus.php` | Model (soft deletes; the source address is hidden) and status |
| `app/Observers/VoicemailExtensionObserver.php` | Reacts to extension changes |
| `resources/views/emails/voicemail.blade.php`, `voicemail-text.blade.php` | Email |

Migrations: `2026_12_26_000000_create_voicemail_messages_table`, `2026_12_27_000000` and `2026_12_27_000100` (`went_to_voicemail` on call records and their archive).

Setting: `VOICEMAIL_RETENTION_DAYS` (off by default; messages are kept until deleted).

## Frontend

| File | Purpose |
|------|---------|
| `frontend/src/pages/Voicemail.tsx` | `/ui/voicemail`: list, play, mark, delete. No auto-refresh, by owner decision |
| `frontend/src/components/voicemail/LinkedMessageCard.tsx` | The message opened from the email link |
| `frontend/src/components/extensions/VoicemailField.tsx` | The switch in the extension form |
| `frontend/src/services/voicemail.service.ts` | API client |

## Rules to keep

- Only the extension's user can open its messages. Owners and PBX Admins can only when the extension has no user.
- A PBX User cannot change the voicemail setting.
- Never log or return the address of a recording.
- Deleting always goes through `VoicemailEraser`, so the audio goes too.

## Tests and docs

`tests/Feature/Voicemail/`, `tests/Feature/Voice/VoicemailRoutesTest.php`, `tests/Feature/Webhooks/CdrVoicemailMarkTest.php`, `frontend/src/pages/__tests__/Voicemail*.test.tsx`. User guide: `docs/opbx-userguide/modules/voicemail.mdx`. Fire test: M3 (places a real call and sends a real email; ask the owner first).
