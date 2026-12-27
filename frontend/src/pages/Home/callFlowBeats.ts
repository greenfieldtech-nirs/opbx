/** The story: when each step starts (ms) and its caption. */
export const BEATS: [number, string][] = [
  [0, 'inbound call · sip trunk'],
  [1500, 'business hours · open'],
  [2800, 'ivr menu · caller presses 2'],
  [4700, 'ai load balancer · least busy agent'],
  [6200, 'ai voice agent answers'],
  [8600, 'opbx evaluates · intent and urgency'],
  [10400, 'warm handoff · sales ring group'],
  [11900, 'human takes over · context attached'],
  [14600, 'recorded · monitored live'],
];

export const STEP_DONE = '#3C83F6';
export const STEP_TODO = '#5a5a5a';
