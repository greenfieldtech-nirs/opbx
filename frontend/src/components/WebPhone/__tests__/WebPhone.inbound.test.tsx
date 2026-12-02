import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { ComponentProps } from 'react';
import type { WebPhoneConfig } from '@/types/webPhone.types';

// Tone player stand-in: records play/stop so the ringer can be checked.
const tones = vi.hoisted(() => ({ play: vi.fn(), stop: vi.fn(), playDtmf: vi.fn() }));
vi.mock('@/lib/TonePlayer', () => ({
  TonePlayer: class {
    play = tones.play;
    stop = tones.stop;
    playDtmf = tones.playDtmf;
  },
}));

import WebPhone from '../WebPhone';

type Handler = (event?: any) => void;
const emitter = () => {
  const handlers: Record<string, Handler[]> = {};
  const on = (name: string, fn: Handler) => { (handlers[name] ??= []).push(fn); };
  return {
    on,
    once: (name: string, fn: Handler) => {
      const wrapped: Handler = (event) => {
        handlers[name] = handlers[name].filter((h) => h !== wrapped);
        fn(event);
      };
      on(name, wrapped);
    },
    emit: (name: string, event?: any) => [...(handlers[name] ?? [])].forEach((fn) => fn(event)),
  };
};

// Minimal JsSIP: a UA we can drive, and sessions that record answer/terminate.
type FakeUA = ReturnType<typeof emitter> & {
  start: () => void; stop: ReturnType<typeof vi.fn>; call: () => any;
  isConnected: () => boolean; isRegistered: () => boolean;
  register: ReturnType<typeof vi.fn>; unregister: ReturnType<typeof vi.fn>; sendOptions: ReturnType<typeof vi.fn>;
};
let ua: FakeUA;
let uaCount = 0;
let socket: any; // the JsSIP socket the phone created: tests feed it SIP responses
const makeSession = (user: string, displayName = '') => {
  const e = emitter();
  let ended = false;
  const session = {
    ...e,
    remote_identity: { display_name: displayName, uri: { user, toString: () => `sip:${user}@pbx.test` } },
    _request: { call_id: `cid-${user}@pbx.test` },
    isEnded: () => ended,
    answer: vi.fn(),
    terminate: vi.fn(() => { ended = true; e.emit('failed', { cause: 'Rejected' }); }),
    hangUp: () => { ended = true; e.emit('failed', { cause: 'Canceled' }); }, // caller gives up before answer
  };
  return session;
};

const config: WebPhoneConfig = {
  sip_username: '1001', sip_password: 'x', sip_domain: 'pbx.test', sip_uri: 'sip:1001@pbx.test',
  display_name: 'Me', wss_server: 'wss://pbx.test', websocket_port: 443, server_path: '/', sip_contact: '1001',
  profile_name: 'p', registration_mode: 'r', country: 'us',
};

async function renderRegisteredPhone(
  props: Partial<ComponentProps<typeof WebPhone>> = {},
  cfg: WebPhoneConfig = config,
  beforeRegistered?: () => void,
) {
  render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <WebPhone
        configQueryFn={() => Promise.resolve({ data: cfg } as any)}
        callsLogQueryFn={() => Promise.resolve({ data: [] } as any)}
        directoryQueryFn={() => Promise.resolve({ data: [{ extension_number: '1007', name: 'Bob Target' }] })}
        sessionQueryFn={() => Promise.resolve('sess-default')}
        {...props}
      />
    </QueryClientProvider>,
  );
  await waitFor(() => expect(ua).toBeDefined());
  beforeRegistered?.();
  act(() => ua.emit('registered'));
}

const ring = (session: ReturnType<typeof makeSession>) => act(() => ua.emit('newRTCSession', { originator: 'remote', session }));

beforeEach(() => {
  tones.play.mockClear();
  tones.stop.mockClear();
  ua = undefined as any;
  uaCount = 0;
  (window as any).JsSIP = {
    WebSocketInterface: class { constructor() { socket = {}; return socket; } },
    UA: class {
      constructor() {
        uaCount += 1;
        ua = Object.assign(emitter(), {
          start: () => {}, stop: vi.fn(), call: () => makeSession('x'),
          isConnected: () => true, isRegistered: () => true, register: vi.fn(), unregister: vi.fn(), sendOptions: vi.fn(),
        });
        return ua as any;
      }
    },
  };
});

afterEach(() => {
  delete (window as any).JsSIP;
});

describe('WebPhone inbound calls', () => {
  it('rings with the caller shown, and answering stops the ringer', async () => {
    await renderRegisteredPhone();
    const call = makeSession('+15551234567', 'Alice');
    ring(call);

    expect(await screen.findByRole('button', { name: 'Answer' })).toBeInTheDocument();
    expect(screen.getAllByText('Incoming call').length).toBeGreaterThan(0);
    expect(screen.getByText('Alice (+15551234567)')).toBeInTheDocument();
    expect(tones.play).toHaveBeenCalledWith('ring', 'us');

    tones.stop.mockClear();
    fireEvent.click(screen.getByRole('button', { name: 'Answer' }));
    expect(tones.stop).toHaveBeenCalled();
    expect(call.answer).toHaveBeenCalledWith({ mediaConstraints: { audio: true, video: false } });
    expect(screen.queryByRole('button', { name: 'Answer' })).not.toBeInTheDocument();

    // Connected: caller ID first, then the name in the larger font.
    act(() => call.emit('confirmed'));
    const id = await screen.findByText('+15551234567');
    const name = screen.getByText('Alice');
    expect(id.compareDocumentPosition(name) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(name.className).toContain('text-2xl');
  });

  it('shows the caller ID alone, in the larger font, when the call carries no name', async () => {
    await renderRegisteredPhone();
    const call = makeSession('1002');
    ring(call);
    fireEvent.click(await screen.findByRole('button', { name: 'Answer' }));
    act(() => call.emit('confirmed'));

    expect((await screen.findByText('1002')).className).toContain('text-4xl');
  });

  it('stops ringing when the caller hangs up before it is answered', async () => {
    await renderRegisteredPhone();
    const call = makeSession('1002');
    ring(call);
    await screen.findByRole('button', { name: 'Answer' });

    tones.stop.mockClear();
    act(() => call.hangUp());
    expect(tones.stop).toHaveBeenCalled();
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Answer' })).not.toBeInTheDocument());
  });

  it('declining stops the ringer and rejects the call', async () => {
    await renderRegisteredPhone();
    const call = makeSession('1003');
    ring(call);
    await screen.findByRole('button', { name: 'Answer' });

    fireEvent.click(screen.getByRole('button', { name: 'Reject' }));
    expect(tones.stop).toHaveBeenCalled();
    expect(call.terminate).toHaveBeenCalled();
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Answer' })).not.toBeInTheDocument());
  });

  it('answers a second call busy (486) while one is already ringing, leaving the first untouched', async () => {
    await renderRegisteredPhone();
    const first = makeSession('1004');
    ring(first);
    await screen.findByRole('button', { name: 'Answer' });

    tones.play.mockClear();
    const second = makeSession('1005');
    ring(second);

    expect(second.terminate).toHaveBeenCalledWith({ status_code: 486, reason_phrase: 'Busy Here' });
    expect(first.terminate).not.toHaveBeenCalled();
    expect(tones.play).not.toHaveBeenCalled();
    expect(screen.getByText('1004')).toBeInTheDocument(); // still showing (and ringing for) the first caller
  });
});

describe('WebPhone G.722 only', () => {
  const offer = (...formats: string[]) =>
    ['v=0', `m=audio 30000 RTP/SAVPF ${formats.join(' ')}`, 'a=rtpmap:0 PCMU/8000', 'a=rtpmap:9 G722/8000', 'a=rtpmap:101 telephone-event/8000', ''].join('\r\n');
  const invite = (session: ReturnType<typeof makeSession>, sdp: string) =>
    act(() => ua.emit('newRTCSession', { originator: 'remote', session, request: { body: sdp } }));

  it('declines an incoming call that does not offer G.722 with 488, without ringing', async () => {
    await renderRegisteredPhone();
    const call = makeSession('+15551234567');
    invite(call, offer('0', '101'));

    expect(call.terminate).toHaveBeenCalledWith({ status_code: 488, reason_phrase: 'Not Acceptable Here' });
    expect(tones.play).not.toHaveBeenCalled();
    expect(screen.queryByRole('button', { name: 'Answer' })).not.toBeInTheDocument();
  });

  it('rings for an incoming call that offers G.722, and hands the browser only G.722 and DTMF', async () => {
    await renderRegisteredPhone();
    const call = makeSession('+15551234567');
    invite(call, offer('0', '9', '101'));
    expect(await screen.findByRole('button', { name: 'Answer' })).toBeInTheDocument();

    const sdp = { originator: 'remote', type: 'offer', sdp: offer('0', '9', '101') };
    call.emit('sdp', sdp); // JsSIP, just before setRemoteDescription
    expect(sdp.sdp).toContain('m=audio 30000 RTP/SAVPF 9 101\r\n');
    expect(sdp.sdp).not.toContain('PCMU');
  });

  it('sends only G.722 and DTMF in an outgoing call', async () => {
    await renderRegisteredPhone();
    const call = makeSession('1007');
    act(() => ua.emit('newRTCSession', { originator: 'local', session: call }));

    const sdp = { originator: 'local', type: 'offer', sdp: offer('0', '9', '101') };
    call.emit('sdp', sdp); // JsSIP, just before the INVITE goes out
    expect(sdp.sdp).toContain('m=audio 30000 RTP/SAVPF 9 101\r\n');
  });
});

describe('WebPhone registration status', () => {
  const openPanel = () => fireEvent.click(screen.getByRole('button', { name: 'Open Web Phone' }));

  it('badge follows the real registration, including a dropped binding and a lost socket', async () => {
    await renderRegisteredPhone();
    openPanel();
    expect(screen.getByRole('status')).toHaveTextContent('Registered');

    act(() => ua.emit('unregistered'));
    expect(screen.getByRole('status')).toHaveTextContent('Not registered');

    act(() => ua.emit('disconnected'));
    expect(screen.getByRole('status')).toHaveTextContent('Disconnected');

    act(() => ua.emit('connecting'));
    expect(screen.getByRole('status')).toHaveTextContent('Registering…');
    act(() => ua.emit('registered'));
    expect(screen.getByRole('status')).toHaveTextContent('Registered');
  });

  it('does not claim Registered after a call ends while the registration is gone', async () => {
    await renderRegisteredPhone();
    const call = makeSession('1006');
    ring(call);
    await screen.findByRole('button', { name: 'Answer' });

    act(() => ua.emit('unregistered'));
    act(() => call.hangUp());

    await waitFor(() => expect(screen.queryByRole('button', { name: 'Answer' })).not.toBeInTheDocument());
    expect(screen.getByRole('status')).toHaveTextContent('Not registered');
    expect(screen.queryByText('Registered')).not.toBeInTheDocument();
  });

  it('Re-register drops the binding, then registers afresh once it is gone', async () => {
    await renderRegisteredPhone();
    openPanel();

    fireEvent.click(screen.getByRole('button', { name: 'Re-register' }));
    expect(ua.unregister).toHaveBeenCalled();
    expect(ua.register).not.toHaveBeenCalled(); // waits for the un-REGISTER to settle
    expect(screen.getByRole('status')).toHaveTextContent('Registering…');
    expect(screen.getByRole('button', { name: 'Re-register' })).toBeDisabled();

    act(() => ua.emit('unregistered'));
    expect(ua.register).toHaveBeenCalledTimes(1);
    expect(screen.getByRole('status')).toHaveTextContent('Registering…');

    act(() => ua.emit('registered'));
    expect(screen.getByRole('status')).toHaveTextContent('Registered');
  });

  it('Re-register rebuilds the phone when the connection is gone', async () => {
    await renderRegisteredPhone();
    openPanel();
    ua.isConnected = () => false;

    fireEvent.click(screen.getByRole('button', { name: 'Re-register' }));
    await waitFor(() => expect(uaCount).toBe(2));
  });

  it('Re-register is disabled during a call', async () => {
    await renderRegisteredPhone();
    ring(makeSession('1007'));
    await screen.findByRole('button', { name: 'Answer' });
    expect(screen.getByRole('button', { name: 'Re-register' })).toBeDisabled();
  });
});

describe('WebPhone session token', () => {
  it('shows the Cloudonix session token of the connected call, looked up by its SIP Call-ID', async () => {
    const sessionQueryFn = vi.fn().mockResolvedValue('SESS-abc123');
    await renderRegisteredPhone({ sessionQueryFn });
    const call = makeSession('1002', 'Alice');
    ring(call);
    fireEvent.click(await screen.findByRole('button', { name: 'Answer' }));
    expect(sessionQueryFn).not.toHaveBeenCalled();

    act(() => call.emit('confirmed'));

    expect(await screen.findByText('Session: SESS-abc123')).toBeInTheDocument();
    expect(sessionQueryFn).toHaveBeenCalledWith('cid-1002@pbx.test');
  });
});

describe('WebPhone blind transfer', () => {
  async function connectedCall(props: Partial<ComponentProps<typeof WebPhone>> = {}, cfg: WebPhoneConfig = config) {
    await renderRegisteredPhone(props, cfg);
    const call = makeSession('1002', 'Alice');
    ring(call);
    fireEvent.click(await screen.findByRole('button', { name: 'Answer' }));
    act(() => call.emit('confirmed'));
    return call;
  }

  it('transfers the call by its SIP Call-ID, then hangs up and says where it went', async () => {
    const transferFn = vi.fn().mockResolvedValue(undefined);
    const call = await connectedCall({ transferFn });

    fireEvent.click(screen.getByRole('button', { name: 'Transfer' }));
    fireEvent.change(screen.getByLabelText('Transfer to'), { target: { value: '1007' } });
    fireEvent.click(within(screen.getByRole('form', { name: 'Transfer call' })).getByRole('button', { name: 'Transfer' }));

    await waitFor(() => expect(transferFn).toHaveBeenCalledWith('cid-1002@pbx.test', '1007'));
    await waitFor(() => expect(call.terminate).toHaveBeenCalled());
    expect(await screen.findByText('Call transferred to 1007')).toBeInTheDocument();
    // Back on the idle keypad: the in-call controls are gone.
    expect(screen.queryByRole('button', { name: 'Transfer' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Mute' })).not.toBeInTheDocument();
  });

  it('keeps the call and shows the reason when the transfer fails', async () => {
    const transferFn = vi.fn().mockRejectedValue({ response: { data: { message: 'The transfer failed. The call is still connected.' } } });
    const call = await connectedCall({ transferFn });

    fireEvent.click(screen.getByRole('button', { name: 'Transfer' }));
    const form = screen.getByRole('form', { name: 'Transfer call' });
    fireEvent.change(screen.getByLabelText('Transfer to'), { target: { value: '+12025550199' } });
    fireEvent.submit(form);

    expect(await screen.findByRole('alert')).toHaveTextContent('The transfer failed. The call is still connected.');
    expect(call.terminate).not.toHaveBeenCalled();
    expect(screen.getByRole('button', { name: 'Hang Up' })).toBeInTheDocument();
  });

  it('suggests extensions by number or name; picking one fills the field', async () => {
    await connectedCall();
    fireEvent.click(screen.getByRole('button', { name: 'Transfer' }));
    fireEvent.change(screen.getByLabelText('Transfer to'), { target: { value: 'bob' } });

    fireEvent.click(await screen.findByRole('button', { name: /1007\s*Bob Target/ }));
    expect(screen.getByLabelText('Transfer to')).toHaveValue('1007');

    fireEvent.change(screen.getByLabelText('Transfer to'), { target: { value: '9' } });
    expect(screen.queryByRole('button', { name: /Bob Target/ })).not.toBeInTheDocument();
  });

  it('opening Transfer closes the keypad, so typed digits are not sent as DTMF', async () => {
    await connectedCall();
    fireEvent.click(screen.getByRole('button', { name: 'Show keypad' }));
    expect(screen.getByRole('button', { name: 'Send 5' })).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Transfer' }));
    expect(screen.queryByRole('button', { name: 'Send 5' })).not.toBeInTheDocument();
  });

  it('is not offered when the embed snippet disallows transfer', async () => {
    await connectedCall({}, { ...config, transfer_enabled: false });
    expect(screen.getByRole('button', { name: 'Hang Up' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Transfer' })).not.toBeInTheDocument();
  });
});

describe('WebPhone settings behaviour', () => {
  const withSettings = (settings: Partial<NonNullable<WebPhoneConfig['settings']>>): WebPhoneConfig => ({
    ...config,
    settings: { auto_answer: false, keep_alive: true, refresh_on_hangup: true, options_ping: 60, ...settings },
  });
  const fakeTimers = () => vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'setInterval', 'clearInterval'] });
  afterEach(() => vi.useRealTimers());

  it('auto-answers a call that is still ringing after 2 seconds', async () => {
    await renderRegisteredPhone({}, withSettings({ auto_answer: true }));
    fakeTimers();
    const call = makeSession('+15551234567');
    ring(call);

    act(() => vi.advanceTimersByTime(1900));
    expect(call.answer).not.toHaveBeenCalled();
    act(() => vi.advanceTimersByTime(200));
    expect(call.answer).toHaveBeenCalledTimes(1);
  });

  it('does not auto-answer by default', async () => {
    await renderRegisteredPhone({}, withSettings({}));
    fakeTimers();
    const call = makeSession('+15551234567');
    ring(call);

    act(() => vi.advanceTimersByTime(5000));
    expect(call.answer).not.toHaveBeenCalled();
  });

  it('does not auto-answer a call the caller already hung up', async () => {
    await renderRegisteredPhone({}, withSettings({ auto_answer: true }));
    fakeTimers();
    const call = makeSession('+15551234567');
    ring(call);
    act(() => call.hangUp());

    act(() => vi.advanceTimersByTime(3000));
    expect(call.answer).not.toHaveBeenCalled();
  });

  it('keep-alive re-registers every 60 seconds', async () => {
    await renderRegisteredPhone({}, withSettings({ keep_alive: true }), fakeTimers); // the interval starts on registration
    act(() => vi.advanceTimersByTime(60_000));
    act(() => vi.advanceTimersByTime(60_000));
    expect(ua.register).toHaveBeenCalledTimes(2);
  });

  it('does not re-register periodically with keep-alive off', async () => {
    await renderRegisteredPhone({}, withSettings({ keep_alive: false }), fakeTimers);
    act(() => vi.advanceTimersByTime(180_000));
    expect(ua.register).not.toHaveBeenCalled();
  });

  it('re-registers after a call ends when refresh on hangup is on', async () => {
    await renderRegisteredPhone({}, withSettings({ refresh_on_hangup: true, keep_alive: false }));
    const call = makeSession('+15551234567');
    ring(call);
    fireEvent.click(await screen.findByRole('button', { name: 'Answer' }));
    act(() => call.emit('ended'));
    expect(ua.register).toHaveBeenCalledTimes(1);
  });

  it('re-registers after an unanswered call too', async () => {
    await renderRegisteredPhone({}, withSettings({ refresh_on_hangup: true, keep_alive: false }));
    const call = makeSession('+15551234567');
    ring(call);
    await screen.findByRole('button', { name: 'Answer' });
    act(() => call.hangUp()); // 'failed', not 'ended'
    expect(ua.register).toHaveBeenCalledTimes(1);
  });

  describe('within a minute of a successful REGISTER (Cloudonix allows 6 a minute)', () => {
    let now: ReturnType<typeof vi.spyOn>;
    const registerOk = () => socket.ondata('SIP/2.0 200 OK\r\nCall-ID: r1\r\nCSeq: 2 REGISTER\r\nContent-Length: 0\r\n\r\n');
    const missedCall = async () => {
      const call = makeSession('+15551234567');
      ring(call);
      await screen.findByRole('button', { name: 'Answer' });
      act(() => call.hangUp());
    };
    beforeEach(() => { now = vi.spyOn(Date, 'now').mockReturnValue(1_000_000); });
    afterEach(() => now.mockRestore());

    it('skips the after-call re-register, and re-registers once more than 60 seconds have passed', async () => {
      await renderRegisteredPhone({}, withSettings({ refresh_on_hangup: true, keep_alive: false }));
      registerOk();

      for (let i = 0; i < 6; i++) await missedCall(); // six unanswered calls in a row
      now.mockReturnValue(1_060_000); // exactly 60 s later: still too soon
      await missedCall();
      expect(ua.register).not.toHaveBeenCalled();

      now.mockReturnValue(1_060_001);
      await missedCall();
      expect(ua.register).toHaveBeenCalledTimes(1);
    });

    it('Re-register does nothing, and shows nothing', async () => {
      await renderRegisteredPhone({}, withSettings({ keep_alive: false }));
      registerOk();
      fireEvent.click(screen.getByRole('button', { name: 'Open Web Phone' }));

      fireEvent.click(screen.getByRole('button', { name: 'Re-register' }));
      expect(ua.unregister).not.toHaveBeenCalled();
      expect(ua.register).not.toHaveBeenCalled();
      expect(screen.getByRole('status')).toHaveTextContent('Registered');

      now.mockReturnValue(1_060_001);
      fireEvent.click(screen.getByRole('button', { name: 'Re-register' }));
      expect(ua.unregister).toHaveBeenCalledTimes(1);
    });

    it('a silent refresh (keep-alive or JsSIP timer) counts as a successful REGISTER', async () => {
      await renderRegisteredPhone({}, withSettings({ refresh_on_hangup: true, keep_alive: false }));
      now.mockReturnValue(5_000_000);
      registerOk(); // a silent refresh: JsSIP emits no 'registered' for it
      now.mockReturnValue(5_030_000);
      await missedCall();
      expect(ua.register).not.toHaveBeenCalled();
    });
  });

  describe('OPTIONS ping', () => {
    // The 'failed' handler the phone passed with its n-th ping.
    const pingFailed = (n = 0) => ua.sendOptions.mock.calls[n][2].eventHandlers.failed;

    it('pings the SIP domain every 30 seconds when set to 30', async () => {
      await renderRegisteredPhone({}, withSettings({ keep_alive: false, options_ping: 30 }), fakeTimers);
      act(() => vi.advanceTimersByTime(60_000));
      expect(ua.sendOptions).toHaveBeenCalledTimes(2);
      expect(ua.sendOptions.mock.calls[0][0]).toBe('sip:pbx.test');
      expect(ua.register).not.toHaveBeenCalled(); // not a REGISTER
    });

    it('pings every 60 seconds when set to 60', async () => {
      await renderRegisteredPhone({}, withSettings({ keep_alive: false, options_ping: 60 }), fakeTimers);
      act(() => vi.advanceTimersByTime(120_000));
      expect(ua.sendOptions).toHaveBeenCalledTimes(2);
    });

    it('does not ping when off', async () => {
      await renderRegisteredPhone({}, withSettings({ options_ping: 0 }), fakeTimers);
      act(() => vi.advanceTimersByTime(180_000));
      expect(ua.sendOptions).not.toHaveBeenCalled();
    });

    it('reconnects when a ping gets no answer at all', async () => {
      await renderRegisteredPhone({}, withSettings({ keep_alive: false, options_ping: 30 }), fakeTimers);
      act(() => vi.advanceTimersByTime(30_000));
      const first = ua;
      act(() => pingFailed()({ originator: 'system', cause: 'Request Timeout' }));
      expect(first.stop).toHaveBeenCalled(); // the dead connection is torn down at once
      vi.useRealTimers();
      await waitFor(() => expect(uaCount).toBe(2));
    });

    it('treats any SIP reply, even an error, as a live connection', async () => {
      await renderRegisteredPhone({}, withSettings({ keep_alive: false, options_ping: 30 }), fakeTimers);
      act(() => vi.advanceTimersByTime(30_000));
      act(() => pingFailed()({ originator: 'remote', cause: 'Not Found' }));
      expect(ua.stop).not.toHaveBeenCalled();
    });

    it('does not reconnect during a call', async () => {
      await renderRegisteredPhone({}, withSettings({ keep_alive: false, options_ping: 30 }), fakeTimers);
      ring(makeSession('+15551234567'));
      expect(screen.getByRole('button', { name: 'Answer' })).toBeInTheDocument();
      act(() => vi.advanceTimersByTime(30_000));
      act(() => pingFailed()({ originator: 'system', cause: 'Request Timeout' }));
      expect(ua.stop).not.toHaveBeenCalled();
    });
  });

  it('does not re-register after a call with refresh on hangup off', async () => {
    await renderRegisteredPhone({}, withSettings({ refresh_on_hangup: false, keep_alive: false }));
    const call = makeSession('+15551234567');
    ring(call);
    fireEvent.click(await screen.findByRole('button', { name: 'Answer' }));
    act(() => call.emit('ended'));
    expect(ua.register).not.toHaveBeenCalled();
  });
});
