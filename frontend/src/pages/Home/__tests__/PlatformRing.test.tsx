import { render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { PlatformRing } from '../PlatformRing';
import { logoBox, PLATFORMS, ringSpot } from '../platformRingData';

afterEach(() => vi.unstubAllGlobals());

describe('PlatformRing', () => {
  it('shows every seat taken and the call connected for reduced motion', () => {
    vi.stubGlobal('matchMedia', () => ({ matches: true }));
    const { container } = render(<PlatformRing />);
    expect(screen.getByRole('img', { name: /more than 70 voice agent platforms/i })).toBeInTheDocument();
    expect(container.querySelectorAll('[data-part="platform"]')).toHaveLength(PLATFORMS.length);
    const agents = [...container.querySelectorAll('[data-part="agent"]')];
    expect(agents.map((agent) => agent.getAttribute('opacity'))).toEqual(['1', '1', '1', '1', '1']);
    expect(agents.map((agent) => agent.textContent)).toEqual(['Ultravox', 'Millis', 'Rapida', 'Fonio', 'Vapi']);
    expect(container.querySelector('[data-part="call-path"]')).toHaveAttribute('stroke-dashoffset', '0');
  });

  it('finds each logo in the sprite and draws the near side bigger', () => {
    expect(logoBox(0)).toBe('0 0 80 80');
    expect(logoBox(PLATFORMS.indexOf('Fonio'))).toBe('80 80 80 80');
    expect(ringSpot(0, Math.PI / 2).scale).toBeGreaterThan(ringSpot(0, -Math.PI / 2).scale);
  });
});
