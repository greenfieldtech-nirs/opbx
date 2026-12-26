import { afterEach, describe, expect, it, vi } from 'vitest';
import api from '@/services/api';
import { callerName, voicemailService, type VoicemailMessage } from '@/services/voicemail.service';
import { storage } from '@/utils/storage';

afterEach(() => vi.restoreAllMocks());

describe('voicemailService', () => {
  it('asks for one page of messages', async () => {
    const get = vi.spyOn(api, 'get').mockResolvedValue({ data: { data: [] } });
    await expect(voicemailService.list(2)).resolves.toEqual({ data: [] });
    expect(get).toHaveBeenCalledWith('/voicemail-messages', { params: { page: 2 } });
  });

  it('unwraps one message and downloads its audio as a blob', async () => {
    const get = vi.spyOn(api, 'get').mockResolvedValue({ data: { data: { id: 42 } } });
    await expect(voicemailService.get(42)).resolves.toEqual({ id: 42 });
    expect(get).toHaveBeenCalledWith('/voicemail-messages/42');
    await voicemailService.audio(42);
    expect(get).toHaveBeenLastCalledWith('/voicemail-messages/42/audio', { responseType: 'blob' });
  });

  it('changes the state and deletes', async () => {
    const patch = vi.spyOn(api, 'patch').mockResolvedValue({});
    const remove = vi.spyOn(api, 'delete').mockResolvedValue({});
    await voicemailService.setState(42, 'new');
    await voicemailService.remove(42);
    expect(patch).toHaveBeenCalledWith('/voicemail-messages/42', { state: 'new' });
    expect(remove).toHaveBeenCalledWith('/voicemail-messages/42');
  });

  it('sends the sign-in token with the audio request and logs none of it when the request fails', async () => {
    storage.setToken('test-token');
    const logged = (['log', 'info', 'warn', 'error', 'debug'] as const).map((level) =>
      vi.spyOn(console, level).mockImplementation(() => {}),
    );
    const sent: unknown[] = [];
    const adapter = api.defaults.adapter;
    api.defaults.adapter = async (config) => {
      sent.push([config.url, config.headers.Authorization]);
      // No response: the interceptor's "network error" path, which logs.
      throw Object.assign(new Error('Network Error'), { config });
    };

    await expect(voicemailService.audio(42)).rejects.toThrow('Network Error');

    api.defaults.adapter = adapter;
    storage.clearAll();
    expect(sent).toEqual([['/voicemail-messages/42/audio', 'Bearer test-token']]);
    const output = JSON.stringify(logged.flatMap((spy) => spy.mock.calls));
    expect(output).toContain('Network error');
    expect(output).not.toMatch(/test-token|voicemail-messages/);
  });

  // SR-37: the caller number is untrusted text.
  it('names a hidden caller "Unknown number"', () => {
    expect(callerName({ caller_number: null } as VoicemailMessage)).toBe('Unknown number');
  });
});
