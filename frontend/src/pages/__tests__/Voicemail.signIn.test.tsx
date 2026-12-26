import { createRoot } from 'react-dom/client';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { configure, fireEvent, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { RouterProvider } from 'react-router-dom';
import type { AxiosAdapter } from 'axios';
import { AuthProvider } from '@/context/AuthContext';
import { OperateAsProvider } from '@/context/OperateAsContext';
import { ConfigProvider } from '@/context/ConfigContext';
import { TooltipProvider } from '@/components/ui/tooltip';
import api from '@/services/api';
import { authService } from '@/services/auth.service';

// The whole app renders here; on a loaded machine that takes far longer than the 1 s default.
configure({ asyncUtilTimeout: 30_000 });
vi.setConfig({ testTimeout: 180_000 });

vi.mock('@nauverse/react-aurora-background', () => ({
  AuroraBackgroundProvider: ({ children }: { children: React.ReactNode }) => children,
}));
vi.mock('@/components/Auth/SocialAuthButtons', () => ({ SocialAuthButtons: () => null }));

const user = { id: 1, name: 'Test Owner', email: 'user@example.com', role: 'owner' };
const message = {
  id: 42,
  caller_number: '+12025550100',
  extension: { id: 7, extension_number: '1005', has_user: true },
  received_at: '2026-01-02T10:00:00Z',
  duration_seconds: 34,
  state: 'new',
  audio_available: true,
};
const list = {
  data: [],
  meta: { current_page: 1, last_page: 1, per_page: 50, from: null, to: null, total: 0, new_count: 0 },
  mailbox: { extensions: [], unassigned_voicemail: false },
};
const later = <T,>(value: T) => new Promise<T>((resolve) => setTimeout(() => resolve(value), 20));

const stub: AxiosAdapter = async (config) => {
  const bodies: Record<string, unknown> = {
    '/profile': { user: { ...user, organization: { name: 'Test Org', timezone: 'UTC' } } },
    '/webphone/config': { data: null }, // no web phone: the widget starts no SIP stack
    '/voicemail-messages': list,
    '/voicemail-messages/42': { data: message },
  };
  return { data: bodies[config.url ?? ''] ?? { data: [] }, status: 200, statusText: 'OK', headers: {}, config };
};

afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

describe('the link from a voicemail email (real router, real app)', () => {
  it('asks a signed-out user to sign in and then shows the message', async () => {
    vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
    vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {} }));
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', false);
    vi.spyOn(console, 'log').mockImplementation(() => {});
    vi.spyOn(authService, 'login').mockImplementation(() => later({ access_token: 'test-token', user } as never));
    vi.spyOn(authService, 'me').mockImplementation(() => later(user as never));
    api.defaults.adapter = stub;

    window.history.replaceState(null, '', '/ui/voicemail?message=42');
    const { router } = await import('@/router');
    await import('@/pages/Voicemail'); // warm the lazy chunk
    const host = document.body.appendChild(document.createElement('div'));
    const root = createRoot(host);
    root.render(
      <QueryClientProvider client={new QueryClient()}>
        <AuthProvider>
          <OperateAsProvider>
            <ConfigProvider>
              <TooltipProvider>
                <RouterProvider router={router} />
              </TooltipProvider>
            </ConfigProvider>
          </OperateAsProvider>
        </AuthProvider>
      </QueryClientProvider>,
    );

    fireEvent.input(await screen.findByLabelText('Email'), { target: { value: 'user@example.com' } });
    fireEvent.input(screen.getByLabelText('Password'), { target: { value: 'test-password' } });
    screen.getByRole('button', { name: 'Log In' }).click();

    await screen.findByRole('heading', { name: 'Message from your email' });
    expect(router.state.location.pathname + router.state.location.search).toBe('/ui/voicemail?message=42');
    await waitFor(() => expect(document.activeElement?.getAttribute('aria-label')).toMatch(/^Play message from/));
    root.unmount();
    host.remove();
  });
});
