import { render, screen } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import CallLogs from '../CallLogs';
import { cdrService } from '@/services/cdr.service';

vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: { role: 'pbx_admin' } }) }));
vi.mock('@/context/RefreshTimerContext', () => ({ useRefreshTimer: () => {} }));
vi.mock('@/services/cdr.service', () => ({ cdrService: { getAll: vi.fn() } }));

function renderPage(flags: { went_to_voicemail?: boolean }) {
  vi.mocked(cdrService.getAll).mockResolvedValue({
    data: [
      {
        id: 1,
        from: '+12025550100',
        to: '+12025550101',
        disposition: 'NOANSWER',
        amd_status: 'Disabled',
        session_timestamp: '2026-01-02T10:00:00Z',
        ...flags,
      },
    ],
    meta: { current_page: 1, last_page: 1, total: 1, per_page: 50 },
  } as never);
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(
    <QueryClientProvider client={client}>
      <MemoryRouter>
        <CallLogs />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('CallLogs voicemail badge', () => {
  beforeEach(() => vi.clearAllMocks());

  it('shows beside the disposition when the call went to voicemail', async () => {
    renderPage({ went_to_voicemail: true });
    expect((await screen.findByText('Voicemail')).parentElement).toHaveTextContent('NOANSWER');
  });

  it.each([{ went_to_voicemail: false }, {}])('is absent for %o', async (flags) => {
    renderPage(flags);
    expect(await screen.findByText('NOANSWER')).toBeInTheDocument();
    expect(screen.queryByText('Voicemail')).toBeNull();
  });
});
