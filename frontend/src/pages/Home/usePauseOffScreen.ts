import { useEffect, useRef } from 'react';

/** Marks the element with data-offscreen while it is out of view, so its CSS can pause what plays inside. */
export function usePauseOffScreen<T extends HTMLElement>() {
  const ref = useRef<T>(null);

  useEffect(() => {
    const element = ref.current;
    if (!element) return;
    const observer = new IntersectionObserver((entries) =>
      element.toggleAttribute('data-offscreen', !entries[entries.length - 1].isIntersecting)
    );
    observer.observe(element);
    return () => observer.disconnect();
  }, []);

  return ref;
}
