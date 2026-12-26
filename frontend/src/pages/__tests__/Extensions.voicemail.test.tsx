import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { extensionsService } from '@/services/extensions.service';
import type { DestinationType } from '@/components/destinations/types/destination.types';
import ExtensionsComplete from '../Extensions';

vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: { id: '9', role: 'owner' } }) }));
vi.mock('@/services/extensions.service', () => ({
  extensionsService: { getAll: vi.fn(), create: vi.fn(), update: vi.fn(), compareSync: vi.fn().mockResolvedValue({ needs_sync: false }) },
}));
vi.mock('@/services/createResourceService', () => {
  const service = { getAll: vi.fn().mockResolvedValue({ data: [] }) };
  return { conferenceRoomsService: service, ringGroupsService: service, ivrMenusService: service, phoneNumbersService: service };
});
vi.mock('@/services/callQueues.service', () => ({ callQueuesService: { getAll: vi.fn().mockResolvedValue({ data: [] }) } }));
vi.mock('@/components/destinations/hooks/useDestinations', () => ({ useDestinations: () => ({ data: { users: [] } }) }));
// The real selectors are Radix dropdowns with their own data; two buttons drive the same callback.
vi.mock('@/components/destinations', () => ({
  DestinationTypeAndSelector: ({ onChange }: { onChange: (type: DestinationType, value: string) => void }) => (
    <>
      <button type="button" onClick={() => onChange('forward', '+15555550100')}>pick forward</button>
      <button type="button" onClick={() => onChange('user', '')}>pick user</button>
    </>
  ),
}));

const extension = (over: Record<string, unknown> = {}) => ({
  id: '5',
  extension_number: '1005',
  type: 'user',
  status: 'active',
  user_id: '1',
  user: { id: '1', name: 'Dana Example', role: 'pbx_user' },
  voicemail_enabled: true,
  configuration: {},
  created_at: '2026-01-01T00:00:00Z',
  ...over,
});

async function renderPage(row = extension()) {
  vi.mocked(extensionsService.getAll).mockResolvedValue({ data: [row], meta: { total: 1, last_page: 1 } } as never);
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  render(
    <QueryClientProvider client={client}>
      <MemoryRouter>
        <ExtensionsComplete />
      </MemoryRouter>
    </QueryClientProvider>,
  );
  await screen.findByText(row.extension_number);
  return { click: (element: Element) => fireEvent.click(element) };
}

const voicemail = () => screen.getByRole('switch', { name: 'Voicemail' });
const save = () => screen.getByRole('button', { name: 'Save Changes' });
const updatePayload = () => vi.mocked(extensionsService.update).mock.calls[0][1];
const createPayload = () => vi.mocked(extensionsService.create).mock.calls[0][0];

describe('Extensions voicemail switch', () => {
  beforeEach(() => {
    vi.mocked(extensionsService.update).mockReset().mockResolvedValue({ data: {} } as never);
    vi.mocked(extensionsService.create).mockReset().mockResolvedValue({ data: {} } as never);
  });

  it('starts off for a new extension and saves off', async () => {
    const user = await renderPage();
    user.click(screen.getByRole('button', { name: 'Add Extension' }));
    expect(voicemail()).not.toBeChecked();
    await user.click(screen.getByRole('button', { name: 'Create Extension' }));
    await waitFor(() => expect(createPayload().voicemail_enabled).toBe(false));
  });

  it('saves on when turned on', async () => {
    const user = await renderPage(extension({ voicemail_enabled: false }));
    await user.click(screen.getByText('1005'));
    await user.click(voicemail());
    await user.click(save());
    await waitFor(() => expect(updatePayload().voicemail_enabled).toBe(true));
  });

  it.each([true, false])('shows the saved value %s and keeps it through other edits', async (value) => {
    const user = await renderPage(extension({ voicemail_enabled: value }));
    await user.click(screen.getByText('1005'));
    expect(voicemail()).toHaveAttribute('aria-checked', String(value));
    // the edit dialog hands the saved user to the who-can-listen line
    expect(screen.getByText(/^Assigned to Dana Example\./)).toBeInTheDocument();
    await user.click(save());
    await waitFor(() => expect(updatePayload().voicemail_enabled).toBe(value));
  });

  it('hides the switch and saves off after a change to another type', async () => {
    const user = await renderPage();
    await user.click(screen.getByText('1005'));
    await user.click(screen.getByRole('button', { name: 'pick forward' }));
    expect(screen.queryByRole('switch')).toBeNull();
    expect(screen.getByText(/Dana Example will no longer be able to open them/)).toBeInTheDocument();
    await user.click(save());
    await waitFor(() => expect(updatePayload()).toMatchObject({ type: 'forward', voicemail_enabled: false }));
  });

  it('keeps the switch value when the type changes back', async () => {
    const user = await renderPage();
    await user.click(screen.getByText('1005'));
    await user.click(screen.getByRole('button', { name: 'pick forward' }));
    await user.click(screen.getByRole('button', { name: 'pick user' }));
    expect(voicemail()).toBeChecked();
  });

  it('keeps the dialog and entries, with the field error under the switch, when saving fails', async () => {
    vi.mocked(extensionsService.update).mockRejectedValue({
      response: { data: { errors: { voicemail_enabled: ['Voicemail cannot be enabled.'] } } },
    });
    const user = await renderPage(extension({ voicemail_enabled: false }));
    await user.click(screen.getByText('1005'));
    await user.click(voicemail());
    await user.click(save());
    expect(await within(screen.getByRole('dialog')).findByText('Voicemail cannot be enabled.')).toBeInTheDocument();
    expect(voicemail()).toBeChecked();
  });

  it('sends no voicemail value when the status changes from the list', async () => {
    const user = await renderPage();
    await user.click(screen.getByText('active'));
    await waitFor(() => expect(updatePayload()).toEqual({ status: 'inactive' }));
  });

  it('saves off for a non-user extension that still has voicemail on', async () => {
    const user = await renderPage(extension({ type: 'forward', user_id: null, user: undefined, configuration: { forward_to: '+15555550100' } }));
    await user.click(screen.getByText('1005'));
    await user.click(save());
    await waitFor(() => expect(updatePayload()).toMatchObject({ voicemail_enabled: false }));
    expect(updatePayload()).not.toHaveProperty('user_id');
  });

  it('keeps the create dialog with the field error when creating fails', async () => {
    vi.mocked(extensionsService.create).mockRejectedValue({
      response: { data: { errors: { voicemail_enabled: ['Voicemail cannot be enabled.'] } } },
    });
    const user = await renderPage();
    await user.click(screen.getByRole('button', { name: 'Add Extension' }));
    await user.click(voicemail());
    await user.click(screen.getByRole('button', { name: 'Create Extension' }));
    expect(await within(screen.getByRole('dialog')).findByText('Voicemail cannot be enabled.')).toBeInTheDocument();
    expect(voicemail()).toBeChecked();
  });

  it.each(['user', 'conference', 'ring_group', 'queue', 'ivr', 'ai_assistant', 'ai_load_balancer', 'forward'])(
    'warns that messages are deleted with a %s extension',
    async (type) => {
    const user = await renderPage(extension({ type }));
    await user.click(document.querySelector<HTMLButtonElement>('tbody button.text-destructive')!);
    expect(screen.getByRole('dialog')).toHaveTextContent(
      'Any voicemail messages and recordings on this extension will also be deleted, including any left for earlier users.This action cannot be undone.',
    );
    },
  );
});
