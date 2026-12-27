import { describe, expect, it } from 'vitest';
import { ivrMenuSchema } from '../ivrMenu';

const firstIvrMenuError = (p: unknown): string | null => {
  const r = ivrMenuSchema.safeParse(p);
  return r.success ? null : r.error.issues[0].message;
};

const valid = () => ({
  name: 'Main',
  tts_text: 'Press 1',
  max_timeout: 5,
  inter_digit_timeout: 2,
  max_turns: 3,
  failover_destination_type: 'hangup',
  status: 'active',
  options: [{ input_digits: '1', destination_type: 'extension', destination_id: '12', priority: 1 }],
});

describe('ivrMenuSchema', () => {
  it('accepts a valid menu', () => {
    expect(firstIvrMenuError(valid())).toBeNull();
  });

  it('enforces the TTS 1000 character limit', () => {
    expect(firstIvrMenuError({ ...valid(), tts_text: 'a'.repeat(1000) })).toBeNull();
    expect(firstIvrMenuError({ ...valid(), tts_text: 'a'.repeat(1001) })).toMatch(/1000/);
  });

  it('requires an audio source and 1-20 options', () => {
    expect(firstIvrMenuError({ ...valid(), tts_text: undefined })).toMatch(/audio source/);
    expect(firstIvrMenuError({ ...valid(), options: [] })).toMatch(/At least one/);
    const many = Array.from({ length: 21 }, (_, i) => ({ ...valid().options[0], input_digits: String(i), priority: i + 1 }));
    expect(firstIvrMenuError({ ...valid(), options: many })).toMatch(/Maximum 20/);
  });

  it('refuses two options with the same key', () => {
    const o = valid().options[0];
    expect(firstIvrMenuError({ ...valid(), options: [o, { ...o, priority: 2 }] })).toMatch(/different key/);
  });

  it.each(['unavailable', 'hangup'])('lets %s options omit a destination', (destination_type) => {
    const o = { input_digits: '2', destination_type, priority: 1 };
    expect(firstIvrMenuError({ ...valid(), options: [o] })).toBeNull();
  });

  it('accepts a hang up key as the form holds it, with an empty destination', () => {
    const o = { input_digits: '0', destination_type: 'hangup', destination_id: '', priority: 1 };
    expect(firstIvrMenuError({ ...valid(), options: [o] })).toBeNull();
  });
});
