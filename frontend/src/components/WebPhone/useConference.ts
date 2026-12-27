import { useCallback, useRef, useState, type MutableRefObject, type RefObject } from 'react';
import type { TonePlayer } from '@/lib/TonePlayer';
import { ConferenceMixer, type ConferenceMixerOptions } from './conferenceMixer';
import { isLive } from './incomingCall';

/**
 * Conference from the Web Phone: during a call the agent calls someone else (the first party is on hold,
 * in the browser only), talks to them, then joins the two calls. Both are ordinary calls for Cloudonix and
 * OPBX (routing, caller ID, recording and billing as usual); the browser mixes the audio (ConferenceMixer).
 *
 * idle -> consult (the added call rings / is answered; the first party is on hold) -> joined.
 * The added call ending brings back the first party; the first party ending leaves the agent on the added
 * call, which then becomes the phone's call.
 *
 * Attended transfer: the server joins the two parties and the agent's legs end; while it runs, a leg
 * ending is not a party leaving.
 */

export type ConferencePhase = 'idle' | 'consult' | 'joined';
export type PartyState = 'calling' | 'ringing' | 'connected';

export interface ConferenceState {
  phase: ConferencePhase;
  /** The party being added (consult) or in the conference (joined). */
  party: { label: string; state: PartyState } | null;
  /** What just happened to the added call, shown under the call until the next action. */
  notice: string | null;
  /** The mixer sends the agent's audio: mute goes through it until the call is over. */
  mixing: boolean;
  /** An attended transfer is joining the two parties; the agent is about to leave both calls. */
  transferring: boolean;
}

const IDLE: ConferenceState = { phase: 'idle', party: null, notice: null, mixing: false, transferring: false };

export interface ConferenceOptions {
  uaRef: MutableRefObject<any>;
  sessionRef: MutableRefObject<any>;
  /** Plays the first party (muted while it is on hold). */
  audioRef: RefObject<HTMLAudioElement | null>;
  /** Plays the added party until it becomes the call. */
  addedAudioRef: RefObject<HTMLAudioElement | null>;
  sipDomain?: string;
  country: string;
  muted: boolean;
  tones: () => TonePlayer;
  /** The first party left with the added call up: that call is now the phone's call. */
  onPromote: (session: any, label: string) => void;
  createMixer?: (mic: MediaStreamTrack, options: ConferenceMixerOptions) => ConferenceMixer;
}

function audioSender(session: any): RTCRtpSender | null {
  try {
    return session?.connection?.getSenders().find((s: RTCRtpSender) => s.track?.kind === 'audio') ?? null;
  } catch {
    return null;
  }
}

function remoteTrack(session: any): MediaStreamTrack | null {
  try {
    const receiver = session?.connection?.getReceivers().find((r: RTCRtpReceiver) => r.track?.kind === 'audio');
    return receiver?.track ?? null;
  } catch {
    return null;
  }
}

/** What to tell the agent when the added call ends before or after it was answered. */
export function addedCallNotice(label: string, cause: string | undefined, answered: boolean): string | null {
  if (answered) return `${label} left the call`;
  switch (cause) {
    case 'Canceled':
      return null; // the agent cancelled it
    case 'Busy':
      return `${label} is busy`;
    case 'Rejected':
      return `${label} declined the call`;
    case 'No Answer':
    case 'Request Timeout':
    case 'Unavailable':
      return `${label} did not answer`;
    case 'Not Found':
    case 'Address Incomplete':
      return `${label} could not be reached`;
    default:
      return `The call to ${label} failed${cause ? ` (${cause})` : ''}`;
  }
}

export function useConference(options: ConferenceOptions) {
  const optsRef = useRef(options);
  optsRef.current = options;

  const [state, setState] = useState<ConferenceState>(IDLE);
  const stateRef = useRef(state);
  const update = useCallback((patch: Partial<ConferenceState>) => {
    stateRef.current = { ...stateRef.current, ...patch };
    setState(stateRef.current);
  }, []);

  const mixerRef = useRef<ConferenceMixer | null>(null);
  const addedRef = useRef<any>(null); // the added call, until it ends or becomes the phone's call
  const promotedRef = useRef<any>(null); // the added call once it is the phone's call
  const dialingRef = useRef(false);
  const transferringRef = useRef(false);
  const goneDuringTransferRef = useRef(false); // the added call ended while the transfer ran

  const closeMixer = useCallback(() => {
    const mixer = mixerRef.current;
    mixerRef.current = null;
    if (mixer) void mixer.close();
  }, []);

  /** The call is over: drop the added call, the mixer and the conference state. */
  const reset = useCallback(() => {
    const added = addedRef.current;
    addedRef.current = null;
    promotedRef.current = null;
    transferringRef.current = false;
    goneDuringTransferRef.current = false;
    if (isLive(added)) {
      try {
        added.terminate();
      } catch (error) {
        console.error('[WebPhone] Ending the added call failed:', error);
      }
    }
    closeMixer();
    const { audioRef, addedAudioRef } = optsRef.current;
    if (addedAudioRef.current) addedAudioRef.current.srcObject = null;
    if (audioRef.current) audioRef.current.muted = false;
    if (stateRef.current !== IDLE) {
      stateRef.current = IDLE;
      setState(IDLE);
    }
  }, [closeMixer]);

  const addedEnded = useCallback(
    (session: any, notice: string | null) => {
      if (session === promotedRef.current) {
        // It was the phone's call: its own handlers end it; only the mixer is left to release.
        promotedRef.current = null;
        closeMixer();
        update({ mixing: false });
        return;
      }
      if (session !== addedRef.current) return;
      addedRef.current = null;
      const { audioRef, addedAudioRef, sessionRef, tones } = optsRef.current;
      tones().stop();
      if (addedAudioRef.current) addedAudioRef.current.srcObject = null;
      const mixer = mixerRef.current;
      mixer?.setRemote('added', null);
      if (transferringRef.current) {
        // Moved by the transfer: what comes next depends on how the transfer ends.
        goneDuringTransferRef.current = true;
        return;
      }
      if (isLive(sessionRef.current)) {
        mixer?.setModes({ main: 'talk', added: 'talk' }); // back with the first party
        if (audioRef.current) audioRef.current.muted = false;
      }
      update({ phase: 'idle', party: null, notice });
    },
    [closeMixer, update],
  );

  /** Puts the call on hold (in the browser) and calls the destination. Rejects when it could not. */
  const start = useCallback(
    async (destination: string) => {
      const { uaRef, sessionRef, audioRef, sipDomain, country, muted, tones } = optsRef.current;
      const main = sessionRef.current;
      if (!uaRef.current || !sipDomain || !isLive(main)) throw new Error('There is no call to add someone to.');
      if (addedRef.current) throw new Error('Someone is already being added to this call.');

      let mixer = mixerRef.current;
      if (!mixer) {
        const { createMixer } = optsRef.current;
        let created: ConferenceMixer | null = null;
        try {
          const sender = audioSender(main);
          const mic = sender?.track;
          if (!sender || !mic) throw new Error('This call has no audio to share.');
          const own = mic.clone(); // the call's track may be stopped when that call ends
          own.enabled = true; // muting goes through the mixer
          created = (createMixer ?? ((track, opts) => new ConferenceMixer(track, opts)))(own, { muted });
          created.setRemote('main', remoteTrack(main));
          created.setModes({ main: 'hold', added: 'talk' });
          if (!(await created.start())) throw new Error('The browser did not start the audio for the conference.');
          if (!isLive(main)) throw new Error('The call has ended.');
          await created.takeOver('main', sender);
        } catch (error) {
          if (created) await created.close();
          throw error;
        }
        mixerRef.current = mixer = created;
        update({ mixing: true });
      } else {
        mixer.setModes({ main: 'hold', added: 'talk' });
      }
      if (audioRef.current) audioRef.current.muted = true; // the first party is on hold

      const target = destination.includes('@') ? `sip:${destination}` : `sip:${destination}@${sipDomain}`;
      const holder: { session: any } = { session: null };
      const mine = () => holder.session !== null && (holder.session === addedRef.current || holder.session === promotedRef.current);
      let answered = false;
      let session: any;
      dialingRef.current = true;
      try {
        session = uaRef.current.call(target, {
          mediaStream: mixer.stream('added'),
          eventHandlers: {
            progress: () => {
              if (!mine() || answered) return;
              tones().play('ring', country);
              if (holder.session === addedRef.current) update({ party: { label: destination, state: 'ringing' } });
            },
            confirmed: () => {
              if (!mine()) return;
              answered = true;
              tones().stop();
              const current = mixerRef.current;
              const sender = audioSender(holder.session);
              if (current && sender) void current.takeOver('added', sender);
              const track = remoteTrack(holder.session);
              current?.setRemote('added', track);
              if (holder.session === promotedRef.current) return; // the phone plays it as its own call
              const { addedAudioRef } = optsRef.current;
              if (addedAudioRef.current && track) addedAudioRef.current.srcObject = new MediaStream([track]);
              update({ party: { label: destination, state: 'connected' } });
            },
            // No notice when the agent hung up or cancelled it.
            ended: (event: any) => {
              const notice = event?.originator === 'local' ? null : addedCallNotice(destination, undefined, true);
              addedEnded(holder.session, notice);
            },
            failed: (event: any) => {
              const notice = event?.originator === 'local' ? null : addedCallNotice(destination, event?.cause, answered);
              addedEnded(holder.session, notice);
            },
          },
        });
      } catch (error) {
        mixer.setModes({ main: 'talk' });
        if (audioRef.current) audioRef.current.muted = false;
        throw error;
      } finally {
        dialingRef.current = false;
      }
      if (!isLive(session)) {
        mixer.setModes({ main: 'talk' });
        if (audioRef.current) audioRef.current.muted = false;
        throw new Error(`The call to ${destination} could not be placed.`);
      }
      holder.session = session;
      addedRef.current = session;
      update({ phase: 'consult', party: { label: destination, state: 'calling' }, notice: null });
    },
    [addedEnded, update],
  );

  /** Joins the two calls: everyone hears everyone. */
  const merge = useCallback(() => {
    const mixer = mixerRef.current;
    const current = stateRef.current;
    if (!mixer || current.phase !== 'consult' || current.party?.state !== 'connected') return;
    void mixer.context.resume().catch(() => undefined);
    mixer.setModes({ main: 'mixed', added: 'mixed' });
    const { audioRef } = optsRef.current;
    if (audioRef.current) audioRef.current.muted = false;
    update({ phase: 'joined', notice: null });
  }, [update]);

  /** Hangs up the added call (cancels it while it rings); the first party comes back. */
  const endAdded = useCallback(() => {
    const added = addedRef.current;
    if (!isLive(added)) return;
    try {
      added.terminate();
    } catch (error) {
      console.error('[WebPhone] Ending the added call failed:', error);
    }
  }, []);

  /** Hangs up the first party; the agent stays on the added call. */
  const endMain = useCallback(() => {
    const main = optsRef.current.sessionRef.current;
    if (!isLive(main) || !isLive(addedRef.current)) return;
    try {
      main.terminate();
    } catch (error) {
      console.error('[WebPhone] Ending the first call failed:', error);
    }
  }, []);

  /**
   * From the phone's own ended/failed handlers. True when the added call takes over as the phone's call
   * (the phone must then not reset).
   */
  const handleMainEnded = useCallback(
    (session: any): boolean => {
      const added = addedRef.current;
      if (transferringRef.current || !isLive(added) || session === added) return false;
      const label = stateRef.current.party?.label ?? '';
      addedRef.current = null;
      promotedRef.current = added;
      const mixer = mixerRef.current;
      mixer?.setRemote('main', null);
      mixer?.setModes({ main: 'hold', added: 'talk' });
      const { audioRef, addedAudioRef, onPromote } = optsRef.current;
      if (audioRef.current) {
        audioRef.current.srcObject = addedAudioRef.current?.srcObject ?? null;
        audioRef.current.muted = false;
      }
      if (addedAudioRef.current) addedAudioRef.current.srcObject = null;
      update({ phase: 'idle', party: null, notice: `The other party hung up; you are on the call with ${label}` });
      onPromote(added, label);
      return true;
    },
    [update],
  );

  /**
   * Attended transfer: `complete` asks the server to join the two parties. False when it failed: the
   * notice says why and the agent keeps the calls still up.
   */
  const transfer = useCallback(
    async (complete: () => Promise<void>): Promise<boolean> => {
      const current = stateRef.current;
      if (transferringRef.current || current.phase === 'idle' || current.party?.state !== 'connected') return false;
      transferringRef.current = true;
      goneDuringTransferRef.current = false;
      update({ transferring: true, notice: null });
      try {
        await complete();
        return true;
      } catch (error) {
        transferringRef.current = false;
        const notice = error instanceof Error && error.message ? error.message : 'The transfer could not be completed.';
        if (goneDuringTransferRef.current) {
          goneDuringTransferRef.current = false;
          const { audioRef, sessionRef } = optsRef.current;
          if (isLive(sessionRef.current)) {
            mixerRef.current?.setModes({ main: 'talk', added: 'talk' }); // back with the first party
            if (audioRef.current) audioRef.current.muted = false;
          }
          update({ phase: 'idle', party: null, transferring: false, notice });
        } else {
          update({ transferring: false, notice });
        }
        return false;
      }
    },
    [update],
  );

  const setMuted = useCallback((muted: boolean) => mixerRef.current?.setMuted(muted), []);
  /** The added call, which gets the keypad's digits while it is up. */
  const dtmfSession = useCallback(() => (isLive(addedRef.current) ? addedRef.current : null), []);
  /** True while placing the added call: the phone's newRTCSession handler leaves it to this hook. */
  const isConferenceDial = useCallback(() => dialingRef.current, []);
  const clearNotice = useCallback(() => {
    if (stateRef.current.notice) update({ notice: null });
  }, [update]);

  return {
    state,
    start,
    merge,
    transfer,
    endAdded,
    endMain,
    handleMainEnded,
    reset,
    setMuted,
    dtmfSession,
    isConferenceDial,
    clearNotice,
  };
}

export type Conference = ReturnType<typeof useConference>;
