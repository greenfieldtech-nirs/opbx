import { useEffect, useRef, useState } from 'react';
import type { Timeline } from 'animejs';

const REDUCED_MOTION = '(prefers-reduced-motion: reduce)';

/**
 * Plays an SVG scene while it is on screen. `load` must be a stable function that imports the timeline's
 * factory on demand. `still` asks for a static view: reduced motion, or the timeline could not start.
 */
export function useSceneTimeline(load: () => Promise<(svg: SVGSVGElement) => Timeline>) {
  const svgRef = useRef<SVGSVGElement>(null);
  const [still, setStill] = useState(() => window.matchMedia(REDUCED_MOTION).matches);

  useEffect(() => {
    const svg = svgRef.current;
    if (still || !svg) return;

    let timeline: Timeline | undefined;
    let visible = false;
    let requested = false;
    let unmounted = false;

    const start = async () => {
      try {
        const createTimeline = await load();
        if (unmounted) return;
        timeline = createTimeline(svg);
        if (!visible) timeline.pause();
      } catch (error) {
        console.warn('Animation could not start; showing the static view.', error);
        if (!unmounted) setStill(true);
      }
    };

    // Plays only while on screen. A hidden browser tab needs nothing here: anime.js and CSS both pause in it.
    const observer = new IntersectionObserver((entries) => {
      visible = entries[entries.length - 1].isIntersecting;
      svg.toggleAttribute('data-paused', !visible);
      if (visible) timeline?.resume();
      else timeline?.pause();
      if (visible && !requested) {
        requested = true;
        void start();
      }
    });
    observer.observe(svg);

    return () => {
      unmounted = true;
      observer.disconnect();
      timeline?.revert();
    };
  }, [still, load]);

  return { svgRef, still };
}
