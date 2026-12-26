import { render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { Sidebar } from '../Sidebar'

const auth = vi.hoisted(() => ({ value: {} as any }))
vi.mock('@/hooks/useAuth', () => ({ useAuth: () => auth.value }))

const renderAs = (role: string) => {
  auth.value = { user: { name: 'Test', role } }
  render(
    <MemoryRouter initialEntries={['/ui/auto-dialer/campaigns']}>
      <Sidebar />
    </MemoryRouter>
  )
}

describe('Sidebar group headings', () => {
  beforeEach(() => localStorage.clear())

  it('hides a heading when the role can see none of its links', () => {
    renderAs('reporter')
    expect(screen.getByText('Auto Dialer')).toBeInTheDocument()
    expect(screen.getByText('AI Configuration')).toBeInTheDocument()
    expect(screen.queryByText('Security')).not.toBeInTheDocument()
  })

  it('keeps the heading when the role can see its links', () => {
    renderAs('owner')
    expect(screen.getByText('Security')).toBeInTheDocument()
    expect(screen.getByText('Inbound Blacklist')).toBeInTheDocument()
  })
})

describe('Sidebar Voicemail link', () => {
  beforeEach(() => localStorage.clear())

  it.each([
    ['owner', 'Dashboard'],
    ['pbx_admin', 'Dashboard'],
    ['pbx_user', 'Dashboard'],
    ['reporter', 'Dashboard'],
    ['supervisor', 'Call Logs'],
  ])('is shown to %s, after %s', (role, previous) => {
    auth.value = { user: { name: 'Test', role } }
    render(
      <MemoryRouter initialEntries={['/ui/voicemail']}>
        <Sidebar />
      </MemoryRouter>
    )
    const links = screen.getAllByRole('link')
    const at = links.findIndex((link) => link.textContent === 'Voicemail')
    expect(links[at]).toHaveAttribute('href', '/ui/voicemail')
    expect(links[at - 1]).toHaveTextContent(previous)
  })
})
