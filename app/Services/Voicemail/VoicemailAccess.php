<?php

declare(strict_types=1);

namespace App\Services\Voicemail;

use App\Enums\ExtensionType;
use App\Enums\VoicemailStatus;
use App\Models\User;
use App\Models\VoicemailMessage;
use App\Scopes\OrganizationScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * The one rule for who may hear a voicemail message (ADR-0007, SR-28). Every list, count, get,
 * play, mark and delete for a person starts here.
 */
class VoicemailAccess
{
    /**
     * The messages this user may reach. It takes the organization from the user, not from the
     * request, and reads the live extension row, never the routing cache.
     *
     * @return Builder<VoicemailMessage>
     */
    public function query(User $user): Builder
    {
        return VoicemailMessage::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $user->organization_id)
            ->whereIn('status', [VoicemailStatus::AVAILABLE, VoicemailStatus::UNAVAILABLE])
            ->whereHas('extension', fn (Builder $extension) => $extension
                ->withoutGlobalScope(OrganizationScope::class)
                ->where('extensions.organization_id', $user->organization_id)
                ->where(function (Builder $mailbox) use ($user): void {
                    // The extension's user, as in Extension::mailboxUserId().
                    $mailbox->where(fn (Builder $own) => $own
                        ->where('type', ExtensionType::USER)
                        ->where('user_id', $user->id)
                        ->whereColumn('voicemail_messages.left_for_user_id', 'extensions.user_id'));

                    if ($user->isOwner() || $user->isPBXAdmin()) {
                        $mailbox->orWhere('type', '!=', ExtensionType::USER)->orWhereNull('user_id');
                    }
                }));
    }
}
