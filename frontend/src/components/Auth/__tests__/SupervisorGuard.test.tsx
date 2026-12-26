import { render, screen } from '@testing-library/react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { describe, expect, it, vi } from 'vitest';
import { SupervisorGuard } from '../SupervisorGuard';

vi.mock('@/hooks/useAuth', () => ({ useAuth: () => ({ user: { role: 'supervisor' } }) }));

describe('SupervisorGuard', () => {
  it('lets a supervisor open Voicemail', () => {
    render(
      <MemoryRouter initialEntries={['/ui/voicemail?message=42']}>
        <Routes>
          <Route path="/ui/voicemail" element={<SupervisorGuard>messages</SupervisorGuard>} />
        </Routes>
      </MemoryRouter>,
    );
    expect(screen.getByText('messages')).toBeInTheDocument();
  });
});
