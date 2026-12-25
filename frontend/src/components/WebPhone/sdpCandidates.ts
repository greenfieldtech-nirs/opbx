const IPV4 = /^\d{1,3}(\.\d{1,3}){3}$/;

/** transport and address of an `a=candidate:` line, null for any other line. */
function candidate(line: string): { transport: string; address: string } | null {
  if (!line.startsWith('a=candidate:')) return null;
  const [, , transport = '', , address = ''] = line.split(' ');
  return { transport: transport.toLowerCase(), address };
}

/**
 * The SDP without its TCP and IPv6 ICE candidates. Unchanged when no UDP candidate with an IPv4
 * address would be left to connect over. The default address (c=, m=) stays: browsers pick a UDP one, IPv4 first.
 */
export function dropTcpAndIpv6Candidates(sdp: string): string {
  const lines = sdp.split('\n'); // any '\r' stays on its line
  const usable = lines.some((line) => {
    const c = candidate(line);
    return c?.transport === 'udp' && IPV4.test(c.address);
  });
  if (!usable) return sdp;

  return lines
    .filter((line) => {
      const c = candidate(line);
      return !c || (c.transport !== 'tcp' && !c.address.includes(':'));
    })
    .join('\n');
}
