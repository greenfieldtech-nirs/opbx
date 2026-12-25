import { describe, expect, it } from 'vitest';
import { dropTcpAndIpv6Candidates } from '../sdpCandidates';

const sdp = (...candidates: string[]) =>
  ['v=0', 'c=IN IP4 0.0.0.0', 'm=audio 9 UDP/TLS/RTP/SAVPF 111', ...candidates, 'a=end-of-candidates', ''].join('\r\n');

const udp4 = 'a=candidate:1 1 udp 2113937151 192.0.2.10 50000 typ host';
const udp4Upper = 'a=candidate:2 1 UDP 1677729535 198.51.100.7 50001 typ srflx raddr 0.0.0.0 rport 0';
const relay = 'a=candidate:3 1 udp 41885439 203.0.113.5 50002 typ relay raddr 0.0.0.0 rport 0';
const mdns = 'a=candidate:4 1 udp 2113937151 1b9d6bcd-bbfd-4b2d-9b5d-ab8dfbbd4bed.local 50003 typ host';
const tcp4 = 'a=candidate:5 1 tcp 1518280447 192.0.2.10 9 typ host tcptype active';
const udp6 = 'a=candidate:6 1 udp 2113939711 2001:db8::1 50004 typ host';
const tcpUpper6 = 'a=candidate:7 1 TCP 1518214911 2001:DB8::1 9 typ host tcptype active';

describe('dropTcpAndIpv6Candidates', () => {
  it('drops TCP and IPv6 candidates and leaves every other line and the CRLF endings as they were', () => {
    expect(dropTcpAndIpv6Candidates(sdp(udp4, tcp4, udp6, udp4Upper, tcpUpper6, mdns))).toBe(
      sdp(udp4, udp4Upper, mdns),
    );
  });

  it('keeps relay candidates over UDP and IPv4', () => {
    expect(dropTcpAndIpv6Candidates(sdp(relay, tcp4, udp6))).toBe(sdp(relay));
  });

  it.each([
    ['only TCP and IPv6 candidates', sdp(tcp4, udp6)],
    ['only an mDNS name over UDP', sdp(mdns, tcp4, udp6)],
    ['no candidates', sdp()],
  ])('changes nothing without a UDP IPv4 candidate: %s', (_, description) => {
    expect(dropTcpAndIpv6Candidates(description)).toBe(description);
  });
});
