/**
 * The message an email link points to (`?message=<id>`), and the three buttons
 * it shares with the rows of the Voicemail list.
 */

import { useEffect } from 'react';
import type { ComponentProps } from 'react';
import { Loader2, Mail, MailOpen, Pause, Play, Trash2 } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip';
import { cn } from '@/lib/utils';
import { callerName, type VoicemailMessage } from '@/services/voicemail.service';
import { formatDateTime, formatDuration } from '@/utils/formatters';

export type MessagePlace = 'row' | 'linked';

export const messageButtonId = (place: MessagePlace, action: 'play' | 'mark' | 'delete', id: number) =>
  `voicemail-${place}-${action}-${id}`;

export interface MessageHandlers {
  isPlaying: (id: number) => boolean;
  isLoading: (id: number) => boolean;
  onPlay: (message: VoicemailMessage) => void;
  onMark: (message: VoicemailMessage) => void;
  onDelete: (message: VoicemailMessage, place: MessagePlace) => void;
}

function ActionButton({ tooltip, className, ...props }: ComponentProps<typeof Button> & { tooltip: string }) {
  return (
    <Tooltip>
      <TooltipTrigger asChild>
        <Button variant="ghost" size="sm" className={cn('h-8 w-8 p-0', className)} {...props} />
      </TooltipTrigger>
      <TooltipContent>{tooltip}</TooltipContent>
    </Tooltip>
  );
}

interface MessageActionsProps {
  message: VoicemailMessage;
  place: MessagePlace;
  handlers: MessageHandlers;
}

export function MessageActions({ message, place, handlers }: MessageActionsProps) {
  const from = `message from ${callerName(message)}, ${formatDateTime(message.received_at)}`;
  const playing = handlers.isPlaying(message.id);
  const loading = handlers.isLoading(message.id);
  const isNew = message.state === 'new';
  const PlayIcon = loading ? Loader2 : playing ? Pause : Play;
  const MarkIcon = isNew ? MailOpen : Mail;

  let playLabel = playing ? `Stop playing ${from}` : `Play ${from}`;
  if (!message.audio_available) {
    playLabel = `Audio unavailable for ${from}`;
  }

  return (
    <div className="flex items-center justify-end gap-1">
      {/* Not disabled while loading: a disabled button drops the keyboard focus. */}
      <ActionButton
        id={messageButtonId(place, 'play', message.id)}
        tooltip={playing ? 'Stop' : 'Play'}
        aria-label={playLabel}
        aria-busy={loading}
        disabled={!message.audio_available}
        onClick={() => handlers.onPlay(message)}
      >
        <PlayIcon className={cn('h-4 w-4', loading && 'animate-spin')} aria-hidden="true" />
      </ActionButton>
      <ActionButton
        id={messageButtonId(place, 'mark', message.id)}
        tooltip={isNew ? 'Mark as heard' : 'Mark as new'}
        aria-label={`Mark ${from} as ${isNew ? 'heard' : 'new'}`}
        onClick={() => handlers.onMark(message)}
      >
        <MarkIcon className="h-4 w-4" aria-hidden="true" />
      </ActionButton>
      <ActionButton
        id={messageButtonId(place, 'delete', message.id)}
        tooltip="Delete"
        aria-label={`Delete ${from}`}
        className="text-destructive hover:text-destructive hover:bg-destructive/10"
        onClick={() => handlers.onDelete(message, place)}
      >
        <Trash2 className="h-4 w-4" aria-hidden="true" />
      </ActionButton>
    </div>
  );
}

const HEADING_ID = 'voicemail-linked-heading';

export function LinkedMessageCard({ message, handlers }: { message: VoicemailMessage; handlers: MessageHandlers }) {
  // Once per message: a refresh of the card must not pull the focus back.
  useEffect(() => {
    const target = message.audio_available ? messageButtonId('linked', 'play', message.id) : HEADING_ID;
    document.getElementById(target)?.focus();
  }, [message.id]);

  const details = [
    ['Caller', callerName(message)],
    ['Extension', message.extension.extension_number + (message.extension.has_user ? '' : ' (No user)')],
    ['Received', formatDateTime(message.received_at)],
    ['Length', formatDuration(message.duration_seconds)],
  ];

  return (
    <Card>
      <CardContent className="flex flex-col gap-4 pt-6 md:flex-row md:items-end md:justify-between">
        <div className="space-y-2">
          <h2 id={HEADING_ID} tabIndex={-1} className="text-lg font-semibold">
            Message from your email
          </h2>
          <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-sm">
            {details.map(([term, value]) => (
              <div key={term} className="contents">
                <dt className="text-muted-foreground">{term}</dt>
                <dd>{value}</dd>
              </div>
            ))}
          </dl>
          {!message.audio_available && <p className="text-sm">Audio unavailable</p>}
        </div>
        <TooltipProvider>
          <MessageActions message={message} place="linked" handlers={handlers} />
        </TooltipProvider>
      </CardContent>
    </Card>
  );
}
