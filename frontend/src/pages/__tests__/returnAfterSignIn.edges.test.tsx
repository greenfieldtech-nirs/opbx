import { StrictMode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, renderHook, screen, waitFor } from '@testing-library/react';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { AxiosAdapter } from 'axios';
import Auth0Callback from '@/pages/Auth0Callback';
import { AuthProvider, useAuth } from '@/context/AuthContext';
import api from '@/services/api';
import { auth0Service } from '@/services/auth0.service';
import { authService } from '@/services/auth.service';
import { storage } from '@/utils/storage';
import { readReturnTo, saveReturnTo } from '@/utils/returnTo';

const LINK = '/ui/voicemail?message=42';
const DASHBOARD = '/ui/dashboard';

describe('stored return address (SR-45), more forms', () => {
  beforeEach(() => sessionStorage.clear());

  it.each([
    '',
    '/',
    '/ui',
    '/UI/voicemail',
    ' /ui/voicemail',
    '\t//evil.example',
    '/\t/evil.example',
    'data:text/html,x',
    'JavaScript:alert(1)',
    '/ui/%2f%2fevil.example',
    '/ui/%5cevil.example',
    '/ui/..//evil.example',
    '/ui/%2E%2E%2F%2Fevil.example',
    '/ui/LOGIN',
    '/ui/Auth/onboarding?email=x',
    '/ui/register#x',
    '/ui/invite?token=x',
    '/ui/login/',
    '/ui/login?next=/ui/voicemail',
    '/ui/../status',
    '/ui/%2e%2e/status',
    '/ui/..',
    '/ui/./login',
    '/ui/lo\tgin',
    '/ui/../\t/evil.example',
    '/ui/voice\nmail',
  ])('reads %j as the dashboard', (value) => {
    sessionStorage.setItem('opbx_return_to', value);
    expect(readReturnTo()).toBe(DASHBOARD);
  });

  it('drops an older target when the newly requested page is refused', () => {
    saveReturnTo({ pathname: '/ui/voicemail', search: '?message=42', hash: '' });
    saveReturnTo({ pathname: '/ui', search: '', hash: '' });
    expect(sessionStorage.getItem('opbx_return_to')).toBeNull();
  });

  it.each([LINK, '/ui/loginhistory', '/ui/voicemail?message=42#top'])('keeps %s', (value) => {
    const url = new URL(value, 'https://app.example');
    saveReturnTo(url);
    expect(readReturnTo()).toBe(value);
  });
});

describe('a session the user ends stores no target', () => {
  const originalLocation = window.location;
  const session = { access_token: 'test-token', user: { id: 1, email: 'user@example.com' } };
  const unauthorized: AxiosAdapter = (config) => Promise.reject({ config, response: { status: 401 } });
  const failingRequest = () => api.get('/voicemails', { adapter: unauthorized }).catch(() => {});

  function renderAuth() {
    return renderHook(() => useAuth(), {
      wrapper: ({ children }) => (
        <QueryClientProvider client={new QueryClient()}>
          <AuthProvider>{children}</AuthProvider>
        </QueryClientProvider>
      ),
    });
  }

  beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
    vi.spyOn(console, 'log').mockImplementation(() => {});
    vi.spyOn(console, 'debug').mockImplementation(() => {});
    Object.defineProperty(window, 'location', {
      configurable: true,
      value: { pathname: '/ui/voicemail', search: '?message=42', hash: '', href: '', origin: originalLocation.origin },
    });
  });

  afterEach(() => {
    vi.restoreAllMocks();
    Object.defineProperty(window, 'location', { configurable: true, value: originalLocation });
  });

  it('for a 401 that arrives after sign-out', async () => {
    await failingRequest();
    expect(sessionStorage.getItem('opbx_return_to')).toBeNull();
  });

  it('for a 401 that arrives during sign-out, and stores again for a later expiry', async () => {
    vi.spyOn(authService, 'me').mockResolvedValue(session.user as never);
    // a request still in flight fails before the sign-out request answers
    let storedDuringSignOut: string | null = '';
    vi.spyOn(authService, 'logout').mockImplementation(async () => {
      await failingRequest();
      storedDuringSignOut = sessionStorage.getItem('opbx_return_to');
    });
    storage.setToken(session.access_token);
    const { result } = renderAuth();

    await act(() => result.current.logout());
    expect(storedDuringSignOut).toBeNull();

    storage.setToken(session.access_token);
    await failingRequest();
    expect(sessionStorage.getItem('opbx_return_to')).toBe(LINK);
  });

  it.each([
    ['fails on the server', { status: 500 }],
    ['times out', undefined],
  ])('for a sign-out request that %s, after which a later expiry is stored again', async (_name, response) => {
    const logged = vi.spyOn(console, 'error').mockImplementation(() => {}); // asserted below
    vi.spyOn(authService, 'me').mockResolvedValue(session.user as never);
    const realAdapter = api.defaults.adapter;
    let fail = () => {};
    // the request stays open until the test lets it fail: a slow sign-out
    api.defaults.adapter = (config) => new Promise((_resolve, reject) => {
      fail = () => reject(Object.assign(new Error('sign-out failed'), { config, response }));
    });
    storage.setToken(session.access_token);
    const { result } = renderAuth();

    const signingOut = result.current.logout();
    await waitFor(() => expect(api.defaults.adapter).toBeDefined());
    await new Promise((resolve) => setTimeout(resolve, 0));
    saveReturnTo({ pathname: '/ui/voicemail', search: '?message=42', hash: '' });
    expect(sessionStorage.getItem('opbx_return_to')).toBeNull();
    await act(async () => { fail(); await signingOut; });
    api.defaults.adapter = realAdapter;
    expect(logged).toHaveBeenCalledWith('Logout failed:', expect.any(Error));

    storage.setToken(session.access_token);
    await failingRequest();
    expect(sessionStorage.getItem('opbx_return_to')).toBe(LINK);
  });

  it('for registration, which also drops a leftover target', async () => {
    sessionStorage.setItem('opbx_return_to', LINK);
    vi.spyOn(authService, 'register').mockResolvedValue(session as never);
    const { result } = renderAuth();

    await act(() => result.current.register({} as never));
    expect(sessionStorage.getItem('opbx_return_to')).toBeNull();
  });
});

function Page() {
  const { pathname } = useLocation();
  return <p data-testid="page">{pathname}</p>;
}

describe('Auth0 results other than a sign-in go where they did, and keep the target', () => {
  beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
    sessionStorage.setItem('opbx_return_to', LINK);
    vi.spyOn(console, 'log').mockImplementation(() => {});
  });
  afterEach(() => vi.restoreAllMocks());

  const failure = (code: string) => ({
    error: { code, message: 'refused' },
    profile: { email: 'user@example.com', provider: 'google', onboarding_id: 'o1', name: 'User' },
  });

  it.each([
    ['register', failure('AUTH0_REGISTRATION_REQUIRED'), '/ui/auth/onboarding'],
    ['invite mismatch', failure('INVITE_EMAIL_MISMATCH'), '/ui/login'],
    ['unverified email', failure('AUTH0_EMAIL_UNVERIFIED'), '/ui/login'],
    ['link mismatch', failure('AUTH0_LINK_EMAIL_MISMATCH'), '/ui/profile'],
    ['already linked', failure('AUTH0_LINK_ALREADY_LINKED'), '/ui/profile'],
    ['invalid invitation', failure('INVITE_INVALID_USER'), '/ui/login'],
    ['expired invitation', failure('INVITE_EXPIRED_OR_INVALID'), '/ui/login'],
    ['unknown error', failure('SOMETHING_ELSE'), '/ui/login'],
    ['linked', { message: 'linked' }, '/ui/profile'],
    ['request failure', null, '/ui/login'],
  ])('%s', async (_name, result, destination) => {
    vi.spyOn(auth0Service, 'callback').mockImplementation(() =>
      result ? Promise.resolve(result as never) : Promise.reject(new Error('network')),
    );
    render(
      <StrictMode>
        <QueryClientProvider client={new QueryClient()}>
          <MemoryRouter initialEntries={['/ui/auth/callback?code=c&state=s']}>
            <AuthProvider>
              <Routes>
                <Route path="/ui/auth/callback" element={<Auth0Callback />} />
                <Route path="*" element={<Page />} />
              </Routes>
            </AuthProvider>
          </MemoryRouter>
        </QueryClientProvider>
      </StrictMode>,
    );
    await waitFor(() => expect(screen.getByTestId('page')).toHaveTextContent(destination), { timeout: 10_000 });
    expect(sessionStorage.getItem('opbx_return_to')).toBe(LINK);
  });
});
