import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { RouterProvider } from 'react-router-dom';
import { AuthProvider } from '@/context/AuthContext';
import { OperateAsProvider } from '@/context/OperateAsContext';
import { ConfigProvider } from '@/context/ConfigContext';
import { TooltipProvider } from '@/components/ui/tooltip';
import api from '@/services/api';
import { authService } from '@/services/auth.service';

vi.mock('@nauverse/react-aurora-background', () => ({
  AuroraBackgroundProvider: ({ children }: { children: React.ReactNode }) => children,
}));
vi.mock('@/components/Auth/SocialAuthButtons', () => ({ SocialAuthButtons: () => null }));

const session = { access_token: 'test-token', user: { id: 1, name: 'Test Owner', email: 'user@example.com', role: 'owner' } };
const later = <T,>(value: T) => new Promise<T>((resolve) => setTimeout(() => resolve(value), 20));

async function signInWithPassword() {
  fireEvent.input(await screen.findByLabelText('Email'), { target: { value: 'user@example.com' } });
  fireEvent.input(screen.getByLabelText('Password'), { target: { value: 'test-password' } });
  screen.getByRole('button', { name: 'Log In' }).click();
}

describe('sign-out from a protected page, then sign-in (real router, real app menu)', () => {
  beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
    vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
    vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {} }));
    // no act(): React schedules urgent updates and transitions as it does in the browser
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', false);
    vi.spyOn(console, 'log').mockImplementation(() => {});
    vi.spyOn(authService, 'login').mockImplementation(() => later(session as never));
    vi.spyOn(authService, 'me').mockImplementation(() => later(session.user as never));
    vi.spyOn(authService, 'logout').mockImplementation(() => later(undefined as never));
    api.defaults.adapter = async (config) => ({ data: { data: [] }, status: 200, statusText: 'OK', headers: {}, config });
  });

  afterEach(() => {
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
  });

  it('lands on the dashboard', async () => {
    window.history.replaceState(null, '', '/ui/login');
    const { router } = await import('@/router');
    const host = document.body.appendChild(document.createElement('div'));
    const root = createRoot(host);
    root.render(
      <StrictMode>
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
        </QueryClientProvider>
      </StrictMode>,
    );
    const at = (path: string) => waitFor(() => expect(router.state.location.pathname).toBe(path), { timeout: 5000 });

    await signInWithPassword();
    await at('/ui/dashboard');
    await router.navigate('/ui/profile');
    // the lazy page must be on screen: until then React still shows the dashboard
    await screen.findByText(/Profile Settings|Loading profile/, undefined, { timeout: 5000 });

    const menu = await screen.findByRole('button', { name: /Test Owner/ }, { timeout: 5000 });
    fireEvent.keyDown(menu, { key: 'Enter' });
    (await screen.findByRole('menuitem', { name: 'Logout' })).click();
    await at('/ui/login');
    await screen.findByLabelText('Email');
    console.info('after sign-out: location.state =', JSON.stringify(router.state.location.state),
      '| stored target =', sessionStorage.getItem('opbx_return_to'));

    await signInWithPassword();
    await waitFor(() => expect(router.state.location.pathname).not.toBe('/ui/login'), { timeout: 5000 });
    expect(router.state.location.pathname).toBe('/ui/dashboard');
    root.unmount();
  }, 30000);
});
