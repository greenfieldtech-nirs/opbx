/**
 * Voicemail Page: hear, mark and delete the messages the signed-in user may hear.
 */

import { useEffect, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { Lock, Voicemail as VoicemailIcon } from 'lucide-react';
import { toast } from 'sonner';
import { ConfirmDialog } from '@/components/design-system/ConfirmDialog';
import { EmptyState } from '@/components/design-system/EmptyState';
import { LoadingSpinner } from '@/components/design-system/LoadingSpinner';
import { QueryErrorState } from '@/components/design-system/QueryErrorState';
import { StandardDataTable } from '@/components/design-system/StandardDataTable';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
  LinkedMessageCard,
  MessageActions,
  messageButtonId,
  type MessageHandlers,
  type MessagePlace,
} from '@/components/voicemail/LinkedMessageCard';
import { useOperateAs } from '@/context/OperateAsContext';
import { useRefreshTimer } from '@/context/RefreshTimerContext';
import { useAudioPlayer } from '@/hooks/useAudioPlayer';
import { useAuth } from '@/hooks/useAuth';
import { cn } from '@/lib/utils';
import {
  callerName,
  errorStatus,
  voicemailKeys,
  voicemailService,
  type VoicemailList,
  type VoicemailMailbox,
  type VoicemailMessage,
} from '@/services/voicemail.service';
import { formatDateTime, formatDuration } from '@/utils/formatters';

const REFRESH_MS = 30_000;
const HEADING_ID = 'voicemail-heading';

const PLAY_FAILURES: Record<number, string> = {
  404: 'This message is not available.',
  409: 'The audio of this message is not available.',
};

/** One message at a time. The audio needs the sign-in header, so it is downloaded first. */
function useMessagePlayback() {
  const queryClient = useQueryClient();
  const { play, pause, isPlaying } = useAudioPlayer();
  const [loadingId, setLoadingId] = useState<number | null>(null);
  // The message asked for last: a slower download of an earlier one must not start playing.
  const wantedRef = useRef<number | null>(null);
  const blobUrlRef = useRef<string | null>(null);

  useEffect(
    () => () => {
      wantedRef.current = null;
      if (blobUrlRef.current) {
        URL.revokeObjectURL(blobUrlRef.current);
      }
    },
    [],
  );

  const stop = (id: number) => {
    if (wantedRef.current === id) {
      wantedRef.current = null;
      setLoadingId(null);
    }
    if (isPlaying(id)) {
      pause();
    }
  };

  const toggle = async (id: number) => {
    if (isPlaying(id)) {
      pause();
      return;
    }
    if (loadingId === id) {
      return;
    }

    wantedRef.current = id;
    setLoadingId(id);
    try {
      const audio = await voicemailService.audio(id);
      if (wantedRef.current !== id) {
        return;
      }
      if (blobUrlRef.current) {
        URL.revokeObjectURL(blobUrlRef.current);
      }
      blobUrlRef.current = URL.createObjectURL(audio);
      await play(id, blobUrlRef.current);
    } catch (error) {
      if (wantedRef.current === id) {
        toast.error(PLAY_FAILURES[errorStatus(error) ?? 0] ?? 'Could not play this message. Try again.');
      }
    } finally {
      setLoadingId((current) => (current === id ? null : current));
      // Heard now, or gone: either way the list is out of date.
      void queryClient.invalidateQueries({ queryKey: voicemailKeys.all });
    }
  };

  return { toggle, stop, isPlaying, isLoading: (id: number) => loadingId === id };
}

/** `?message=<id>`: null without the parameter, NaN when it is not a message id. */
function useLinkedMessageId() {
  const [searchParams, setSearchParams] = useSearchParams();
  const value = searchParams.get('message');
  const linkedId = value === null ? null : /^\d+$/.test(value) ? Number(value) : NaN;

  const clearLinkedId = () =>
    setSearchParams(
      (params) => {
        params.delete('message');
        return params;
      },
      { replace: true },
    );

  return { linkedId, clearLinkedId };
}

function LinkedMessage({ id, handlers }: { id: number; handlers: MessageHandlers }) {
  const valid = !Number.isNaN(id);
  const message = useQuery({
    queryKey: voicemailKeys.message(id),
    queryFn: () => voicemailService.get(id),
    enabled: valid,
    staleTime: 0,
  });

  if (!valid || errorStatus(message.error) === 404) {
    return (
      <Alert>
        <AlertDescription>
          This message is not available. It may have been deleted, or it belongs to a mailbox you cannot open.
        </AlertDescription>
      </Alert>
    );
  }
  if (message.data) {
    return <LinkedMessageCard key={id} message={message.data} handlers={handlers} />;
  }
  if (message.isError) {
    return (
      <Alert variant="destructive">
        <AlertDescription className="flex flex-wrap items-center justify-between gap-2">
          Could not load the message from your email.
          <Button variant="outline" size="sm" onClick={() => void message.refetch()}>
            Retry
          </Button>
        </AlertDescription>
      </Alert>
    );
  }
  return null;
}

function VoicemailEmptyState({ mailbox, isAdmin }: { mailbox: VoicemailMailbox; isAdmin: boolean }) {
  const navigate = useNavigate();
  let description = 'No extension is assigned to you, so you have no mailbox. Ask your administrator.';
  let action: { label: string; onClick: () => void } | undefined;

  if (mailbox.unassigned_voicemail) {
    description = 'Messages for you and for extensions with no user appear here.';
  } else if (mailbox.extensions.some((extension) => extension.voicemail_enabled)) {
    description = 'When a caller leaves a message, it appears here.';
  } else if (mailbox.extensions.length > 0 && isAdmin) {
    description = 'Voicemail is off for your extension.';
    action = { label: 'Go to Extensions', onClick: () => navigate('/ui/extensions') };
  } else if (mailbox.extensions.length > 0) {
    description = 'Voicemail is off for your extension. Ask your administrator to turn it on.';
  }

  return <EmptyState icon={VoicemailIcon} title="No voicemail messages" description={description} action={action} />;
}

function CallerCell({ message }: { message: VoicemailMessage }) {
  const isNew = message.state === 'new';
  return (
    <div>
      <div className="flex flex-wrap items-center gap-2">
        <span className={cn(isNew && 'font-bold')}>{callerName(message)}</span>
        {isNew && <Badge>New</Badge>}
        {!message.audio_available && <Badge variant="outline">Audio unavailable</Badge>}
      </div>
      <div className="text-xs text-muted-foreground md:hidden">
        {[
          message.extension.extension_number + (message.extension.has_user ? '' : ' (No user)'),
          formatDateTime(message.received_at),
          formatDuration(message.duration_seconds),
        ].join(' · ')}
      </div>
    </div>
  );
}

const DESKTOP_ONLY = 'hidden md:table-cell';

function MessageTable({ messages, handlers }: { messages: VoicemailMessage[]; handlers: MessageHandlers }) {
  return (
    <StandardDataTable<VoicemailMessage>
      data={messages}
      showIdentityColumn={false}
      identityIcon={VoicemailIcon}
      getIdentityPrimary={callerName}
      getIdentitySecondary={() => ''}
      canView={false}
      canEdit={false}
      canDelete={false}
      columns={[
        { header: 'Caller', cell: (message) => <CallerCell message={message} /> },
        {
          header: 'Extension',
          className: DESKTOP_ONLY,
          cell: (message) => (
            <div>
              {message.extension.extension_number}
              {!message.extension.has_user && <div className="text-xs text-muted-foreground">No user</div>}
            </div>
          ),
        },
        { header: 'Received', className: DESKTOP_ONLY, cell: (message) => formatDateTime(message.received_at) },
        { header: 'Length', className: DESKTOP_ONLY, cell: (message) => formatDuration(message.duration_seconds) },
        {
          header: 'Actions',
          className: 'text-right',
          cell: (message) => <MessageActions message={message} place="row" handlers={handlers} />,
        },
      ]}
    />
  );
}

function Pagination({ meta, page, onPage }: { meta: VoicemailList['meta']; page: number; onPage: (page: number) => void }) {
  return (
    <div className="flex flex-wrap items-center justify-between gap-2 mt-4 pt-4 border-t">
      <div className="text-sm text-muted-foreground">
        Showing {meta.from ?? 0} to {meta.to ?? 0} of {meta.total} messages
      </div>
      <div className="flex gap-2">
        <Button variant="outline" size="sm" onClick={() => onPage(page - 1)} disabled={page === 1}>
          Previous
        </Button>
        <div className="flex items-center px-3 text-sm">
          Page {meta.current_page} of {meta.last_page}
        </div>
        <Button variant="outline" size="sm" onClick={() => onPage(page + 1)} disabled={page >= meta.last_page}>
          Next
        </Button>
      </div>
    </div>
  );
}

export default function Voicemail() {
  const { user } = useAuth();
  const { isOperatingAs } = useOperateAs();
  const isAdmin = user?.role === 'owner' || user?.role === 'pbx_admin';
  const queryClient = useQueryClient();
  const playback = useMessagePlayback();
  const { linkedId, clearLinkedId } = useLinkedMessageId();
  const [page, setPage] = useState(1);
  const [deleting, setDeleting] = useState<{ message: VoicemailMessage; place: MessagePlace } | null>(null);
  const [focusId, setFocusId] = useState<string | null>(null);
  // Where the focus goes when the delete dialog closes.
  const returnFocusRef = useRef(HEADING_ID);

  const list = useQuery({
    queryKey: voicemailKeys.list(page),
    queryFn: () => voicemailService.list(page),
    enabled: !isOperatingAs,
    refetchInterval: REFRESH_MS,
    staleTime: 0,
  });
  useRefreshTimer(isOperatingAs ? 0 : REFRESH_MS, list.isFetching);

  const emptiedLaterPage = page > 1 && list.data?.data.length === 0;
  useEffect(() => {
    if (emptiedLaterPage) {
      setPage(page - 1);
    }
  }, [emptiedLaterPage, page]);

  useEffect(() => {
    if (focusId) {
      document.getElementById(focusId)?.focus();
      setFocusId(null);
    }
  }, [focusId]);

  const mark = useMutation({
    mutationFn: (message: VoicemailMessage) =>
      voicemailService.setState(message.id, message.state === 'new' ? 'heard' : 'new'),
    onSuccess: (_response, message) => {
      toast.success(message.state === 'new' ? 'Marked as heard' : 'Marked as new');
    },
    onError: () => {
      toast.error('Could not update this message. Try again.');
    },
    onSettled: () => queryClient.invalidateQueries({ queryKey: voicemailKeys.all }),
  });

  const removeFromList = (id: number) => {
    const rows = list.data?.data ?? [];
    const index = rows.findIndex((row) => row.id === id);
    const neighbour = index < 0 ? undefined : (rows[index + 1] ?? rows[index - 1]);
    returnFocusRef.current = neighbour
      ? messageButtonId('row', neighbour.audio_available ? 'play' : 'mark', neighbour.id)
      : HEADING_ID;

    queryClient.setQueriesData<VoicemailList>(
      { queryKey: voicemailKeys.lists },
      (old) => old && { ...old, data: old.data.filter((row) => row.id !== id) },
    );
    void queryClient.invalidateQueries({ queryKey: voicemailKeys.lists });
    if (id === linkedId) {
      clearLinkedId();
    }
  };

  const confirmDelete = async () => {
    if (!deleting) {
      return;
    }
    const { id } = deleting.message;
    playback.stop(id);
    const failure = await voicemailService.remove(id).then(
      () => null,
      (error: unknown) => errorStatus(error) ?? 0,
    );
    // 404: it is already gone, so it leaves the list like a deleted one.
    if (failure !== null && failure !== 404) {
      toast.error('Could not delete this message. Try again.');
      // Keeps the dialog open. It logs what it gets, so never hand it the request error: that holds the sign-in token.
      throw new Error('Voicemail delete failed');
    }
    if (failure === null) {
      toast.success('Message deleted');
    }
    removeFromList(id);
  };

  const handlers: MessageHandlers = {
    isPlaying: playback.isPlaying,
    isLoading: playback.isLoading,
    onPlay: (message) => void playback.toggle(message.id),
    onMark: (message) => mark.mutate(message),
    onDelete: (message, place) => {
      returnFocusRef.current = messageButtonId(place, 'delete', message.id);
      setDeleting({ message, place });
    },
  };

  const newCount = list.data?.meta.new_count ?? 0;

  const renderList = () => {
    if (list.isLoadingError) {
      return (
        <QueryErrorState title="Failed to load voicemail" error={list.error} onRetry={() => void list.refetch()} />
      );
    }
    if (!list.data || emptiedLaterPage) {
      return (
        <div role="status">
          <LoadingSpinner size="lg" text="Loading voicemail..." />
        </div>
      );
    }
    return (
      <Card>
        <CardContent className="pt-6">
          <p role="status" className="mb-4 text-sm font-medium">
            {newCount > 0 && `${newCount} new ${newCount === 1 ? 'message' : 'messages'}`}
          </p>
          {list.data.data.length === 0 ? (
            <VoicemailEmptyState mailbox={list.data.mailbox} isAdmin={isAdmin} />
          ) : (
            <>
              <MessageTable messages={list.data.data} handlers={handlers} />
              <Pagination meta={list.data.meta} page={page} onPage={setPage} />
            </>
          )}
        </CardContent>
      </Card>
    );
  };

  return (
    <div className="space-y-6">
      <div>
        <h1 id={HEADING_ID} tabIndex={-1} className="text-3xl font-bold flex items-center gap-2">
          <VoicemailIcon className="h-8 w-8" aria-hidden="true" />
          Voicemail
        </h1>
        <p className="text-muted-foreground mt-1">
          {isAdmin ? 'Messages left for you and for extensions with no user.' : 'Messages callers left for you.'}
        </p>
      </div>

      {isOperatingAs ? (
        <EmptyState
          icon={Lock}
          title="Voicemail is private"
          description="It is not available while you operate as an organization."
        />
      ) : (
        <>
          {linkedId !== null && <LinkedMessage id={linkedId} handlers={handlers} />}
          {renderList()}
        </>
      )}

      <ConfirmDialog
        open={deleting !== null}
        onOpenChange={(open) => {
          if (!open) {
            setDeleting(null);
            setFocusId(returnFocusRef.current);
          }
        }}
        title="Delete this message?"
        description="The recording is removed from OPBX and cannot be recovered. Copies already sent by email are not removed."
        confirmLabel="Delete"
        variant="danger"
        onConfirm={confirmDelete}
      />
    </div>
  );
}
