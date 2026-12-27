import { describe, expect, it, vi } from 'vitest';
import { isRegisterSuccess, watchRegisterSuccess } from '../registerGuard';

const response = (status: string, cseq: string) =>
  `SIP/2.0 ${status}\r\nVia: SIP/2.0/WSS x.invalid;branch=z9hG4bK1\r\nCall-ID: abc\r\ncseq: ${cseq}\r\nContent-Length: 0\r\n\r\n`;

describe('isRegisterSuccess', () => {
  it('matches a 2xx response to a REGISTER, whatever the header case', () => {
    expect(isRegisterSuccess(response('200 OK', '7 REGISTER'))).toBe(true);
    expect(isRegisterSuccess(response('202 Accepted', '8 REGISTER'))).toBe(true);
  });

  it('ignores challenges, failures, other methods, requests and keep-alive pings', () => {
    expect(isRegisterSuccess(response('401 Unauthorized', '7 REGISTER'))).toBe(false);
    expect(isRegisterSuccess(response('403 Forbidden', '7 REGISTER'))).toBe(false);
    expect(isRegisterSuccess(response('200 OK', '3 INVITE'))).toBe(false);
    expect(isRegisterSuccess('REGISTER sip:pbx.test SIP/2.0\r\nCSeq: 7 REGISTER\r\n\r\n')).toBe(false);
    expect(isRegisterSuccess('\r\n\r\n')).toBe(false);
    expect(isRegisterSuccess(new ArrayBuffer(4))).toBe(false);
  });
});

describe('watchRegisterSuccess', () => {
  it('reports each successful REGISTER and still hands every message to the handler JsSIP assigns', () => {
    const socket: any = {};
    const onSuccess = vi.fn();
    watchRegisterSuccess(socket, onSuccess);
    const jssip = vi.fn();
    socket.ondata = jssip; // what JsSIP's transport does on connect

    socket.ondata(response('401 Unauthorized', '1 REGISTER'));
    socket.ondata(response('200 OK', '2 REGISTER'));
    socket.ondata(response('200 OK', '3 REGISTER'));

    expect(onSuccess).toHaveBeenCalledTimes(2);
    expect(jssip).toHaveBeenCalledTimes(3);
  });
});
