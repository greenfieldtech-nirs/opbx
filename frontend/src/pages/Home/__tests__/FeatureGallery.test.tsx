import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { FeatureGallery, features } from '../FeatureGallery';

describe('FeatureGallery', () => {
  it('shows a screenshot, badge and description for every feature', () => {
    render(<FeatureGallery />);
    for (const { title, description, status } of features) {
      fireEvent.mouseDown(screen.getByRole('tab', { name: title }));
      expect(screen.getByRole('img', { name: `${title} in OPBX` })).toHaveAttribute('src', expect.stringContaining('.webp'));
      expect(screen.getByText(description)).toBeInTheDocument();
      expect(screen.getByText(status === 'development' ? 'Under Development' : 'Production Ready')).toBeInTheDocument();
    }
  });
});
