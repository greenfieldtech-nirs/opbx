import { StrictMode } from 'react';
import { act, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { CallFlowAnimation } from '../CallFlowAnimation';
import { createCallFlowTimeline } from '../callFlowTimeline';

vi.mock('../callFlowTimeline', () => ({ createCallFlowTimeline: vi.fn() }));

const timeline = { pause: vi.fn(), resume: vi.fn(), revert: vi.fn() };
let observers: ((entries: { isIntersecting: boolean }[]) => void)[];
const scroll = (isIntersecting: boolean) => act(() => observers.forEach((notify) => notify([{ isIntersecting }])));
const setReducedMotion = (matches: boolean) => vi.stubGlobal('matchMedia', () => ({ matches }));

beforeEach(() => {
  vi.clearAllMocks();
  vi.mocked(createCallFlowTimeline).mockReturnValue(timeline as any);
  observers = [];
  setReducedMotion(false);
  vi.stubGlobal(
    'IntersectionObserver',
    class {
      constructor(private notify: (typeof observers)[number]) {}
      observe() {
        observers.push(this.notify);
      }
      disconnect() {
        observers = observers.filter((o) => o !== this.notify);
      }
    },
  );
});
afterEach(() => vi.unstubAllGlobals());

describe('CallFlowAnimation', () => {
  it('starts when it comes on screen, pauses off screen and resumes', async () => {
    render(<CallFlowAnimation />);
    expect(screen.getByRole('img', { name: /animated opbx call flow/i })).toBeInTheDocument();
    scroll(false);
    expect(createCallFlowTimeline).not.toHaveBeenCalled();

    scroll(true);
    await waitFor(() => expect(createCallFlowTimeline).toHaveBeenCalledTimes(1));
    scroll(false);
    expect(timeline.pause).toHaveBeenCalledTimes(1);
    scroll(true);
    expect(timeline.resume).toHaveBeenCalledTimes(1);
    expect(createCallFlowTimeline).toHaveBeenCalledTimes(1);
  });

  it('runs one timeline under StrictMode and reverts it on unmount', async () => {
    const { unmount } = render(<CallFlowAnimation />, { wrapper: StrictMode });
    scroll(true);
    await waitFor(() => expect(createCallFlowTimeline).toHaveBeenCalledTimes(1));
    unmount();
    expect(timeline.revert).toHaveBeenCalledTimes(1);
    expect(observers).toHaveLength(0);
  });

  it('shows the finished handoff, with no timeline, for reduced motion', () => {
    setReducedMotion(true);
    render(<CallFlowAnimation />);
    expect(screen.getByText('› human takes over · context attached')).toBeInTheDocument();
    expect(observers).toHaveLength(0);
  });

  it('falls back to the static view when the timeline cannot start', async () => {
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    vi.mocked(createCallFlowTimeline).mockImplementation(() => {
      throw new Error('no animation');
    });
    render(<CallFlowAnimation />);
    scroll(true);
    expect(await screen.findByText('› human takes over · context attached')).toBeInTheDocument();
  });

  it('gives two copies different ids', () => {
    const { container } = render(
      <>
        <CallFlowAnimation />
        <CallFlowAnimation />
      </>,
    );
    const ids = [...container.querySelectorAll('[id]')].map((el) => el.id);
    expect(ids.length).toBeGreaterThan(0);
    expect(new Set(ids).size).toBe(ids.length);
  });
});
