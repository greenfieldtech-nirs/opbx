import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { DestinationStatusCell } from '../DestinationStatusCell';

describe('DestinationStatusCell', () => {
  it('shows why an invalid destination was refused', () => {
    render(
      <DestinationStatusCell destination={{ status: 'invalid', status_label: 'Invalid', last_error: 'not_whitelisted' }} />,
    );
    expect(screen.getByText('Invalid')).toBeInTheDocument();
    expect(screen.getByText('No whitelist rule for this number')).toBeInTheDocument();
  });

  it('shows no reason for a destination that is not invalid', () => {
    render(
      <DestinationStatusCell destination={{ status: 'pending', status_label: 'Pending', last_error: 'timeout' }} />,
    );
    expect(screen.queryByText('timeout')).not.toBeInTheDocument();
  });
});
