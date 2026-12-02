import { describe, expect, it } from 'vitest';
import { g722Only, offersG722 } from '../codecs';

const sdp = (...lines: string[]) => [...lines, ''].join('\r\n');

// A Chrome offer: Opus, RED, G.722, PCMU, PCMA, CN and two telephone-event rates.
const chromeOffer = sdp(
  'v=0',
  'o=- 4611731400430051336 2 IN IP4 127.0.0.1',
  's=-',
  't=0 0',
  'a=group:BUNDLE 0',
  'm=audio 9 UDP/TLS/RTP/SAVPF 111 63 9 0 8 13 110 126',
  'c=IN IP4 0.0.0.0',
  'a=rtcp:9 IN IP4 0.0.0.0',
  'a=mid:0',
  'a=sendrecv',
  'a=rtpmap:111 opus/48000/2',
  'a=rtcp-fb:111 transport-cc',
  'a=fmtp:111 minptime=10;useinbandfec=1',
  'a=rtpmap:63 red/48000/2',
  'a=fmtp:63 111/111',
  'a=rtpmap:9 G722/8000',
  'a=rtpmap:0 PCMU/8000',
  'a=rtpmap:8 PCMA/8000',
  'a=rtpmap:13 CN/8000',
  'a=rtpmap:110 telephone-event/48000',
  'a=rtpmap:126 telephone-event/8000',
  'a=rtcp-fb:* nack',
  'a=ssrc:1001 cname:abc',
);

describe('g722Only', () => {
  it('keeps only G.722 and telephone-event/8000, with their attribute lines, and nothing else changes', () => {
    expect(g722Only(chromeOffer)).toBe(sdp(
      'v=0',
      'o=- 4611731400430051336 2 IN IP4 127.0.0.1',
      's=-',
      't=0 0',
      'a=group:BUNDLE 0',
      'm=audio 9 UDP/TLS/RTP/SAVPF 9 126',
      'c=IN IP4 0.0.0.0',
      'a=rtcp:9 IN IP4 0.0.0.0',
      'a=mid:0',
      'a=sendrecv',
      'a=rtpmap:9 G722/8000',
      'a=rtpmap:126 telephone-event/8000',
      'a=rtcp-fb:* nack',
      'a=ssrc:1001 cname:abc',
    ));
  });

  it('recognises G.722 listed as static payload type 9 without an rtpmap line', () => {
    const offer = sdp('v=0', 'm=audio 30000 RTP/SAVPF 0 8 9 101', 'a=rtpmap:101 telephone-event/8000', 'a=fmtp:101 0-16');
    expect(g722Only(offer)).toBe(sdp('v=0', 'm=audio 30000 RTP/SAVPF 9 101', 'a=rtpmap:101 telephone-event/8000', 'a=fmtp:101 0-16'));
    expect(offersG722(offer)).toBe(true);
  });

  it('does not take payload type 9 for G.722 when an rtpmap says otherwise', () => {
    const offer = sdp('v=0', 'm=audio 30000 RTP/SAVPF 9 0', 'a=rtpmap:9 PCMU/8000', 'a=rtpmap:0 PCMU/8000');
    expect(offersG722(offer)).toBe(false);
  });

  it('rejects an audio section without G.722 (port 0) instead of letting another codec through', () => {
    const offer = sdp('v=0', 'm=audio 30000 RTP/SAVPF 0 8 101', 'a=rtpmap:0 PCMU/8000', 'a=rtpmap:8 PCMA/8000');
    expect(g722Only(offer)).toBe(sdp('v=0', 'm=audio 0 RTP/SAVPF 0 8 101', 'a=rtpmap:0 PCMU/8000', 'a=rtpmap:8 PCMA/8000'));
    expect(offersG722(offer)).toBe(false);
  });

  it('leaves non-audio sections alone and keeps LF line endings', () => {
    const offer = ['v=0', 'm=audio 9 RTP/SAVPF 0 9', 'a=rtpmap:0 PCMU/8000', 'a=rtpmap:9 G722/8000', 'm=video 9 RTP/SAVPF 96', 'a=rtpmap:96 VP8/90000', ''].join('\n');
    expect(g722Only(offer)).toBe(['v=0', 'm=audio 9 RTP/SAVPF 9', 'a=rtpmap:9 G722/8000', 'm=video 9 RTP/SAVPF 96', 'a=rtpmap:96 VP8/90000', ''].join('\n'));
  });
});

describe('offersG722', () => {
  it('is true for a browser offer and false for an SDP without audio', () => {
    expect(offersG722(chromeOffer)).toBe(true);
    expect(offersG722(sdp('v=0', 'm=video 9 RTP/SAVPF 96'))).toBe(false);
  });
});
