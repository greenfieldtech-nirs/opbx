import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import type { Extension, ExtensionType } from '@/types';
import { VoicemailField } from '../VoicemailField';

vi.mock('@/components/destinations/hooks/useDestinations', () => ({
  useDestinations: () => ({ data: { users: [{ id: 1, name: 'Dana Example' }, { id: 2, name: 'Sam Sample' }] } }),
}));

const saved = (userId: number | null, type: ExtensionType = 'user') =>
  ({ type, user_id: userId ? String(userId) : null, user: userId ? { id: userId, name: 'Dana Example' } : undefined }) as unknown as Extension;

function renderField(props: Partial<Parameters<typeof VoicemailField>[0]> = {}) {
  const base = { id: 'vm', type: 'user' as ExtensionType, userId: 'unassigned', checked: false, onCheckedChange: vi.fn() };
  const { rerender } = render(<VoicemailField {...base} {...props} />);
  return (next: typeof props) => rerender(<VoicemailField {...base} {...props} {...next} />);
}

const assigned = (name: string) =>
  `Assigned to ${name}. Only ${name} can open these messages in OPBX. If email is set up, new messages are emailed to them with the recording.`;
const unassigned = 'No user is assigned. Owners and PBX Admins can listen to these messages. No email is sent.';

describe('VoicemailField', () => {
  it('follows the chosen, changed and removed user', () => {
    const update = renderField();
    expect(screen.getByText(unassigned)).toBeInTheDocument();
    update({ userId: '1' });
    expect(screen.getByText(assigned('Dana Example'))).toBeInTheDocument();
    update({ userId: '2' });
    expect(screen.getByText(assigned('Sam Sample'))).toBeInTheDocument();
    update({ userId: '' });
    expect(screen.getByText(unassigned)).toBeInTheDocument();
  });

  it('shows no change note for the saved user', () => {
    renderField({ saved: saved(1), userId: '1' });
    expect(screen.queryByText(/messages are kept|will be theirs|are kept, but/i)).toBeNull();
  });

  it.each([
    ['replaced user', saved(1), 'user', '2', "Dana Example's messages are kept, but the new user will not see them."],
    ['removed user', saved(1), 'user', '', 'Messages are kept. Owners and PBX Admins will be able to listen to them, including those left for Dana Example.'],
    ['added user', saved(null), 'user', '2', 'Messages left while no user was assigned will be theirs. Messages of earlier users stay hidden from them.'],
    ['type change', saved(1), 'forward', '', 'Any voicemail messages are kept. Dana Example will no longer be able to open them. Owners and PBX Admins will.'],
    ['type change without a user', saved(null), 'forward', '', 'Any voicemail messages are kept. Owners and PBX Admins can listen to them.'],
  ] as const)('notes a %s', (_case, savedExtension, type, userId, text) => {
    renderField({ saved: savedExtension, type, userId });
    expect(screen.getByText(text)).toBeInTheDocument();
  });

  it('has no switch or text for another type', () => {
    renderField({ type: 'conference', saved: saved(null, 'conference') });
    expect(screen.queryByRole('switch')).toBeNull();
    expect(document.querySelector('[aria-live="polite"]')).toBeEmptyDOMElement();
  });

  it('keeps one live region and describes the switch with it', () => {
    const update = renderField({ saved: saved(1), userId: '2' });
    const region = document.querySelector('[aria-live="polite"]');
    expect(screen.getByRole('switch', { name: 'Voicemail' })).toHaveAccessibleDescription(
      /Callers can leave a message when this extension does not answer\..*Assigned to Sam Sample.*new user will not see them/,
    );
    update({ type: 'forward' });
    expect(document.querySelector('[aria-live="polite"]')).toBe(region);
  });

  it('is disabled for a read-only role and shows a server error', () => {
    renderField({ disabled: true, error: 'Voicemail can only be enabled for user extensions.' });
    expect(screen.getByRole('switch')).toBeDisabled();
    expect(screen.getByText('Voicemail can only be enabled for user extensions.')).toHaveClass('text-destructive');
  });
});
