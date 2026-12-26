import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { CdrDetailsDialog } from '../CdrDetailsDialog';
import type { CallDetailRecord } from '@/types/api.types';

function renderDialog(flags: Pick<CallDetailRecord, 'went_to_voicemail'>) {
  const cdr = {
    id: 1,
    call_id: 'call-1',
    from: '+12025550100',
    to: '+12025550101',
    disposition: 'NOANSWER',
    session_timestamp: '2026-01-02T10:00:00Z',
    ...flags,
  } as CallDetailRecord;
  render(<CdrDetailsDialog cdr={cdr} open onOpenChange={() => {}} />);
}

describe('CdrDetailsDialog voicemail badge', () => {
  it('shows beside the disposition when the call went to voicemail', () => {
    renderDialog({ went_to_voicemail: true });
    expect(screen.getByText('Voicemail').parentElement).toHaveTextContent('NOANSWER');
  });

  it.each([{ went_to_voicemail: false }, {}])('is absent for %o', (flags) => {
    renderDialog(flags);
    expect(screen.getByText('NOANSWER')).toBeInTheDocument();
    expect(screen.queryByText('Voicemail')).toBeNull();
  });
});
