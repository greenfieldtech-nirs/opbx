import type { CSSProperties } from 'react';
import styles from './StoryCards.module.css';

export const BLUE = '#3C83F6';
export const GREEN = '#4ADE80';
export const MUTED = '#B3B3B3';
export const TEXT = '#F5F5F5';
export const PANEL = '#333333';

/** The moment a part of a scene appears, in seconds after its card starts to play. */
export const at = (seconds: number) => ({ '--d': `${seconds}s` }) as CSSProperties;

export function Tick({ x, y, delay }: { x: number; y: number; delay: number }) {
  return (
    <g transform={`translate(${x},${y})`}>
      <g className={styles.pop} style={at(delay)}>
        <circle r={9} fill={GREEN} />
        <path d="M-4,0L-1,3.5L4.5,-3.5" fill="none" stroke="#0b2a17" strokeWidth={2.4} strokeLinecap="round" strokeLinejoin="round" />
      </g>
    </g>
  );
}
