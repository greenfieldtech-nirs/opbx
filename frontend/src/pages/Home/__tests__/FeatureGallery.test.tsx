import { fireEvent, render, screen, within } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { FeatureGallery, features } from '../FeatureGallery';

describe('FeatureGallery', () => {
  it('shows a screenshot, badge and description for every feature', () => {
    render(<FeatureGallery />);
    for (const { title, description, status } of features) {
      fireEvent.mouseDown(screen.getByRole('tab', { name: title }));
      const panel = screen.getByRole('tabpanel', { name: title });
      expect(panel).toHaveAttribute('data-state', 'active');
      expect(within(panel).getByRole('img', { name: `${title} in OPBX` })).toHaveAttribute('src', expect.stringContaining('.webp'));
      expect(within(panel).getByText(description)).toBeInTheDocument();
      expect(within(panel).getByText(status === 'development' ? 'Under Development' : 'Production Ready')).toBeInTheDocument();
    }
  });
});
