import { PhoneOff } from 'lucide-react';
import { Button } from '@/components/ui/button';
import type { PartyState } from './useConference';

/** Why the first party is on hold: to add someone (Conference) or to transfer to them. */
export type ConsultIntent = 'add' | 'transfer';

const PARTY_STATE: Record<PartyState, string> = {
  calling: 'Calling…',
  ringing: 'Ringing…',
  connected: 'Talking',
};

interface ConferenceViewProps {
  phase: 'consult' | 'joined';
  /** The party of the call the conference started from. */
  first: string;
  party: { label: string; state: PartyState };
  onMerge: () => void;
  onEndAdded: () => void;
  onEndFirst: () => void;
  /** Attended transfer: connect the two parties and leave the call. Not offered when undefined. */
  onTransfer?: () => void;
  transferring?: boolean;
  /** add (default): Merge. transfer: Transfer. */
  intent?: ConsultIntent;
}

function HangUpParty({ label, onClick, disabled }: { label: string; onClick: () => void; disabled?: boolean }) {
  return (
    <button
      type="button"
      onClick={onClick}
      disabled={disabled}
      className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-red-500 hover:bg-red-50 active:scale-95 transition-all disabled:opacity-40 disabled:cursor-not-allowed"
      aria-label={`Hang up ${label}`}
      title={`Hang up ${label}`}
    >
      <PhoneOff className="h-4 w-4" />
    </button>
  );
}

/**
 * The two parties of a conference or an attended transfer. While consulting, the first party is on
 * hold; Merge joins the three, Transfer connects the two and the agent leaves.
 */
export function ConferenceView({
  phase,
  first,
  party,
  onMerge,
  onEndAdded,
  onEndFirst,
  onTransfer,
  transferring = false,
  intent = 'add',
}: ConferenceViewProps) {
  const consulting = phase === 'consult';
  const forTransfer = intent === 'transfer';
  const ringing = party.state !== 'connected';
  return (
    <div className="flex w-full max-w-[232px] flex-col gap-2" role="group" aria-label="Conference">
      <p className="text-center text-sm font-medium">
        {transferring ? 'Transferring…' : consulting ? (forTransfer ? 'Attended transfer' : 'Adding to the call') : 'Conference'}
      </p>
      <ul className="divide-y rounded-md border text-sm">
        <li className="flex h-10 items-center gap-2 px-3">
          <span className={`h-2 w-2 shrink-0 rounded-full ${consulting ? 'bg-amber-500' : 'bg-green-500'}`} aria-hidden="true" />
          <span className="min-w-0 flex-1 truncate font-medium" title={first}>
            {first}
          </span>
          {consulting ? (
            <span className="shrink-0 text-xs text-muted-foreground">On hold</span>
          ) : (
            <HangUpParty label={first} onClick={onEndFirst} disabled={transferring} />
          )}
        </li>
        <li className="flex h-10 items-center gap-2 px-3">
          <span
            className={`h-2 w-2 shrink-0 rounded-full ${ringing ? 'bg-amber-500 animate-pulse' : 'bg-green-500'}`}
            aria-hidden="true"
          />
          <span className="min-w-0 flex-1 truncate font-medium" title={party.label}>
            {party.label}
          </span>
          {consulting ? (
            <span className="shrink-0 text-xs text-muted-foreground">{PARTY_STATE[party.state]}</span>
          ) : (
            <HangUpParty label={party.label} onClick={onEndAdded} disabled={transferring} />
          )}
        </li>
      </ul>
      {consulting && (
        <div className="flex gap-2">
          <Button type="button" variant="outline" size="sm" className="flex-1 px-2" onClick={onEndAdded} disabled={transferring}>
            Cancel
          </Button>
          {forTransfer ? (
            onTransfer && (
              <Button
                type="button"
                size="sm"
                className="flex-1 px-2"
                onClick={onTransfer}
                disabled={ringing || transferring}
                aria-label={`Transfer to ${party.label}`}
                title={ringing ? `Transfer once ${party.label} answers` : `Connect ${first} with ${party.label} and leave the call`}
              >
                Transfer
              </Button>
            )
          ) : (
            <Button
              type="button"
              size="sm"
              className="flex-1 px-2"
              onClick={onMerge}
              disabled={ringing || transferring}
              title={ringing ? `Merge once ${party.label} answers` : 'Join the two calls'}
            >
              Merge
            </Button>
          )}
        </div>
      )}
    </div>
  );
}
