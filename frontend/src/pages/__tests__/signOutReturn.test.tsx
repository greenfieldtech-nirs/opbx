import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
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
vi.setConfig({ testTimeout: 180_000, hookTimeout: 60_000 });

vi.mock('@nauverse/react-aurora-background', () => ({
  AuroraBackgroundProvider: ({ children }: { children: React.ReactNode }) => children,
}));
vi.mock('@/components/Auth/SocialAuthButtons', () => ({ SocialAuthButtons: () => null }));

const session = { access_token: 'test-token', user: { id: 1, name: 'Test Owner', email: 'user@example.com', role: 'owner' } };
const profile = { user: { ...session.user, organization: { name: 'Test Org', timezone: 'UTC' } } };
const later = <T,>(value: T) => new Promise<T>((resolve) => setTimeout(() => resolve(value), 20));

const stub: AxiosAdapter = async (config) => {
  // no web phone for this user: the widget then starts no SIP stack
  const bodies: Record<string, unknown> = { '/profile': profile, '/webphone/config': { data: null } };
  return { data: bodies[config.url ?? ''] ?? { data: [] }, status: 200, statusText: 'OK', headers: {}, config };
};

async function signInWithPassword() {
  fireEvent.input(await screen.findByLabelText('Email'), { target: { value: 'user@example.com' } });
  fireEvent.input(screen.getByLabelText('Password'), { target: { value: 'test-password' } });
  screen.getByRole('button', { name: 'Log In' }).click();
}

// every app a test started, so a failing test does not leave one on screen for the next
const mounted: Array<() => void> = [];

/** The whole app as main.tsx builds it, on the real router. */
async function startApp() {
  const { router } = await import('@/router');
  await import('@/pages/Profile'); // warm the lazy chunk: a cold transform can take longer than a wait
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
  const at = (path: string) => waitFor(() => expect(router.state.location.pathname + router.state.location.search).toBe(path));
  const stop = () => { if (host.isConnected) { root.unmount(); host.remove(); } };
  mounted.push(stop);
  return { router, at, stop };
}

async function openProfile(app: Awaited<ReturnType<typeof startApp>>, path = '/ui/profile') {
  await app.router.navigate(path);
  // the lazy page must be on screen: until then React still shows the dashboard
  await screen.findByText(/Profile Settings/);
}

describe('leaving and coming back (real router, real app)', () => {
  const realLocation = window.location;

  beforeEach(async () => {
    localStorage.clear();
    sessionStorage.clear();
    window.history.replaceState(null, '', '/ui/login');
    vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
    vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {} }));
    // no act(): React schedules urgent updates and transitions as it does in the browser
    vi.stubGlobal('IS_REACT_ACT_ENVIRONMENT', false);
    vi.spyOn(console, 'log').mockImplementation(() => {});
    vi.spyOn(authService, 'login').mockImplementation(() => later(session as never));
    vi.spyOn(authService, 'me').mockImplementation(() => later(session.user as never));
    vi.spyOn(authService, 'logout').mockImplementation(() => later(undefined as never));
    api.defaults.adapter = stub;
    // the router is one object for the whole file: every test starts from the same address
    await (await import('@/router')).router.navigate('/ui/login');
  });

  afterEach(() => {
    mounted.splice(0).forEach((stop) => stop());
    Object.defineProperty(window, 'location', { configurable: true, value: realLocation });
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
  });

  it('lands on the dashboard after a sign-out from a protected page', async () => {
    const app = await startApp();
    await signInWithPassword();
    await app.at('/ui/dashboard');
    await openProfile(app);

    fireEvent.keyDown(await screen.findByRole('button', { name: /Test Owner/ }), { key: 'Enter' });
    (await screen.findByRole('menuitem', { name: 'Logout' })).click();
    await app.at('/ui/login');
    await screen.findByLabelText('Email');
    expect(app.router.state.location.state).toBeNull();
    expect(sessionStorage.getItem('opbx_return_to')).toBeNull();

    await signInWithPassword();
    await waitFor(() => expect(app.router.state.location.pathname).not.toBe('/ui/login'));
    expect(app.router.state.location.pathname).toBe('/ui/dashboard');
    app.stop();
  });

  it('navigates once after a sign-in, so it cannot override a later navigation', async () => {
    const app = await startApp();
    const arrivals: string[] = [];
    const unsubscribe = app.router.subscribe(({ location }) => {
      if (location.pathname === '/ui/login') return; // where the test started
      arrivals.push(location.pathname);
      if (arrivals.length === 1) queueMicrotask(() => void app.router.navigate('/ui/profile'));
    });
    await signInWithPassword();
    await screen.findByText(/Profile Settings/);
    unsubscribe();
    expect(arrivals).toEqual(['/ui/dashboard', '/ui/profile']);
    app.stop();
  });

  it('returns to its page when the session check fails with a server error on page load', async () => {
    localStorage.setItem('opbx_token', session.access_token);
    localStorage.setItem('opbx_user', JSON.stringify(session.user));
    const logged = vi.spyOn(console, 'error').mockImplementation(() => {}); // asserted below
    vi.spyOn(authService, 'me').mockImplementation(
      () => new Promise((_resolve, reject) => setTimeout(() => reject({ response: { status: 500 } }), 20)),
    );
    const { router } = await import('@/router');
    await router.navigate('/ui/profile?tab=security');

    const app = await startApp();
    await app.at('/ui/login');
    expect(logged).toHaveBeenCalledWith('[AuthContext] Auth verification failed:', expect.anything());
    await signInWithPassword();
    await app.at('/ui/profile?tab=security');
    app.stop();
  });

  it('returns to its page after the session expired under the user', async () => {
    let app = await startApp();
    await app.router.navigate('/ui/login');
    await signInWithPassword();
    await app.at('/ui/dashboard');
    await openProfile(app, '/ui/profile?tab=security');

    // record the full page load the 401 handler asks for (jsdom cannot perform it)
    const loads: string[] = [];
    Object.defineProperty(window, 'location', {
      configurable: true,
      value: {
        get pathname() { return realLocation.pathname; },
        get search() { return realLocation.search; },
        get hash() { return realLocation.hash; },
        get origin() { return realLocation.origin; },
        set href(url: string) { loads.push(url); },
      },
    });
    const unauthorized: AxiosAdapter = (config) => Promise.reject({ config, response: { status: 401 } });
    await expect(api.get('/voicemails', { adapter: unauthorized })).rejects.toBeDefined();
    expect(loads).toEqual(['/ui/login']);
    Object.defineProperty(window, 'location', { configurable: true, value: realLocation });

    // the page load: everything in memory is gone, only storage stays
    app.stop();
    await app.router.navigate('/ui/login');
    app = await startApp();
    await signInWithPassword();
    await app.at('/ui/profile?tab=security');
    app.stop();
  });
});
