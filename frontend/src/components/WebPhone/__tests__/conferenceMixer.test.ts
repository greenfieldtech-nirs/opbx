import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ConferenceMixer } from '../conferenceMixer';

// A Web Audio graph that only records connections, enough to check what each call is sent.
class FakeNode {
  readonly connections = new Set<FakeNode>();
  connect(node: FakeNode) {
    this.connections.add(node);
    return node;
  }
  disconnect(node?: FakeNode) {
    if (node) this.connections.delete(node);
    else this.connections.clear();
  }
}

let trackId = 0;
class FakeTrack {
  readonly id = `t${++trackId}`;
  readonly kind = 'audio';
  enabled = true;
  readyState: 'live' | 'ended' = 'live';
  stop = vi.fn(() => {
    this.readyState = 'ended';
  });
  clone = () => new FakeTrack();
}

class FakeMediaStream {
  constructor(private readonly tracks: FakeTrack[] = []) {}
  getAudioTracks() {
    return this.tracks;
  }
  getTracks() {
    return this.tracks;
  }
}

class FakeGain extends FakeNode {
  readonly gain = {
    value: 1,
    setTargetAtTime: vi.fn((value: number) => {
      this.gain.value = value;
    }),
  };
}
class FakeShaper extends FakeNode {
  curve: Float32Array | null = null;
  oversample = 'none';
}
class FakeDestination extends FakeNode {
  readonly track = new FakeTrack();
  readonly stream = new FakeMediaStream([this.track]);
  channelCount = 2;
  channelCountMode = 'max';
}
class FakeSource extends FakeNode {
  constructor(readonly track: FakeTrack) {
    super();
  }
}
class FakeBufferSource extends FakeNode {
  buffer: unknown = null;
  loop = false;
  start = vi.fn();
  stop = vi.fn();
}

class FakeContext {
  state: 'running' | 'suspended' | 'closed' = 'running';
  currentTime = 0;
  sampleRate = 8000;
  readonly gains: FakeGain[] = [];
  readonly destinations: FakeDestination[] = [];
  readonly sources: FakeSource[] = [];
  readonly holdTones: FakeBufferSource[] = [];
  private readonly listeners = new Set<() => void>();
  resume = vi.fn(async () => {});
  close = vi.fn(async () => {
    this.state = 'closed';
  });
  createGain() {
    const node = new FakeGain();
    this.gains.push(node);
    return node;
  }
  createWaveShaper() {
    return new FakeShaper();
  }
  createMediaStreamDestination() {
    const node = new FakeDestination();
    this.destinations.push(node);
    return node;
  }
  createMediaStreamSource(stream: FakeMediaStream) {
    const node = new FakeSource(stream.getAudioTracks()[0]);
    this.sources.push(node);
    return node;
  }
  createBufferSource() {
    const node = new FakeBufferSource();
    this.holdTones.push(node);
    return node;
  }
  createBuffer(_channels: number, length: number) {
    const data = new Float32Array(length);
    return { getChannelData: () => data };
  }
  addEventListener(_type: string, listener: () => void) {
    this.listeners.add(listener);
  }
  removeEventListener(_type: string, listener: () => void) {
    this.listeners.delete(listener);
  }
  changeState(state: FakeContext['state']) {
    this.state = state;
    this.listeners.forEach((l) => l());
  }
}

const sender = (track: FakeTrack) => {
  const s = {
    track: track as FakeTrack | null,
    replaceTrack: vi.fn(async (next: FakeTrack | null) => {
      s.track = next;
    }),
  };
  return s;
};

let context: FakeContext;
const build = (options: { muted?: boolean } = {}) => {
  const mic = new FakeTrack();
  const mixer = new ConferenceMixer(mic as any, { ...options, createContext: () => context as any });
  // Creation order in the mixer: mic level, then each line's sum; outputs: main, then added.
  const [micLevel, mainSum, addedSum] = context.gains;
  const [mainOut, addedOut] = context.destinations;
  const holdTone = context.holdTones[0];
  return { mixer, mic, micLevel, mainSum, addedSum, mainOut, addedOut, holdTone };
};
const sourceOf = (track: FakeTrack) => context.sources.filter((s) => s.track === track).at(-1)!;
const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

beforeEach(() => {
  context = new FakeContext();
  vi.stubGlobal('MediaStream', FakeMediaStream);
});

afterEach(() => {
  vi.unstubAllGlobals();
  vi.useRealTimers();
});

describe('ConferenceMixer', () => {
  it('consulting: the held call gets only the hold tone, the added call only the agent', () => {
    const { mixer, micLevel, mainSum, addedSum, holdTone } = build();
    const customer = new FakeTrack();
    mixer.setRemote('main', customer as any);
    mixer.setModes({ main: 'hold', added: 'talk' });

    expect(holdTone.connections.has(mainSum)).toBe(true);
    expect(micLevel.connections.has(mainSum)).toBe(false);
    expect(micLevel.connections.has(addedSum)).toBe(true);
    expect(sourceOf(customer).connections.has(addedSum)).toBe(false); // the added party does not hear the held one
  });

  it('joined: each call gets the agent and the other party, never its own party', () => {
    const { mixer, micLevel, mainSum, addedSum, holdTone } = build();
    const customer = new FakeTrack();
    const third = new FakeTrack();
    mixer.setRemote('main', customer as any);
    mixer.setRemote('added', third as any);
    mixer.setModes({ main: 'mixed', added: 'mixed' });

    expect(micLevel.connections.has(mainSum) && micLevel.connections.has(addedSum)).toBe(true);
    expect(sourceOf(third).connections.has(mainSum)).toBe(true);
    expect(sourceOf(customer).connections.has(addedSum)).toBe(true);
    expect(sourceOf(customer).connections.has(mainSum)).toBe(false);
    expect(sourceOf(third).connections.has(addedSum)).toBe(false);
    expect(holdTone.connections.size).toBe(0);

    // The added party leaves: back to talking with the first party only.
    mixer.setRemote('added', null);
    mixer.setModes({ main: 'talk', added: 'talk' });
    expect(micLevel.connections.has(mainSum)).toBe(true);
    expect(sourceOf(customer).connections.has(addedSum)).toBe(false);
  });

  it('takes a call over without renegotiation and puts its track back on close', async () => {
    const { mixer, mic, mainOut } = build();
    const own = new FakeTrack();
    const main = sender(own);
    await mixer.takeOver('main', main as any);
    expect(main.replaceTrack).toHaveBeenCalledWith(mainOut.track);
    expect(main.track).toBe(mainOut.track);

    await mixer.close();
    expect(main.track).toBe(own);
    expect(mic.stop).toHaveBeenCalled();
    expect(mainOut.track.stop).toHaveBeenCalled();
    expect(context.close).toHaveBeenCalled();
  });

  it('does not touch a call that ended (its sender is dropped with its party)', async () => {
    const { mixer } = build();
    const main = sender(new FakeTrack());
    await mixer.takeOver('main', main as any);
    mixer.setRemote('main', null);
    main.replaceTrack.mockClear();
    await mixer.close();
    expect(main.replaceTrack).not.toHaveBeenCalled();
  });

  it('mutes the agent through the mic level', () => {
    const { mixer, micLevel } = build();
    expect(micLevel.gain.value).toBe(1);
    mixer.setMuted(true);
    expect(micLevel.gain.value).toBe(0);
    mixer.setMuted(false);
    expect(micLevel.gain.value).toBe(1);
  });

  it('sends mono, limited audio', () => {
    const { mainOut, mainSum } = build();
    expect(mainOut.channelCount).toBe(1);
    expect(mainOut.channelCountMode).toBe('explicit');
    expect(mainSum.gain.value).toBe(0.5); // halved for the limiter, which doubles it back
  });

  it('start() reports an audio context that does not run', async () => {
    vi.useFakeTimers();
    context.state = 'suspended';
    const { mixer } = build();
    const started = mixer.start();
    await vi.advanceTimersByTimeAsync(2500);
    await expect(started).resolves.toBe(false);
    expect(context.resume).toHaveBeenCalled();
  });

  it('if the audio stops, talking calls get the plain microphone and a held call stays silent', async () => {
    const { mixer, mic, mainOut, addedOut } = build({ muted: true });
    const own = new FakeTrack();
    const main = sender(own);
    const added = sender(addedOut.track);
    mixer.setModes({ main: 'hold', added: 'talk' });
    await mixer.takeOver('main', main as any);
    await mixer.takeOver('added', added as any);

    context.changeState('suspended');
    await flush();
    expect(main.track).toBe(mainOut.track); // on hold: keeps the (now silent) mix
    expect(added.track).toBe(mic);
    expect(mic.enabled).toBe(false); // muted stays muted

    context.changeState('running');
    await flush();
    expect(added.track).toBe(addedOut.track);
    expect(mic.enabled).toBe(true);
  });
});
