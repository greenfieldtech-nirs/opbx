import { fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { HowItWorks } from '../HowItWorks';

afterEach(() => vi.unstubAllGlobals());

describe('HowItWorks', () => {
  it('plays the steps one after another and starts again', () => {
    vi.stubGlobal('IntersectionObserver', class { observe() {} disconnect() {} });
    render(<HowItWorks />, { wrapper: MemoryRouter });
    const cards = screen.getAllByRole('listitem');
    const playing = () => cards.findIndex((card) => card.className.includes('playing'));
    // jsdom has no AnimationEvent, so React listens for the prefixed name there.
    const finish = () =>
      fireEvent(cards[playing()].querySelector('[class*="bar"]')!, new Event('webkitAnimationEnd', { bubbles: true }));

    const order = [playing()];
    for (let i = 0; i < 3; i++) {
      finish();
      order.push(playing());
    }
    expect(order).toEqual([0, 1, 2, 0]);
  });
});
