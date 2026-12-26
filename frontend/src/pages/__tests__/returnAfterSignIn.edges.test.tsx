import { StrictMode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import Auth0Callback from '@/pages/Auth0Callback';
import { AuthProvider } from '@/context/AuthContext';
import { auth0Service } from '@/services/auth0.service';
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
  ])('reads %j as the dashboard', (value) => {
    sessionStorage.setItem('opbx_return_to', value);
    expect(readReturnTo()).toBe(DASHBOARD);
  });

  it.each([LINK, '/ui/loginhistory', '/ui/voicemail?message=42#top'])('keeps %s', (value) => {
    const url = new URL(value, 'https://app.example');
    saveReturnTo(url);
    expect(readReturnTo()).toBe(value);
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
    await waitFor(() => expect(screen.getByTestId('page')).toHaveTextContent(destination));
    expect(sessionStorage.getItem('opbx_return_to')).toBe(LINK);
  });
});
