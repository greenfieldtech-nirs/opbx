<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Extension;
use App\Models\VoicemailMessage;
use App\Scopes\OrganizationScope;

/**
 * Claiming (ADR-0007 decision 5): when an extension gets a user, the messages left while it had
 * none become that user's, so that later users do not see them.
 *
 * Query-builder updates of extensions do not reach this observer.
 */
class VoicemailExtensionObserver
{
    public function updated(Extension $extension): void
    {
        $userId = $extension->mailboxUserId();

        if ($userId === null || ! $extension->wasChanged(['user_id', 'type'])) {
            return;
        }

        VoicemailMessage::withoutGlobalScope(OrganizationScope::class)
            ->where('organization_id', $extension->organization_id)
            ->where('extension_id', $extension->id)
            ->whereNull('left_for_user_id')
            ->update(['left_for_user_id' => $userId]);
    }
}
