/**
 * Voicemail part of the extension form: the switch (PBX User only), who can listen
 * to the messages, and what a change of user or type does to them.
 */

import { useDestinations } from '@/components/destinations/hooks/useDestinations';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import type { Extension, ExtensionType } from '@/types';

interface VoicemailFieldProps {
  id: string;
  type: ExtensionType;
  /** The form's user: '' or 'unassigned' when there is none. */
  userId: string;
  checked: boolean;
  onCheckedChange: (checked: boolean) => void;
  /** The saved extension; only when editing. */
  saved?: Extension | null;
  disabled?: boolean;
  error?: string;
}

export function VoicemailField({ id, type, userId, checked, onCheckedChange, saved, disabled, error }: VoicemailFieldProps) {
  const { data } = useDestinations();

  const isUserType = type === 'user';
  const chosenId = userId === 'unassigned' ? '' : userId;
  const savedId = saved?.user_id ? String(saved.user_id) : '';
  const savedName = saved?.user?.name;
  const name = data.users.find((user) => String(user.id) === chosenId)?.name
    ?? (chosenId === savedId ? savedName : undefined)
    ?? 'this user';

  const whoCanListen = chosenId
    ? `Assigned to ${name}. Only ${name} can open these messages in OPBX. If email is set up, new messages are emailed to them with the recording.`
    : 'No user is assigned. Owners and PBX Admins can listen to these messages. No email is sent.';

  const changeNote = (): string | null => {
    if (!saved) return null;
    if (!isUserType) {
      if (saved.type !== 'user') return null;
      return savedId
        ? `Any voicemail messages are kept. ${savedName} will no longer be able to open them. Owners and PBX Admins will.`
        : 'Any voicemail messages are kept. Owners and PBX Admins can listen to them.';
    }
    if (chosenId === savedId) return null;
    if (!savedId) return 'Messages left while no user was assigned will be theirs. Messages of earlier users stay hidden from them.';
    return chosenId
      ? `${savedName}'s messages are kept, but the new user will not see them.`
      : `Messages are kept. Owners and PBX Admins will be able to listen to them, including those left for ${savedName}.`;
  };
  const note = changeNote();

  const helpId = `${id}_help`;
  const infoId = `${id}_info`;
  const errorId = `${id}_error`;

  return (
    // No gap below when a non-user type leaves nothing to say
    <div className="space-y-2 has-[>div:empty]:mb-0">
      {isUserType && (
        <>
          <div className="flex items-center justify-between gap-4">
            <Label htmlFor={id}>Voicemail</Label>
            <Switch
              id={id}
              checked={checked}
              onCheckedChange={onCheckedChange}
              disabled={disabled}
              aria-describedby={[helpId, infoId, error && errorId].filter(Boolean).join(' ')}
            />
          </div>
          {error && <p id={errorId} className="text-sm text-destructive">{error}</p>}
          <p id={helpId} className="text-xs text-muted-foreground">
            Callers can leave a message when this extension does not answer.
          </p>
        </>
      )}
      {/* Always rendered so screen readers announce changes, also after the switch is hidden */}
      <div id={infoId} aria-live="polite" className="space-y-1 text-xs text-muted-foreground">
        {isUserType && <p>{whoCanListen}</p>}
        {note && <p>{note}</p>}
      </div>
    </div>
  );
}
