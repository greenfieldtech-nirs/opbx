/**
 * Three-way calling mixed in the browser: Cloudonix only sees two ordinary calls. Each call is sent the
 * agent's microphone and, once the calls are joined, the voice of the other call's party (never its own),
 * so everyone hears the other two. Tracks are swapped with RTCRtpSender.replaceTrack, which needs no
 * re-INVITE (a re-INVITE on a call the Web Phone received is what Cloudonix fails on, see Hold).
 */

export type ConferenceLine = 'main' | 'added';
/** talk: the agent only; hold: a soft tone, nothing else; mixed: the agent and the other line's party. */
export type LineMode = 'talk' | 'hold' | 'mixed';

const LINES: ConferenceLine[] = ['main', 'added'];
const other = (line: ConferenceLine): ConferenceLine => (line === 'main' ? 'added' : 'main');

// A held party hears two short soft beeps every few seconds, so the line does not sound dead.
const HOLD_TONE_PERIOD_S = 6;
const HOLD_TONE_HZ = 480;
const HOLD_TONE_LEVEL = 0.06;
const BEEP_S = 0.15;

// The audio context has to be running before the mixer takes a call's audio, or the call would go silent.
const START_TIMEOUT_MS = 2000;

// Soft limiter for each line's sum (the agent and a party can add up past full scale): unchanged up to
// 0.7, then bends toward 1 so nothing clips. The shaper's input is the sum halved (its domain is -1..1),
// so the curve doubles it back: x = 2u.
const LIMIT_FROM = 0.7;
const SOFT_LIMIT = (() => {
  const n = 4097;
  const curve = new Float32Array(n);
  for (let i = 0; i < n; i++) {
    const x = (4 * i) / (n - 1) - 2; // -2..2
    const a = Math.abs(x);
    curve[i] = a <= LIMIT_FROM ? x : Math.sign(x) * (LIMIT_FROM + (1 - LIMIT_FROM) * Math.tanh((a - LIMIT_FROM) / (1 - LIMIT_FROM)));
  }
  return curve;
})();

interface Line {
  sum: GainNode; // everything this line's party hears, halved for the limiter
  out: MediaStreamAudioDestinationNode;
  mode: LineMode;
  remote: MediaStreamAudioSourceNode | null;
  sender: RTCRtpSender | null;
  original: MediaStreamTrack | null; // the sender's own track, put back if the mixer has to step aside
}

export interface ConferenceMixerOptions {
  muted?: boolean;
  createContext?: () => AudioContext;
}

export class ConferenceMixer {
  readonly context: AudioContext;
  private readonly micSource: MediaStreamAudioSourceNode;
  private readonly micLevel: GainNode;
  private readonly holdTone: AudioBufferSourceNode;
  private readonly lines: Record<ConferenceLine, Line>;
  private muted: boolean;
  private closed = false;
  private stepAside = false;
  private queue: Promise<void> = Promise.resolve();

  /** Takes the microphone track over: it is stopped by close(). */
  constructor(
    private readonly mic: MediaStreamTrack,
    options: ConferenceMixerOptions = {},
  ) {
    this.muted = options.muted ?? false;
    const context = (options.createContext ?? (() => new AudioContext()))();
    this.context = context;

    this.micSource = context.createMediaStreamSource(new MediaStream([mic]));
    this.micLevel = context.createGain();
    this.micSource.connect(this.micLevel);
    this.applyLevel();

    this.holdTone = context.createBufferSource();
    this.holdTone.buffer = holdToneBuffer(context);
    this.holdTone.loop = true;
    this.holdTone.start();

    const line = (): Line => {
      const sum = context.createGain();
      sum.gain.value = 0.5;
      const limiter = context.createWaveShaper();
      limiter.curve = SOFT_LIMIT;
      limiter.oversample = '2x';
      const out = monoDestination(context);
      sum.connect(limiter).connect(out);
      return { sum, out, mode: 'talk', remote: null, sender: null, original: null };
    };
    this.lines = { main: line(), added: line() };
    this.rewire();

    context.addEventListener('statechange', this.onStateChange);
  }

  /** Starts the audio context; false if it does not run (the calls must then keep their own tracks). */
  async start(): Promise<boolean> {
    if (this.context.state !== 'running') {
      await Promise.race([
        this.context.resume().catch(() => undefined),
        new Promise((resolve) => setTimeout(resolve, START_TIMEOUT_MS)),
      ]);
    }
    return this.context.state === 'running';
  }

  /** What a line's party is sent. */
  track(line: ConferenceLine): MediaStreamTrack {
    return this.lines[line].out.stream.getAudioTracks()[0];
  }

  stream(line: ConferenceLine): MediaStream {
    return this.lines[line].out.stream;
  }

  /** Sends a line's mix on a call in place of its own track (no renegotiation). */
  takeOver(line: ConferenceLine, sender: RTCRtpSender): Promise<void> {
    return this.run(async () => {
      const state = this.lines[line];
      const mine = this.track(line);
      if (sender.track !== mine) state.original = sender.track;
      state.sender = sender;
      if (!this.stepAside && sender.track !== mine) await sender.replaceTrack(mine);
    });
  }

  /** The party of a line (null once it has left). */
  setRemote(line: ConferenceLine, track: MediaStreamTrack | null): void {
    const state = this.lines[line];
    state.remote?.disconnect();
    state.remote = track && !this.closed ? this.context.createMediaStreamSource(new MediaStream([track])) : null;
    if (!track) state.sender = null; // that call is over
    this.rewire();
  }

  setModes(modes: Partial<Record<ConferenceLine, LineMode>>): void {
    for (const line of LINES) {
      const mode = modes[line];
      if (mode) this.lines[line].mode = mode;
    }
    this.rewire();
  }

  mode(line: ConferenceLine): LineMode {
    return this.lines[line].mode;
  }

  setMuted(muted: boolean): void {
    this.muted = muted;
    this.applyLevel();
  }

  /** Puts the calls' own tracks back (where the calls still exist) and releases the audio. */
  close(): Promise<void> {
    if (this.closed) return this.queue;
    this.closed = true;
    this.context.removeEventListener('statechange', this.onStateChange);
    return this.run(async () => {
      for (const line of LINES) {
        const { sender, original } = this.lines[line];
        if (sender && original?.readyState === 'live' && sender.track === this.track(line)) {
          await sender.replaceTrack(original).catch(() => undefined); // the call may be gone already
        }
      }
      try {
        this.holdTone.stop();
      } catch {
        // never started
      }
      for (const node of [this.micSource, this.micLevel, this.holdTone, ...LINES.map((l) => this.lines[l].sum)]) {
        node.disconnect();
      }
      for (const line of LINES) this.lines[line].remote?.disconnect();
      for (const dest of [this.lines.main.out, this.lines.added.out]) {
        dest.stream.getTracks().forEach((t) => t.stop());
      }
      this.mic.stop();
      await this.context.close().catch(() => undefined);
    });
  }

  private applyLevel(): void {
    const value = this.muted ? 0 : 1;
    this.micLevel.gain.setTargetAtTime(value, this.context.currentTime, 0.02);
  }

  private rewire(): void {
    if (this.closed) return;
    this.micLevel.disconnect();
    this.holdTone.disconnect();
    for (const line of LINES) this.lines[line].remote?.disconnect();

    for (const line of LINES) {
      const state = this.lines[line];
      const peer = this.lines[other(line)];
      if (state.mode === 'hold') {
        this.holdTone.connect(state.sum);
      } else {
        this.micLevel.connect(state.sum);
      }
      if (state.mode === 'mixed' && peer.mode === 'mixed') peer.remote?.connect(state.sum);
    }
  }

  // If the audio context stops, the mixed tracks go silent: the calls that are talking get the plain
  // microphone back (a held call stays silent) until it runs again.
  private readonly onStateChange = () => {
    if (this.closed) return;
    if (this.context.state === 'running') {
      void this.run(() => this.useMix());
    } else {
      void this.context.resume().catch(() => undefined);
      void this.run(() => this.usePlainMic());
    }
  };

  private async usePlainMic(): Promise<void> {
    if (this.stepAside) return;
    this.stepAside = true;
    for (const line of LINES) {
      const { sender, original, mode } = this.lines[line];
      if (!sender || mode === 'hold' || sender.track !== this.track(line)) continue;
      const plain = original?.readyState === 'live' ? original : this.mic;
      plain.enabled = !this.muted;
      await sender.replaceTrack(plain).catch(() => undefined);
    }
  }

  private async useMix(): Promise<void> {
    if (!this.stepAside) return;
    this.stepAside = false;
    this.mic.enabled = true;
    for (const line of LINES) {
      const { sender } = this.lines[line];
      const mine = this.track(line);
      if (sender && sender.track !== mine) await sender.replaceTrack(mine).catch(() => undefined);
    }
  }

  private run(op: () => Promise<void>): Promise<void> {
    this.queue = this.queue.then(op).catch((error) => console.error('[WebPhone] Conference audio:', error));
    return this.queue;
  }
}

function monoDestination(context: AudioContext): MediaStreamAudioDestinationNode {
  const dest = context.createMediaStreamDestination();
  dest.channelCount = 1;
  dest.channelCountMode = 'explicit';
  return dest;
}

// One period of the hold tone: two beeps at the start, then silence; the source loops it.
function holdToneBuffer(context: AudioContext): AudioBuffer {
  const rate = context.sampleRate;
  const buffer = context.createBuffer(1, Math.round(HOLD_TONE_PERIOD_S * rate), rate);
  const data = buffer.getChannelData(0);
  const beep = Math.round(BEEP_S * rate);
  const ramp = Math.round(0.01 * rate); // 10 ms fades, no clicks
  for (const start of [0, 2 * beep]) {
    for (let i = 0; i < beep; i++) {
      const fade = Math.min(1, i / ramp, (beep - 1 - i) / ramp);
      data[start + i] = HOLD_TONE_LEVEL * fade * Math.sin((2 * Math.PI * HOLD_TONE_HZ * i) / rate);
    }
  }
  return buffer;
}
