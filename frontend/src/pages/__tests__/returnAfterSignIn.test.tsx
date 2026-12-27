import { StrictMode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { AxiosAdapter } from 'axios';
import Login from '@/pages/Login';
import Auth0Callback from '@/pages/Auth0Callback';
import { ProtectedRoute } from '@/components/Auth/ProtectedRoute';
import { AuthProvider } from '@/context/AuthContext';
import api from '@/services/api';
import { authService } from '@/services/auth.service';
import { auth0Service } from '@/services/auth0.service';
import { storage } from '@/utils/storage';

vi.mock('@nauverse/react-aurora-background', () => ({
  AuroraBackgroundProvider: ({ children }: { children: React.ReactNode }) => children,
}));
vi.mock('@/components/Auth/SocialAuthButtons', () => ({ SocialAuthButtons: () => null }));

const LINK = '/ui/voicemail?message=42';
const DASHBOARD = '/ui/dashboard';
const session = { access_token: 'test-token', user: { id: 1, email: 'user@example.com' } };

function Page() {
  const { pathname, search } = useLocation();
  return <p data-testid="page">{pathname + search}</p>;
}

function renderApp(entry: string | { pathname: string; state: unknown }) {
  return render(
    <StrictMode>
      <QueryClientProvider client={new QueryClient()}>
        <MemoryRouter initialEntries={[entry]}>
          <AuthProvider>
            <Routes>
              <Route path="/ui/login" element={<Login />} />
              <Route path="/ui/auth/callback" element={<Auth0Callback />} />
              <Route path="/ui/voicemail" element={<ProtectedRoute><Page /></ProtectedRoute>} />
              <Route path="*" element={<Page />} />
            </Routes>
          </AuthProvider>
        </MemoryRouter>
      </QueryClientProvider>
    </StrictMode>,
  );
}

async function signInWithPassword() {
  fireEvent.input(await screen.findByLabelText('Email'), { target: { value: 'user@example.com' } });
  fireEvent.input(screen.getByLabelText('Password'), { target: { value: 'test-password' } });
  fireEvent.click(screen.getByRole('button', { name: 'Log In' }));
}

async function arrivedAt(path: string) {
  await waitFor(() => expect(screen.getByTestId('page')).toHaveTextContent(path));
}

/** Signs in on a fresh visit of the login page and returns where the user landed. */
async function laterSignInLandsOn(path: string) {
  storage.clearAll();
  renderApp('/ui/login');
  await signInWithPassword();
  await arrivedAt(path);
}

describe('return to the requested page after sign-in', () => {
  const originalLocation = window.location;

  beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
    // jsdom lacks it; the "Remember me" checkbox needs it
    vi.stubGlobal('ResizeObserver', class { observe() {} unobserve() {} disconnect() {} });
    vi.spyOn(console, 'log').mockImplementation(() => {});
    vi.spyOn(authService, 'login').mockResolvedValue(session as never);
    vi.spyOn(authService, 'me').mockResolvedValue(session.user as never);
  });

  afterEach(() => {
    vi.restoreAllMocks();
    Object.defineProperty(window, 'location', { configurable: true, value: originalLocation });
  });

  it('lands on the requested page after a password sign-in, and only that once', async () => {
    const first = renderApp(LINK);
    await signInWithPassword();
    await arrivedAt(LINK);
    first.unmount();

    await laterSignInLandsOn(DASHBOARD);
  });

  it('lands on the requested page after a social sign-in, and only that once', async () => {
    vi.spyOn(auth0Service, 'callback').mockResolvedValue(session as never);
    const before = renderApp(LINK);
    await screen.findByLabelText('Email');
    before.unmount(); // the browser leaves for the provider

    const back = renderApp('/ui/auth/callback?code=test-code&state=test-state');
    await arrivedAt(LINK);
    back.unmount();

    await laterSignInLandsOn(DASHBOARD);
  });

  it('lands on the requested page after the session expired', async () => {
    const location = { pathname: '/ui/voicemail', search: '?message=42', hash: '', href: '', origin: originalLocation.origin };
    Object.defineProperty(window, 'location', { configurable: true, value: location });
    storage.setToken('expired-token');
    const unauthorized: AxiosAdapter = (config) => Promise.reject({ config, response: { status: 401 } });
    await expect(api.get('/voicemails', { adapter: unauthorized })).rejects.toBeDefined();
    expect(location.href).toBe('/ui/login');
    Object.defineProperty(window, 'location', { configurable: true, value: originalLocation });

    renderApp('/ui/login'); // full page load: no router state
    await signInWithPassword();
    await arrivedAt(LINK);
  });

  it.each([
    'https://evil.example',
    '//evil.example',
    '/ui//evil.example',
    '/ui/\\evil',
    '/ui/%5Cevil',
    '/ui/%2F%2Fevil.example',
    '/ui/%E0%A4%A',
    'javascript:alert(1)',
    '/ui/login',
    '/ui/%6Cogin',
    '/ui/auth/callback?code=x',
  ])('falls back to the dashboard for %s', async (target) => {
    // as router state and as a tampered stored value
    sessionStorage.setItem('opbx_return_to', target);
    renderApp({ pathname: '/ui/login', state: { from: { pathname: target, search: '', hash: '' } } });
    await signInWithPassword();
    await arrivedAt(DASHBOARD);
  });
});
