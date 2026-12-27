import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { extensionsService } from '@/services/extensions.service';
import ExtensionsComplete from '../Extensions';

// The real type and user selectors and the real useDestinations; only the services are faked.
vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: { id: '9', role: 'owner', organization_id: '3' } }) }));
vi.mock('@/services/extensions.service', () => ({
  extensionsService: {
    getAll: vi.fn().mockResolvedValue({ data: [], meta: { total: 0, last_page: 1 } }),
    create: vi.fn(),
    update: vi.fn(),
    compareSync: vi.fn().mockResolvedValue({ needs_sync: false }),
  },
}));
vi.mock('@/services/createResourceService', () => {
  const service = { getAll: vi.fn().mockResolvedValue({ data: [{ id: 7, name: 'Example Target', status: 'active' }] }) };
  return {
    createResourceService: () => service,
    usersService: { getAll: vi.fn().mockResolvedValue({ data: [{ id: 1, name: 'Dana Example', role: 'pbx_user' }] }) },
    conferenceRoomsService: service,
    ringGroupsService: service,
    ivrMenusService: service,
    phoneNumbersService: { getAll: vi.fn().mockResolvedValue({ data: [] }) },
  };
});
vi.mock('@/services/callQueues.service', () => ({ callQueuesService: { getAll: vi.fn().mockResolvedValue({ data: [] }) } }));
vi.mock('@/services/aiAssistants.service', () => ({
  default: { getAll: vi.fn().mockResolvedValue({ data: [{ id: 7, name: 'Example Target', status: 'active' }] }) },
}));

vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
Element.prototype.scrollIntoView = vi.fn();
Element.prototype.hasPointerCapture = vi.fn();

// Dialog comboboxes in order: extension type, assignment, (default caller ID)
async function choose(index: number, option: RegExp) {
  const trigger = within(screen.getByRole('dialog')).getAllByRole('combobox')[index];
  await waitFor(() => expect(trigger).not.toBeDisabled());
  fireEvent.keyDown(trigger, { key: 'Enter' });
  fireEvent.click(await screen.findByRole('option', { name: option }));
}

async function openCreateWithVoicemailOn() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
  render(
    <QueryClientProvider client={client}>
      <MemoryRouter>
        <ExtensionsComplete />
      </MemoryRouter>
    </QueryClientProvider>,
  );
  fireEvent.click(await screen.findByRole('button', { name: 'Add Extension' }));
  await choose(1, /Dana Example/);
  fireEvent.click(screen.getByRole('switch', { name: 'Voicemail' }));
}

const create = () => fireEvent.click(screen.getByRole('button', { name: 'Create Extension' }));
const payload = () => vi.mocked(extensionsService.create).mock.calls[0][0];

describe('Extensions voicemail switch with the real selectors', () => {
  beforeEach(() => {
    vi.mocked(extensionsService.create).mockReset().mockResolvedValue({ data: {} } as never);
  });

  it('names the chosen user and sends it with voicemail on', async () => {
    await openCreateWithVoicemailOn();
    expect(screen.getByText(/^Assigned to Dana Example\./)).toBeInTheDocument();
    create();
    await waitFor(() => expect(payload()).toMatchObject({ type: 'user', user_id: '1', voicemail_enabled: true }));
  });

  it.each([
    ['conference', /^Conference/],
    ['ring_group', /^Ring Group/],
    ['queue', /^Call Queue/],
    ['ivr', /^IVR Menu/],
    ['ai_assistant', /^AI Assistant/],
    ['ai_load_balancer', /^AI Load Balancer/],
    ['forward', /^Forward/],
  ])('sends neither voicemail on nor a user after a change to %s', async (type, label) => {
    await openCreateWithVoicemailOn();
    await choose(0, label);
    expect(screen.queryByRole('switch')).toBeNull();
    if (type === 'forward') {
      fireEvent.change(screen.getByPlaceholderText(/select destination/i), { target: { value: '+15555550100' } });
    } else {
      await choose(1, /Example Target/);
    }
    create();
    await waitFor(() => expect(payload()).toMatchObject({ type, voicemail_enabled: false }));
    expect(payload()).not.toHaveProperty('user_id');
  });

  it('keeps the switch on but drops the old user after forward and back', async () => {
    await openCreateWithVoicemailOn();
    await choose(0, /^Forward/);
    await choose(0, /^PBX User/);
    expect(screen.getByRole('switch', { name: 'Voicemail' })).toBeChecked();
    expect(screen.getByText(/^No user is assigned\./)).toBeInTheDocument();
    create();
    await waitFor(() => expect(payload()).toMatchObject({ type: 'user', user_id: null, voicemail_enabled: true }));
  });
});
