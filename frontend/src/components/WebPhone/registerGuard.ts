/**
 * Cloudonix blocks a SIP client that sends more than 6 REGISTERs a minute. The Web Phone's optional
 * re-registers (after a call, the Re-register button) are skipped within this long of the last
 * successful REGISTER.
 */
export const REREGISTER_MIN_INTERVAL_MS = 60_000;

/** A 2xx response to a REGISTER, as raw SIP text from the WebSocket. */
export function isRegisterSuccess(data: unknown): boolean {
  return typeof data === 'string' && /^SIP\/2\.0 2\d\d /.test(data) && /^CSeq:\s*\d+\s+REGISTER\s*$/im.test(data);
}

/**
 * Calls onSuccess on every successful REGISTER the socket receives. JsSIP emits 'registered' only when
 * the state changes, so its silent refreshes (keep-alive, its own timer) are seen only here. Wraps the
 * socket's `ondata`, the JsSIP socket interface's receive hook, which JsSIP's transport assigns on connect.
 */
export function watchRegisterSuccess(socket: object, onSuccess: () => void): void {
  let handler: ((data: unknown) => void) | undefined;
  const receive = (data: unknown) => {
    if (isRegisterSuccess(data)) onSuccess();
    handler?.(data);
  };
  Object.defineProperty(socket, 'ondata', {
    configurable: true,
    get: () => receive,
    set: (fn: (data: unknown) => void) => { handler = fn; },
  });
}
