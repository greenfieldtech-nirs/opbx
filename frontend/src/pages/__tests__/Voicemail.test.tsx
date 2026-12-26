import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, useLocation } from 'react-router-dom';
import { toast } from 'sonner';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import Voicemail from '../Voicemail';
import { voicemailService, type VoicemailList, type VoicemailMessage } from '@/services/voicemail.service';
import { formatDateTime } from '@/utils/formatters';

const state = vi.hoisted(() => ({ role: 'pbx_user', isOperatingAs: false }));
vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: { role: state.role } }) }));
vi.mock('@/context/OperateAsContext', () => ({ useOperateAs: () => ({ isOperatingAs: state.isOperatingAs }) }));
vi.mock('@/context/RefreshTimerContext', () => ({ useRefreshTimer: () => {} }));
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('@/services/voicemail.service', async (original) => ({
  ...(await original<typeof import('@/services/voicemail.service')>()),
  voicemailService: { list: vi.fn(), get: vi.fn(), setState: vi.fn(), remove: vi.fn(), audio: vi.fn() },
}));

const api = vi.mocked(voicemailService);
const httpError = (status?: number) => ({ response: status ? { status } : undefined });

function message(id: number, fields: Partial<VoicemailMessage> = {}): VoicemailMessage {
  return {
    id,
    caller_number: `+1202555010${id % 10}`,
    extension: { id: 7, extension_number: '1005', has_user: true },
    received_at: `2026-01-0${(id % 9) + 1}T10:00:00Z`,
    duration_seconds: 34,
    state: 'heard',
    audio_available: true,
    ...fields,
  };
}

function page(data: VoicemailMessage[], fields: Partial<VoicemailList> = {}, meta: Partial<VoicemailList['meta']> = {}): VoicemailList {
  return {
    data,
    meta: { current_page: 1, last_page: 1, per_page: 50, from: 1, to: data.length, total: data.length, new_count: 0, ...meta },
    mailbox: { extensions: [{ id: 7, extension_number: '1005', voicemail_enabled: true }], unassigned_voicemail: null },
    ...fields,
  };
}

/** The server side of the list: a delete or a state change shows in the next list request. */
function serve(initial: VoicemailMessage[]) {
  let rows = initial;
  api.list.mockImplementation(async () => page(rows, {}, { new_count: rows.filter((m) => m.state === 'new').length }));
  api.remove.mockImplementation(async (id) => {
    rows = rows.filter((m) => m.id !== id);
    return {} as never;
  });
  api.setState.mockImplementation(async (id, next) => {
    rows = rows.map((m) => (m.id === id ? { ...m, state: next } : m));
    return {} as never;
  });
  api.audio.mockImplementation(async (id) => {
    rows = rows.map((m) => (m.id === id ? { ...m, state: 'heard' } : m));
    return new Blob(['audio']);
  });
}

let address = '';
function Address() {
  const location = useLocation();
  address = location.pathname + location.search;
  return null;
}

let client: QueryClient;
function renderPage(path = '/ui/voicemail') {
  client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[path]}>
        <Voicemail />
        <Address />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

const label = (id: number) => {
  const m = message(id);
  return `message from +1 (202) 555-010${id % 10}, ${formatDateTime(m.received_at)}`;
};
const button = (name: string) => screen.findByRole('button', { name });
const rowButtons = () => screen.getAllByRole('button', { name: /message from/ });

const audios: { pause: ReturnType<typeof vi.fn> }[] = [];

beforeEach(() => {
  vi.clearAllMocks();
  state.role = 'pbx_user';
  state.isOperatingAs = false;
  audios.length = 0;
  vi.stubGlobal(
    'Audio',
    class {
      pause = vi.fn();
      play = vi.fn(async () => {});
      load = vi.fn();
      removeAttribute = vi.fn();
      constructor() {
        audios.push(this);
      }
    },
  );
  vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
  URL.createObjectURL = vi.fn(() => `blob:${audios.length}`);
  URL.revokeObjectURL = vi.fn();
});

afterEach(() => vi.unstubAllGlobals());

describe('the list', () => {
  it('shows the messages in the order received from the API, newest first, with new ones marked', async () => {
    serve([message(2, { state: 'new' }), message(1)]);
    renderPage();

    const rows = await screen.findAllByRole('row');
    expect(rows[1]).toHaveTextContent('+1 (202) 555-0102');
    expect(rows[2]).toHaveTextContent('+1 (202) 555-0101');
    expect(within(rows[1]).getByText('New')).toBeInTheDocument();
    expect(within(rows[1]).getByText('+1 (202) 555-0102')).toHaveClass('font-bold');
    expect(within(rows[2]).queryByText('New')).toBeNull();
    expect(screen.getByText('1 new message')).toBeInTheDocument();
    expect(within(rows[1]).getByRole('button', { name: `Play ${label(2)}` })).toBeEnabled();
    expect(within(rows[1]).getByRole('button', { name: `Delete ${label(2)}` })).toBeEnabled();
  });

  it('counts several new messages and says nothing when there are none', async () => {
    api.list.mockResolvedValue(page([message(1)], {}, { new_count: 2 }));
    renderPage();
    expect(await screen.findByText('2 new messages')).toBeInTheDocument();

    api.list.mockResolvedValue(page([message(1)]));
    await act(() => client.invalidateQueries());
    await waitFor(() => expect(screen.queryByText(/new message/)).toBeNull());
  });

  it('shows a hidden number, an extension with no user and unavailable audio', async () => {
    serve([
      message(1, {
        caller_number: null,
        audio_available: false,
        extension: { id: 8, extension_number: '1006', has_user: false },
      }),
    ]);
    renderPage();

    expect(await screen.findByText('Unknown number')).toBeInTheDocument();
    expect(screen.getByText('No user')).toBeInTheDocument();
    expect(screen.getByText('Audio unavailable')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /^Audio unavailable for message from Unknown number/ })).toBeDisabled();
    expect(screen.getByRole('button', { name: /^Mark message from Unknown number/ })).toBeEnabled();
    expect(screen.getByRole('button', { name: /^Delete message from Unknown number/ })).toBeEnabled();
  });

  it.each([
    ['owner', 'Messages left for you and for extensions with no user.'],
    ['pbx_user', 'Messages callers left for you.'],
  ])('has the subtitle for %s', async (role, subtitle) => {
    state.role = role;
    serve([]);
    renderPage();
    expect(screen.getByRole('heading', { level: 1, name: 'Voicemail' })).toBeInTheDocument();
    expect(screen.getByText(subtitle)).toBeInTheDocument();
  });

  it('asks for the next and the previous page', async () => {
    api.list.mockImplementation(async (number) => page([message(number)], {}, { current_page: number, last_page: 2, total: 51 }));
    renderPage();

    fireEvent.click(await button('Next'));
    expect(await screen.findByText('Page 2 of 2')).toBeInTheDocument();
    expect(api.list).toHaveBeenLastCalledWith(2);
    fireEvent.click(screen.getByRole('button', { name: 'Previous' }));
    expect(await screen.findByText('Page 1 of 2')).toBeInTheDocument();
  });
});

describe('empty states', () => {
  const extension = (voicemail_enabled: boolean) => [{ id: 7, extension_number: '1005', voicemail_enabled }];

  it.each([
    ['owner', { extensions: extension(true), unassigned_voicemail: true }, 'Messages for you and for extensions with no user appear here.'],
    ['pbx_user', { extensions: extension(true), unassigned_voicemail: null }, 'When a caller leaves a message, it appears here.'],
    ['owner', { extensions: extension(false), unassigned_voicemail: false }, 'Voicemail is off for your extension.'],
    ['pbx_user', { extensions: extension(false), unassigned_voicemail: null }, 'Voicemail is off for your extension. Ask your administrator to turn it on.'],
    ['reporter', { extensions: [], unassigned_voicemail: null }, 'No extension is assigned to you, so you have no mailbox. Ask your administrator.'],
  ])('tells a %s why (%#)', async (role, mailbox, description) => {
    state.role = role;
    api.list.mockResolvedValue(page([], { mailbox }));
    renderPage();

    expect(await screen.findByText('No voicemail messages')).toBeInTheDocument();
    expect(screen.getByText(description)).toBeInTheDocument();
    const hasButton = role === 'owner' && mailbox.unassigned_voicemail === false;
    expect(screen.queryByRole('button', { name: 'Go to Extensions' }) !== null).toBe(hasButton);
  });

  it('takes an admin whose voicemail is off to Extensions', async () => {
    state.role = 'pbx_admin';
    api.list.mockResolvedValue(page([], { mailbox: { extensions: extension(false), unassigned_voicemail: false } }));
    renderPage();
    fireEvent.click(await button('Go to Extensions'));
    expect(address).toBe('/ui/extensions');
  });
});

describe('loading, errors and no access', () => {
  it('announces the first load', () => {
    api.list.mockReturnValue(new Promise(() => {}));
    renderPage();
    expect(screen.getByRole('status')).toHaveTextContent('Loading voicemail...');
  });

  it('offers a retry when nothing can be shown', async () => {
    api.list.mockRejectedValueOnce(httpError(500)).mockResolvedValue(page([message(1)]));
    renderPage();

    expect(await screen.findByText('Failed to load voicemail')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Retry' }));
    expect(await button(`Play ${label(1)}`)).toBeInTheDocument();
  });

  it('keeps the list and the playback when a background refresh fails', async () => {
    serve([message(1)]);
    renderPage();
    fireEvent.click(await button(`Play ${label(1)}`));
    await button(`Stop playing ${label(1)}`);

    api.list.mockRejectedValue(httpError(500));
    await act(() => client.invalidateQueries());
    // React Query tells the page in a timer: without this turn the page still shows the old result.
    await act(() => new Promise((resolve) => setTimeout(resolve, 0)));

    expect(client.getQueryState(['voicemail', 'list', 1])?.status).toBe('error');
    expect(screen.queryByText('Failed to load voicemail')).toBeNull();
    expect(screen.getByRole('button', { name: `Stop playing ${label(1)}` })).toBeInTheDocument();
    expect(audios[0].pause).not.toHaveBeenCalled();
  });

  it('sends no request and says it is private while operating as an organization', () => {
    state.isOperatingAs = true;
    renderPage('/ui/voicemail?message=42');

    expect(screen.getByText('Voicemail is private')).toBeInTheDocument();
    expect(screen.getByText('It is not available while you operate as an organization.')).toBeInTheDocument();
    expect(screen.queryByRole('table')).toBeNull();
    expect(api.list).not.toHaveBeenCalled();
    expect(api.get).not.toHaveBeenCalled();
  });

  it('shows any other 403 as the error state, not as private', async () => {
    api.list.mockRejectedValue(httpError(403));
    renderPage();
    expect(await screen.findByText('Failed to load voicemail')).toBeInTheDocument();
    expect(screen.queryByText('Voicemail is private')).toBeNull();
  });
});

describe('playing', () => {
  it('plays, marks the row heard after a refetch, and stops on the second press', async () => {
    serve([message(1, { state: 'new' })]);
    renderPage();

    fireEvent.click(await button(`Play ${label(1)}`));
    const stop = await button(`Stop playing ${label(1)}`);
    await waitFor(() => expect(screen.queryByText('New')).toBeNull());
    expect(api.audio).toHaveBeenCalledWith(1);

    fireEvent.click(stop);
    expect(audios[0].pause).toHaveBeenCalled();
    expect(await button(`Play ${label(1)}`)).toBeInTheDocument();
  });

  it('plays one message at a time and revokes the previous audio address', async () => {
    serve([message(2), message(1)]);
    const view = renderPage();

    fireEvent.click(await button(`Play ${label(2)}`));
    await button(`Stop playing ${label(2)}`);
    fireEvent.click(screen.getByRole('button', { name: `Play ${label(1)}` }));
    await button(`Stop playing ${label(1)}`);

    expect(audios[0].pause).toHaveBeenCalled();
    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:0');
    expect(screen.getByRole('button', { name: `Play ${label(2)}` })).toBeInTheDocument();
    view.unmount();
    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:1');
  });

  it('does not start a slower download after another message was asked for', async () => {
    serve([message(2), message(1)]);
    let finishFirst!: (blob: Blob) => void;
    api.audio.mockImplementationOnce(() => new Promise((resolve) => (finishFirst = resolve)));
    renderPage();

    const first = await button(`Play ${label(2)}`);
    fireEvent.click(first);
    expect(first).toHaveAttribute('aria-busy', 'true');
    fireEvent.click(first);
    fireEvent.click(screen.getByRole('button', { name: `Play ${label(1)}` }));
    await button(`Stop playing ${label(1)}`);
    await act(async () => finishFirst(new Blob(['late'])));

    expect(audios).toHaveLength(1);
    expect(api.audio).toHaveBeenCalledTimes(2);
    expect(screen.getByRole('button', { name: `Stop playing ${label(1)}` })).toBeInTheDocument();
  });

  it('stops the audio on leaving the page', async () => {
    serve([message(1)]);
    const view = renderPage();
    fireEvent.click(await button(`Play ${label(1)}`));
    await button(`Stop playing ${label(1)}`);

    view.unmount();

    expect(audios[0].pause).toHaveBeenCalled();
  });

  it('does not start a download that finishes after leaving the page', async () => {
    serve([message(1)]);
    let finish!: (blob: Blob) => void;
    api.audio.mockImplementationOnce(() => new Promise((resolve) => (finish = resolve)));
    const view = renderPage();
    fireEvent.click(await button(`Play ${label(1)}`));

    view.unmount();
    await act(async () => finish(new Blob(['late'])));

    expect(audios).toHaveLength(0);
    expect(URL.createObjectURL).not.toHaveBeenCalled();
  });

  it.each([
    [409, 'The audio of this message is not available.'],
    [404, 'This message is not available.'],
    [503, 'Could not play this message. Try again.'],
    [undefined, 'Could not play this message. Try again.'],
  ])('says why it cannot play (status %s) and reloads the list', async (status, text) => {
    serve([message(1)]);
    api.audio.mockRejectedValue(httpError(status));
    renderPage();
    const play = await button(`Play ${label(1)}`);

    fireEvent.click(play);

    await waitFor(() => expect(toast.error).toHaveBeenCalledWith(text));
    await waitFor(() => expect(api.list).toHaveBeenCalledTimes(2));
    expect(screen.getByRole('button', { name: `Play ${label(1)}` })).toBeEnabled();
  });
});

describe('marking', () => {
  it.each([
    ['new' as const, 'heard' as const, 'Marked as heard'],
    ['heard' as const, 'new' as const, 'Marked as new'],
  ])('turns a %s message into %s', async (from, to, text) => {
    serve([message(1, { state: from })]);
    renderPage();

    fireEvent.click(await button(`Mark ${label(1)} as ${to}`));

    expect(await button(`Mark ${label(1)} as ${from}`)).toBeInTheDocument();
    expect(api.setState).toHaveBeenCalledWith(1, to);
    expect(toast.success).toHaveBeenCalledWith(text);
  });

  it('says when a message could not be updated', async () => {
    serve([message(1)]);
    api.setState.mockRejectedValue(httpError(500));
    renderPage();
    fireEvent.click(await button(`Mark ${label(1)} as new`));
    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Could not update this message. Try again.'));
  });
});

describe('deleting', () => {
  async function confirm() {
    fireEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Delete' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  }

  it('asks first and says that emailed copies stay', async () => {
    serve([message(1)]);
    renderPage();
    fireEvent.click(await button(`Delete ${label(1)}`));

    const dialog = await screen.findByRole('dialog', { name: 'Delete this message?' });
    expect(dialog).toHaveTextContent(
      'The recording is removed from OPBX and cannot be recovered. Copies already sent by email are not removed.',
    );
    expect(api.remove).not.toHaveBeenCalled();
  });

  it.each(['Cancel', 'Escape'])('returns the focus to Delete after %s', async (way) => {
    serve([message(1)]);
    renderPage();
    const remove = await button(`Delete ${label(1)}`);
    fireEvent.click(remove);
    const dialog = await screen.findByRole('dialog');
    expect(dialog).toContainElement(document.activeElement as HTMLElement);

    if (way === 'Cancel') {
      fireEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));
    } else {
      fireEvent.keyDown(dialog, { key: 'Escape' });
    }

    await waitFor(() => expect(remove).toHaveFocus());
    expect(api.remove).not.toHaveBeenCalled();
  });

  it('removes the row at once and focuses the next Play', async () => {
    serve([message(3), message(2), message(1)]);
    renderPage();
    fireEvent.click(await button(`Delete ${label(2)}`));
    api.list.mockReturnValue(new Promise(() => {})); // the row must leave without the refetch
    await confirm();

    expect(screen.queryByRole('button', { name: `Delete ${label(2)}` })).toBeNull();
    await waitFor(() => expect(screen.getByRole('button', { name: `Play ${label(1)}` })).toHaveFocus());
    expect(toast.success).toHaveBeenCalledWith('Message deleted');
  });

  it.each([
    ['the previous Play after the last row', [message(2), message(1)], 1, `Play ${label(2)}`],
    ['the next Mark when the next audio is unavailable', [message(2), message(1, { audio_available: false })], 2, `Mark ${label(1)} as new`],
  ])('focuses %s', async (_name, rows, deleted, focused) => {
    serve(rows);
    renderPage();
    fireEvent.click(await button(`Delete ${label(deleted)}`));
    await confirm();
    await waitFor(() => expect(screen.getByRole('button', { name: focused })).toHaveFocus());
  });

  it('focuses the heading and shows the empty state after the only message', async () => {
    serve([message(1)]);
    renderPage();
    fireEvent.click(await button(`Delete ${label(1)}`));
    await confirm();

    expect(await screen.findByText('No voicemail messages')).toBeInTheDocument();
    await waitFor(() => expect(screen.getByRole('heading', { level: 1 })).toHaveFocus());
  });

  it('goes to the previous page when the last message of a later page is deleted', async () => {
    let gone = false;
    api.list.mockImplementation(async (number) =>
      number === 1
        ? page([message(2)], {}, { current_page: 1, last_page: gone ? 1 : 2 })
        : page(gone ? [] : [message(1)], {}, { current_page: 2, last_page: gone ? 1 : 2 }),
    );
    api.remove.mockImplementation(async () => {
      gone = true;
      return {} as never;
    });
    renderPage();
    fireEvent.click(await button('Next'));
    fireEvent.click(await button(`Delete ${label(1)}`));
    await confirm();

    expect(await screen.findByText('Page 1 of 1')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: `Play ${label(2)}` })).toBeInTheDocument();
    expect(screen.queryByText('No voicemail messages')).toBeNull();
    await waitFor(() => expect(screen.getByRole('heading', { level: 1 })).toHaveFocus());
  });

  it('stops the playback of the deleted message first', async () => {
    serve([message(1)]);
    renderPage();
    fireEvent.click(await button(`Play ${label(1)}`));
    await button(`Stop playing ${label(1)}`);
    api.remove.mockImplementationOnce(async () => {
      expect(audios[0].pause).toHaveBeenCalled();
      return {} as never;
    });

    fireEvent.click(screen.getByRole('button', { name: `Delete ${label(1)}` }));
    await confirm();

    expect(toast.success).toHaveBeenCalledWith('Message deleted');
  });

  it('keeps the dialog open after a failure, and logs no request data', async () => {
    const logged = vi.spyOn(console, 'error').mockImplementation(() => {}); // ConfirmDialog logs the rejection
    serve([message(1)]);
    api.remove.mockRejectedValue({ ...httpError(500), config: { headers: { Authorization: 'Bearer test-token' } } });
    renderPage();
    fireEvent.click(await button(`Delete ${label(1)}`));
    fireEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Delete' }));

    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Could not delete this message. Try again.'));
    await waitFor(() => expect(logged).toHaveBeenCalled());
    expect(logged.mock.calls).toEqual([['Confirm action failed:', new Error('Voicemail delete failed')]]);
    expect(screen.getByRole('dialog')).toBeInTheDocument();
    logged.mockRestore();
  });

  it('closes and reloads when the message is already gone', async () => {
    serve([message(1)]);
    api.remove.mockRejectedValue(httpError(404));
    renderPage();
    fireEvent.click(await button(`Delete ${label(1)}`));
    api.list.mockResolvedValue(page([]));
    await confirm();

    expect(await screen.findByText('No voicemail messages')).toBeInTheDocument();
    expect(toast.success).not.toHaveBeenCalled();
    expect(toast.error).not.toHaveBeenCalled();
  });
});

describe('the message from the email', () => {
  const card = () => screen.getByRole('heading', { level: 2, name: 'Message from your email' }).closest('div.rounded-lg') as HTMLElement;
  const unavailable =
    'This message is not available. It may have been deleted, or it belongs to a mailbox you cannot open.';

  it('shows it above the list with Play focused and not playing', async () => {
    serve([message(1)]);
    api.get.mockResolvedValue(message(42));
    renderPage('/ui/voicemail?message=42');

    await waitFor(() => expect(document.activeElement).toHaveAttribute('aria-label', `Play ${label(42)}`));
    expect(api.get).toHaveBeenCalledWith(42);
    expect(card()).toContainElement(document.activeElement as HTMLElement);
    expect(card()).toHaveTextContent('+1 (202) 555-0102');
    expect(card()).toHaveTextContent('1005');
    expect(card()).toHaveTextContent('34s');
    expect(card().compareDocumentPosition(await screen.findByRole('table'))).toBe(Node.DOCUMENT_POSITION_FOLLOWING);
    expect(api.audio).not.toHaveBeenCalled();
  });

  it('focuses the heading when the audio is unavailable', async () => {
    serve([]);
    api.get.mockResolvedValue(message(42, { audio_available: false }));
    renderPage('/ui/voicemail?message=42');
    await waitFor(() => expect(screen.getByRole('heading', { level: 2 })).toHaveFocus());
  });

  it.each(['42', 'abc', '../users'])('says the same for a message that cannot be opened (%s)', async (id) => {
    serve([message(1)]);
    api.get.mockRejectedValue(httpError(404));
    renderPage(`/ui/voicemail?message=${id}`);

    expect(await screen.findByRole('alert')).toHaveTextContent(unavailable);
    expect(await button(`Play ${label(1)}`)).toBeEnabled();
    expect(api.get.mock.calls).toEqual(id === '42' ? [[42]] : []);
  });

  it('offers a retry after another failure', async () => {
    serve([]);
    api.get.mockRejectedValueOnce(httpError(500)).mockResolvedValue(message(42));
    renderPage('/ui/voicemail?message=42');

    expect(await screen.findByRole('alert')).toHaveTextContent('Could not load the message from your email.');
    fireEvent.click(screen.getByRole('button', { name: 'Retry' }));
    expect(await button(`Play ${label(42)}`)).toBeInTheDocument();
  });

  it('removes the card and the parameter after deleting it', async () => {
    serve([message(2), message(1)]);
    api.get.mockResolvedValue(message(2));
    renderPage('/ui/voicemail?message=2');
    await screen.findByRole('heading', { level: 2 });

    fireEvent.click(within(card()).getByRole('button', { name: `Delete ${label(2)}` }));
    fireEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Delete' }));

    await waitFor(() => expect(screen.queryByRole('heading', { level: 2 })).toBeNull());
    await waitFor(() => expect(address).toBe('/ui/voicemail'));
    expect(screen.queryByText(unavailable)).toBeNull();
    expect(api.get).toHaveBeenCalledTimes(1); // the deleted message is not asked for again
    await waitFor(() => expect(screen.getByRole('button', { name: `Play ${label(1)}` })).toHaveFocus());
  });
});

describe('keyboard', () => {
  it('reaches the linked card, then each row (play, mark, delete), then the pagination', async () => {
    api.list.mockResolvedValue(page([message(2), message(1)], {}, { last_page: 2 }));
    api.get.mockResolvedValue(message(42));
    const { container } = renderPage('/ui/voicemail?message=42');
    await screen.findByRole('heading', { level: 2 });
    await screen.findByRole('table');

    const order = rowButtons().map((element) => element.getAttribute('aria-label'));
    const buttonsFor = (id: number) => [`Play ${label(id)}`, `Mark ${label(id)} as new`, `Delete ${label(id)}`];
    expect(order).toEqual([...buttonsFor(42), ...buttonsFor(2), ...buttonsFor(1)]);
    expect(rowButtons()[8].compareDocumentPosition(screen.getByRole('button', { name: 'Next' }))).toBe(
      Node.DOCUMENT_POSITION_FOLLOWING,
    );
    // native buttons in document order: Tab follows it, and Enter and Space work
    rowButtons().forEach((element) => expect(element.tagName).toBe('BUTTON'));
    container.querySelectorAll('[tabindex]').forEach((element) => expect(element.getAttribute('tabindex')).not.toMatch(/^[1-9]/));
  });
});
