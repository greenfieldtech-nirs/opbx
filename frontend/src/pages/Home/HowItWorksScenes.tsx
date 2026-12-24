import type { CSSProperties } from 'react';
import styles from './HowItWorks.module.css';

const BLUE = '#3C83F6';
const GREEN = '#4ADE80';
const MUTED = '#94a3b8';
const TEXT = '#e5edf9';
const PANEL = '#19222f';

const at = (seconds: number) => ({ '--d': `${seconds}s` }) as CSSProperties;

function Tick({ x, y, delay }: { x: number; y: number; delay: number }) {
  return (
    <g transform={`translate(${x},${y})`}>
      <g className={styles.pop} style={at(delay)}>
        <circle r={9} fill={GREEN} />
        <path d="M-4,0L-1,3.5L4.5,-3.5" fill="none" stroke="#0b2a17" strokeWidth={2.4} strokeLinecap="round" strokeLinejoin="round" />
      </g>
    </g>
  );
}

const INSTALL = ['Answer a few questions', 'Services started', 'Owner account created'];

export function StartScene() {
  return (
    <svg className={styles.scene} viewBox="0 0 360 230" role="img" aria-label="One install command runs and OPBX comes up">
      <rect x={14} y={12} width={332} height={206} rx={12} fill={PANEL} stroke={BLUE} strokeOpacity={0.5} />
      <path d="M14,40H346" stroke={BLUE} strokeOpacity={0.3} />
      {[32, 48, 64].map((x) => (
        <circle key={x} cx={x} cy={26} r={4.5} fill={MUTED} fillOpacity={0.5} />
      ))}
      <text className={`${styles.mono} ${styles.type}`} style={at(0.3)} x={32} y={68} fontSize={17} fill={TEXT}>
        $ ./install.sh
      </text>
      {INSTALL.map((line, i) => (
        <g key={line}>
          <Tick x={41} y={95 + i * 27} delay={1.6 + i * 0.7} />
          <text className={styles.show} style={at(1.5 + i * 0.7)} x={60} y={100 + i * 27} fontSize={16} fill="#c9d6ea">
            {line}
          </text>
        </g>
      ))}
      <g className={styles.slide} style={at(3.8)}>
        <rect x={32} y={172} width={296} height={34} rx={17} fill={GREEN} fillOpacity={0.16} stroke={GREEN} />
        <text x={180} y={195} fontSize={17} fontWeight={700} textAnchor="middle" fill={GREEN}>
          OPBX is up
        </text>
      </g>
    </svg>
  );
}

const PARTS = [
  { label: 'Numbers', x: 62, y: 48 },
  { label: 'AI agents', x: 298, y: 48 },
  { label: 'Your team', x: 62, y: 182 },
  { label: 'Your CRM', x: 298, y: 182 },
];

export function ConnectScene() {
  return (
    <svg className={styles.scene} viewBox="0 0 360 230" role="img" aria-label="Phone numbers, AI agents, your team and your CRM connect to OPBX">
      {PARTS.map(({ label, x, y }, i) => (
        <g key={label}>
          <path
            className={styles.draw}
            style={at(0.9 + i * 0.8)}
            d={`M${x},${y}L180,115`}
            pathLength={1}
            strokeDasharray={1}
            stroke={BLUE}
            strokeWidth={2.5}
          />
          <circle
            className={styles.packet}
            style={{ ...at(1.5 + i * 0.8), offsetPath: `path("M${x},${y}L180,115")` }}
            r={5}
            fill="#7fb0ff"
          />
        </g>
      ))}
      <circle className={styles.ring} style={at(3.9)} cx={180} cy={115} r={42} fill="none" stroke={GREEN} strokeWidth={3} />
      <circle cx={180} cy={115} r={42} fill="#1b2a44" stroke={BLUE} strokeWidth={3} />
      <text x={180} y={122} fontSize={20} fontWeight={700} textAnchor="middle" fill={TEXT}>
        OPBX
      </text>
      {PARTS.map(({ label, x, y }, i) => (
        <g key={label}>
          <g className={styles.pop} style={at(0.4 + i * 0.8)}>
            <rect x={x - 54} y={y - 21} width={108} height={42} rx={21} fill={PANEL} stroke={BLUE} strokeWidth={1.5} />
            <text x={x} y={y + 6} fontSize={17} fontWeight={600} textAnchor="middle" fill={TEXT}>
              {label}
            </text>
          </g>
          <Tick x={x + 48} y={y - 18} delay={1.5 + i * 0.8} />
        </g>
      ))}
    </svg>
  );
}

const CALLS = [
  { call: 'Opening hours?', by: 'AI agent' },
  { call: 'New order', by: 'Sales team' },
  { call: 'After-hours call', by: 'AI agent' },
];
const BARS = [16, 24, 21, 33, 40, 52];

export function LiveScene() {
  return (
    <svg className={styles.scene} viewBox="0 0 360 230" role="img" aria-label="Calls come in, AI agents and your team answer them, and answered calls grow">
      {CALLS.map(({ call, by }, i) => (
        <g key={call} className={styles.slide} style={at(0.3 + i * 1.1)}>
          <rect x={14} y={12 + i * 46} width={332} height={38} rx={10} fill={PANEL} stroke={BLUE} strokeOpacity={0.5} />
          <circle className={styles.ring} style={at(0.5 + i * 1.1)} cx={35} cy={31 + i * 46} r={8} fill={BLUE} />
          <circle cx={35} cy={31 + i * 46} r={6} fill={BLUE} />
          <text x={54} y={37 + i * 46} fontSize={16} fill={TEXT}>
            {call}
          </text>
          <text className={styles.show} style={at(1.1 + i * 1.1)} x={308} y={37 + i * 46} fontSize={16} fontWeight={600} textAnchor="end" fill={GREEN}>
            {by}
          </text>
          <Tick x={327} y={31 + i * 46} delay={1.1 + i * 1.1} />
        </g>
      ))}
      <text x={14} y={210} fontSize={16} fill={MUTED}>
        Answered calls
      </text>
      <path d="M150,216H346" stroke={MUTED} strokeOpacity={0.4} />
      {BARS.map((height, i) => (
        <rect
          key={height}
          className={styles.grow}
          style={at(3.3 + i * 0.2)}
          x={156 + i * 32}
          y={215 - height}
          width={22}
          height={height}
          rx={3}
          fill={i === BARS.length - 1 ? GREEN : BLUE}
        />
      ))}
    </svg>
  );
}
