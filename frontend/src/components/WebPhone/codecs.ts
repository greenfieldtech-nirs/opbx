/**
 * The Web Phone speaks G.722 only. Every SDP the phone sends or receives (calls, answers, hold
 * re-INVITEs) passes through g722Only() from JsSIP's 'sdp' event: what is sent tells the far end to
 * use G.722, and what is received is all the browser may pick from. RTP DTMF (telephone-event/8000,
 * the rate that pairs with G.722's 8000 Hz RTP clock) is kept, so keypad digits still work.
 */
const G722 = /^G722\/8000(\/1)?$/i;
const DTMF = /^telephone-event\/8000$/i;
const STATIC_G722 = '9'; // RFC 3551: an SDP may list payload type 9 without an rtpmap line

/** Keep G.722 and its DTMF in every audio section; an audio section without G.722 is rejected (port 0). */
export function g722Only(sdp: string): string {
  const eol = sdp.includes('\r\n') ? '\r\n' : '\n';
  const lines = sdp.split(/\r?\n/);
  const out: string[] = [];
  for (let i = 0; i < lines.length; ) {
    let end = i + 1;
    while (end < lines.length && !lines[end].startsWith('m=')) end++;
    const section = lines.slice(i, end);
    out.push(...(section[0].startsWith('m=audio ') ? audioSection(section) : section));
    i = end;
  }
  return out.join(eol);
}

/** Whether an SDP offers G.722 in at least one audio section, i.e. whether the phone can take the call. */
export function offersG722(sdp: string): boolean {
  return g722Only(sdp).split(/\r?\n/).some((line) => /^m=audio [1-9]/.test(line));
}

function audioSection([mLine, ...attributes]: string[]): string[] {
  const [media, port, proto, ...formats] = mLine.split(' ');
  const encodings = new Map<string, string>();
  for (const line of attributes) {
    const rtpmap = /^a=rtpmap:(\d+) (\S+)/.exec(line);
    if (rtpmap) encodings.set(rtpmap[1], rtpmap[2]);
  }
  const isG722 = (pt: string) => (encodings.has(pt) ? G722.test(encodings.get(pt)!) : pt === STATIC_G722);
  if (!formats.some(isG722)) {
    return [[media, '0', proto, ...formats].join(' '), ...attributes];
  }

  const kept = formats.filter((pt) => isG722(pt) || DTMF.test(encodings.get(pt) ?? ''));
  return [
    [media, port, proto, ...kept].join(' '),
    ...attributes.filter((line) => {
      const format = /^a=(?:rtpmap|fmtp|rtcp-fb):(\d+) /.exec(line);
      return !format || kept.includes(format[1]);
    }),
  ];
}
