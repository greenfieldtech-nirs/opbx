import { PhoneOff } from 'lucide-react';
import { Button } from '@/components/ui/button';
import type { PartyState } from './useConference';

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
}

function HangUpParty({ label, onClick }: { label: string; onClick: () => void }) {
  return (
    <button
      type="button"
      onClick={onClick}
      className="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-red-500 hover:bg-red-50 active:scale-95 transition-all"
      aria-label={`Hang up ${label}`}
      title={`Hang up ${label}`}
    >
      <PhoneOff className="h-4 w-4" />
    </button>
  );
}

/**
 * The two parties of a conference. Consulting: the first party is on hold while the agent talks to the
 * added one; Merge joins them. Joined: everyone hears everyone, and either party can be hung up.
 */
export function ConferenceView({ phase, first, party, onMerge, onEndAdded, onEndFirst }: ConferenceViewProps) {
  const consulting = phase === 'consult';
  const ringing = party.state !== 'connected';
  return (
    <div className="flex w-full max-w-[232px] flex-col gap-2" role="group" aria-label="Conference">
      <p className="text-center text-sm font-medium">{consulting ? 'Adding to the call' : 'Conference'}</p>
      <ul className="divide-y rounded-md border text-sm">
        <li className="flex h-10 items-center gap-2 px-3">
          <span className={`h-2 w-2 shrink-0 rounded-full ${consulting ? 'bg-amber-500' : 'bg-green-500'}`} aria-hidden="true" />
          <span className="min-w-0 flex-1 truncate font-medium" title={first}>
            {first}
          </span>
          {consulting ? (
            <span className="shrink-0 text-xs text-muted-foreground">On hold</span>
          ) : (
            <HangUpParty label={first} onClick={onEndFirst} />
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
            <HangUpParty label={party.label} onClick={onEndAdded} />
          )}
        </li>
      </ul>
      {consulting && (
        <div className="flex gap-2">
          <Button type="button" variant="outline" size="sm" className="flex-1" onClick={onEndAdded}>
            Cancel
          </Button>
          <Button
            type="button"
            size="sm"
            className="flex-1"
            onClick={onMerge}
            disabled={ringing}
            title={ringing ? `Merge once ${party.label} answers` : 'Join the two calls'}
          >
            Merge
          </Button>
        </div>
      )}
    </div>
  );
}
