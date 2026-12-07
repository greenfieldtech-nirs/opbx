import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { WebPhoneConfig } from '@/types/webPhone.types';

const tones = vi.hoisted(() => ({ play: vi.fn(), stop: vi.fn(), playDtmf: vi.fn() }));
vi.mock('@/lib/TonePlayer', () => ({
  TonePlayer: class {
    play = tones.play;
    stop = tones.stop;
    playDtmf = tones.playDtmf;
  },
}));

// The mixer stand-in records what the conference asks of it (the real one is tested on its own).
const mixers = vi.hoisted(() => ({ list: [] as any[] }));
vi.mock('../conferenceMixer', () => ({
  ConferenceMixer: class {
    modes: Record<string, string> = {};
    remotes: Record<string, unknown> = {};
    muted: boolean;
    closed = false;
    tookOver: Record<string, unknown> = {};
    readonly addedStream = { id: 'added-mix' };
    readonly context = { resume: vi.fn(async () => {}) };
    constructor(
      readonly mic: any,
      options: { muted: boolean },
    ) {
      this.muted = options.muted;
      mixers.list.push(this);
    }
    start = vi.fn(async () => true);
    stream = (line: string) => (line === 'added' ? this.addedStream : { id: 'main-mix' });
    takeOver = vi.fn(async (line: string, sender: any) => {
      this.tookOver[line] = sender;
      sender.track = { id: `${line}-mix`, kind: 'audio' };
    });
    setRemote = vi.fn((line: string, track: unknown) => {
      this.remotes[line] = track;
    });
    setModes = vi.fn((modes: Record<string, string>) => Object.assign(this.modes, modes));
    setMuted = vi.fn((muted: boolean) => {
      this.muted = muted;
    });
    close = vi.fn(async () => {
      this.closed = true;
    });
  },
}));

import WebPhone from '../WebPhone';

type Handler = (event?: any) => void;
const emitter = () => {
  const handlers: Record<string, Handler[]> = {};
  const on = (name: string, fn: Handler) => {
    (handlers[name] ??= []).push(fn);
  };
  return { on, emit: (name: string, event?: any) => [...(handlers[name] ?? [])].forEach((fn) => fn(event)) };
};

const track = (id: string) => ({ id, kind: 'audio', enabled: true, readyState: 'live', clone: () => track(`${id}-copy`), stop: vi.fn() });

const makeSession = (user: string, direction: 'incoming' | 'outgoing') => {
  const e = emitter();
  let ended = false;
  const sender = { track: track(`mic-${user}`) as any, dtmf: { canInsertDTMF: true }, replaceTrack: vi.fn() };
  const end = (event: string, payload: any) => {
    if (ended) return;
    ended = true;
    e.emit(event, payload);
  };
  return {
    ...e,
    direction,
    sender,
    remote_identity: { display_name: '', uri: { user, toString: () => `sip:${user}@pbx.test` } },
    _request: { call_id: `cid-${user}@pbx.test` },
    connection: { getSenders: () => [sender], getReceivers: () => [{ track: track(`voice-${user}`) }] },
    confirmed: false,
    isEnded: () => ended,
    answer: vi.fn(),
    hold: vi.fn(),
    mute: vi.fn(),
    unmute: vi.fn(),
    sendDTMF: vi.fn(),
    terminate: vi.fn(function (this: any) {
      end(this.confirmed ? 'ended' : 'failed', { originator: 'local', cause: this.confirmed ? 'Terminated' : 'Canceled' });
    }),
    confirm(this: any) {
      this.confirmed = true;
      e.emit('confirmed');
    },
    remoteHangUp(this: any) {
      end(this.confirmed ? 'ended' : 'failed', { originator: 'remote', cause: this.confirmed ? 'Terminated' : 'Busy' });
    },
  };
};
type Session = ReturnType<typeof makeSession>;

let ua: any;
let placed: { target: string; options: any; session: Session }[];

const config: WebPhoneConfig = {
  sip_username: '1001', sip_password: 'x', sip_domain: 'pbx.test', sip_uri: 'sip:1001@pbx.test',
  display_name: 'Me', wss_server: 'wss://pbx.test', websocket_port: 443, server_path: '/', sip_contact: '1001',
  profile_name: 'p', registration_mode: 'r', country: 'mx',
};

class FakeMediaStream {
  constructor(private readonly tracks: any[] = []) {}
  addTrack(t: any) {
    this.tracks.push(t);
  }
  getTracks() {
    return this.tracks;
  }
  getAudioTracks() {
    return this.tracks;
  }
}

beforeEach(() => {
  Object.values(tones).forEach((fn) => fn.mockClear());
  ua = undefined;
  mixers.list = [];
  placed = [];
  vi.stubGlobal('MediaStream', FakeMediaStream);
  (window as any).JsSIP = {
    WebSocketInterface: class {},
    UA: class {
      constructor() {
        ua = Object.assign(emitter(), {
          start: () => {},
          stop: () => {},
          isConnected: () => true,
          isRegistered: () => true,
          register: vi.fn(),
          unregister: vi.fn(),
          sendOptions: vi.fn(),
          // Like JsSIP: newRTCSession fires inside call(), and the call's eventHandlers are its listeners.
          call: vi.fn((target: string, options: any) => {
            const session = makeSession(target.replace(/^sip:|@.*$/g, ''), 'outgoing');
            Object.entries(options?.eventHandlers ?? {}).forEach(([name, fn]) => session.on(name, fn as Handler));
            placed.push({ target, options, session });
            ua.emit('newRTCSession', { originator: 'local', session });
            return session;
          }),
        });
        return ua;
      }
    },
  };
});

afterEach(() => {
  delete (window as any).JsSIP;
  vi.unstubAllGlobals();
});

async function onCallWithCustomer(): Promise<Session> {
  render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <WebPhone
        configQueryFn={() => Promise.resolve({ data: config } as any)}
        callsLogQueryFn={() => Promise.resolve({ data: [] } as any)}
        directoryQueryFn={() => Promise.resolve({ data: [{ extension_number: '1007', name: 'Bob Target' }] })}
        sessionQueryFn={() => Promise.resolve('sess-default')}
      />
    </QueryClientProvider>,
  );
  await waitFor(() => expect(ua).toBeDefined());
  act(() => ua.emit('registered'));
  // A click-to-call: Cloudonix calls the Web Phone, which answers.
  const customer = makeSession('+525512345678', 'incoming');
  act(() => ua.emit('newRTCSession', { originator: 'remote', session: customer }));
  fireEvent.click(await screen.findByRole('button', { name: 'Answer' }));
  act(() => customer.confirm());
  await screen.findByText('+525512345678');
  return customer;
}

async function addToCall(destination: string): Promise<Session> {
  fireEvent.click(screen.getByRole('button', { name: 'Add call' }));
  const form = screen.getByRole('form', { name: 'Add to the call' });
  fireEvent.change(within(form).getByPlaceholderText('Extension or number'), { target: { value: destination } });
  fireEvent.click(within(form).getByRole('button', { name: 'Call' }));
  await waitFor(() => expect(placed).toHaveLength(1));
  return placed[0].session;
}

const audioElements = () => document.querySelectorAll('audio');

describe('WebPhone conference', () => {
  it('holds the first call in the browser (no re-INVITE) and calls the destination with the mix', async () => {
    const customer = await onCallWithCustomer();
    const third = await addToCall('1007');

    expect(ua.call).toHaveBeenCalledWith('sip:1007@pbx.test', expect.objectContaining({ mediaStream: { id: 'added-mix' } }));
    const mixer = mixers.list[0];
    expect(mixer.tookOver.main).toBe(customer.sender);
    expect(mixer.modes).toEqual({ main: 'hold', added: 'talk' });
    expect(customer.hold).not.toHaveBeenCalled();
    expect((audioElements()[0] as HTMLAudioElement).muted).toBe(true);

    // The phone's own handlers leave the added call alone: still on the first call's screen.
    const view = await screen.findByRole('group', { name: 'Conference' });
    expect(within(view).getByText('On hold')).toBeInTheDocument();
    expect(within(view).getByText('Calling…')).toBeInTheDocument();
    expect(within(view).getByRole('button', { name: 'Merge' })).toBeDisabled();

    act(() => third.emit('progress'));
    expect(within(view).getByText('Ringing…')).toBeInTheDocument();
    expect(tones.play).toHaveBeenCalledWith('ring', 'mx');

    act(() => third.confirm());
    expect(within(view).getByText('Talking')).toBeInTheDocument();
    expect(mixer.remotes.added).toEqual(expect.objectContaining({ id: 'voice-1007' }));

    fireEvent.click(within(view).getByRole('button', { name: 'Merge' }));
    expect(mixer.modes).toEqual({ main: 'mixed', added: 'mixed' });
    expect((audioElements()[0] as HTMLAudioElement).muted).toBe(false);
    expect(await screen.findByText('Conference')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Hang up 1007' })).toBeInTheDocument();
  });

  it('the red button during the consultation ends only the added call', async () => {
    const customer = await onCallWithCustomer();
    const third = await addToCall('1007');
    act(() => third.confirm());

    fireEvent.click(screen.getByRole('button', { name: 'End consultation' }));
    expect(third.terminate).toHaveBeenCalled();
    expect(customer.terminate).not.toHaveBeenCalled();
    await waitFor(() => expect(screen.queryByRole('group', { name: 'Conference' })).not.toBeInTheDocument());
    expect(mixers.list[0].modes.main).toBe('talk');
    expect((audioElements()[0] as HTMLAudioElement).muted).toBe(false);
    expect(screen.getByText('+525512345678')).toBeInTheDocument();
  });

  it('tells the agent when the added party is busy, and comes back to the first call', async () => {
    await onCallWithCustomer();
    const third = await addToCall('5559876543');
    act(() => third.remoteHangUp()); // fails with Busy before answering
    expect(await screen.findByText('5559876543 is busy')).toBeInTheDocument();
    expect(mixers.list[0].modes.main).toBe('talk');
    expect(screen.getByRole('button', { name: 'Hang Up' })).toBeInTheDocument();
  });

  it('hanging up during the conference hangs up everyone, the added call first', async () => {
    const customer = await onCallWithCustomer();
    const third = await addToCall('1007');
    act(() => third.confirm());
    fireEvent.click(screen.getByRole('button', { name: 'Merge' }));

    fireEvent.click(screen.getByRole('button', { name: 'Hang Up' }));
    expect(third.terminate).toHaveBeenCalled();
    expect(customer.terminate).toHaveBeenCalled();
    expect(third.terminate.mock.invocationCallOrder[0]).toBeLessThan(customer.terminate.mock.invocationCallOrder[0]);
    await waitFor(() => expect(screen.queryByRole('group', { name: 'Conference' })).not.toBeInTheDocument());
    expect(mixers.list[0].closed).toBe(true);
    // Back to the dialer: its own Hang Up button is the one left, disabled.
    expect(screen.getByRole('button', { name: 'Hang Up' })).toBeDisabled();
  });

  it('if the first party hangs up, the agent stays on the added call, which becomes the call', async () => {
    const customer = await onCallWithCustomer();
    const third = await addToCall('1007');
    act(() => third.confirm());
    fireEvent.click(screen.getByRole('button', { name: 'Merge' }));

    act(() => customer.remoteHangUp());
    expect(screen.queryByRole('button', { name: 'Call' })).not.toBeInTheDocument(); // the call goes on, no dialer
    expect(await screen.findByText(/you are on the call with 1007/)).toBeInTheDocument();
    expect(screen.queryByRole('group', { name: 'Conference' })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Hang Up' })).toBeInTheDocument();
    expect(mixers.list[0].closed).toBe(false);

    // Hanging up now ends the added call, as the phone's call; the phone goes back to the dialer.
    fireEvent.click(screen.getByRole('button', { name: 'Hang Up' }));
    expect(third.terminate).toHaveBeenCalled();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Hang Up' })).toBeDisabled());
    expect(mixers.list[0].closed).toBe(true);
  });

  it('mute goes through the mixer, so the other two keep hearing each other', async () => {
    const customer = await onCallWithCustomer();
    const third = await addToCall('1007');
    act(() => third.confirm());
    fireEvent.click(screen.getByRole('button', { name: 'Merge' }));

    fireEvent.click(screen.getByRole('button', { name: 'Mute' }));
    expect(mixers.list[0].setMuted).toHaveBeenCalledWith(true);
    expect(customer.mute).not.toHaveBeenCalled();
    expect(screen.getByRole('button', { name: 'Unmute' })).toBeInTheDocument();
  });

  it('a muted agent stays muted when the conference starts', async () => {
    const customer = await onCallWithCustomer();
    fireEvent.click(screen.getByRole('button', { name: 'Mute' }));
    expect(customer.mute).toHaveBeenCalled();
    act(() => customer.emit('muted'));
    await addToCall('1007');
    expect(mixers.list[0].muted).toBe(true);
    expect(mixers.list[0].mic.enabled).toBe(true); // muting is the mixer's job from here on
  });

  it('the keypad sends digits to the added call while it is up', async () => {
    const customer = await onCallWithCustomer();
    const third = await addToCall('8005550100');
    act(() => third.confirm());
    fireEvent.click(screen.getByRole('button', { name: 'Show keypad' }));
    fireEvent.click(screen.getByRole('button', { name: 'Send 3' }));
    expect(third.sendDTMF).toHaveBeenCalledWith('3', { transportType: 'RFC2833' });
    expect(customer.sendDTMF).not.toHaveBeenCalled();
  });

  it('transfer and hold are off while someone is being added', async () => {
    await onCallWithCustomer();
    await addToCall('1007');
    expect(screen.getByRole('button', { name: 'Transfer' })).toBeDisabled();
    expect(screen.getByRole('button', { name: 'Hold' })).toBeDisabled();
    expect(screen.getByRole('button', { name: 'Add call' })).toBeDisabled();
  });

  it('refuses to add the agent\'s own extension', async () => {
    await onCallWithCustomer();
    fireEvent.click(screen.getByRole('button', { name: 'Add call' }));
    const form = screen.getByRole('form', { name: 'Add to the call' });
    fireEvent.change(within(form).getByPlaceholderText('Extension or number'), { target: { value: '1001' } });
    fireEvent.click(within(form).getByRole('button', { name: 'Call' }));
    expect(await within(form).findByText('That is your own extension.')).toBeInTheDocument();
    expect(placed).toHaveLength(0);
  });
});
