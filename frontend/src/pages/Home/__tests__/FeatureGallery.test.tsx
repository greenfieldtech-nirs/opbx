import { fireEvent, render, screen, within } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { FeatureGallery, features } from '../FeatureGallery';

beforeEach(() => {
  vi.stubGlobal('matchMedia', () => ({ matches: false }));
  vi.stubGlobal('IntersectionObserver', class { observe() {} disconnect() {} });
});
afterEach(() => vi.unstubAllGlobals());

describe('FeatureGallery', () => {
  const shown = () => screen.getAllByRole('tab').findIndex((tab) => tab.getAttribute('aria-selected') === 'true');
  const button = (name: string) => screen.getByRole('button', { name });
  // jsdom has no AnimationEvent, so React listens for the prefixed name there.
  const timeUp = () => fireEvent(screen.getByTestId('slideshow-clock'), new Event('webkitAnimationEnd', { bubbles: true }));

  it('plays by itself, and pauses when the visitor picks a feature or steps', () => {
    render(<FeatureGallery />);
    timeUp();
    expect(shown()).toBe(1);
    // Picking the feature that is already showing pauses too.
    fireEvent.click(screen.getByRole('tab', { name: features[1].title }));
    fireEvent.click(button('Play slideshow'));
    fireEvent.click(button('Previous feature'));
    fireEvent.click(button('Play slideshow'));
    expect(shown()).toBe(0);
    fireEvent.click(button('Previous feature'));
    expect(shown()).toBe(features.length - 1);
    fireEvent.click(button('Play slideshow'));
    timeUp();
    expect(shown()).toBe(0);
    expect(button('Pause slideshow')).toBeInTheDocument();
  });

  it('enlarges the current screenshot, and pauses the slideshow', () => {
    render(<FeatureGallery />);
    fireEvent.click(button(`Enlarge the ${features[0].title} screenshot`));
    const lightbox = screen.getByRole('dialog', { name: features[0].title });
    expect(within(lightbox).getByRole('img', { name: `${features[0].title} in OPBX` })).toBeInTheDocument();
    fireEvent.click(within(lightbox).getByRole('button', { name: 'Close' }));
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    expect(button('Play slideshow')).toBeInTheDocument();
  });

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
