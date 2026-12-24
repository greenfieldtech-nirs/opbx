import { useId } from 'react';
import logos from '@/assets/voice-agent-platforms.webp';
import { AGENT_SEATS, logoBox, ORBIT, PLATFORMS, ringSpot } from './platformRingData';
import { useSceneTimeline } from './useSceneTimeline';
import styles from './PlatformRing.module.css';

const BLUE = '#3C83F6';
const GREEN = '#4ADE80';
const SEAT = '0,-15 30,0 0,15 -30,0';

/** From the bottom up; the agent plane is drawn last, over the data lines. */
const LAYERS = [
  { label: 'connectivity', y: 545 },
  { label: 'voice core', y: 465 },
  { label: 'orchestration', y: 385 },
];
const AGENT_PLANE_Y = 300;

const TEAM = [
  { label: 'Dana · 202', x: 600, y: 300 },
  { label: 'Lee · 204', x: 300, y: 300 },
];
const SYSTEMS = [
  { label: 'CRM', x: 450, y: 225 },
  { label: 'Knowledge', x: 450, y: 300 },
];
/** Shown docked in the static view. */
const STILL_AGENTS = ['Ultravox', 'Millis', 'Rapida', 'Fonio', 'Vapi'].map((name) => PLATFORMS.indexOf(name));

function Slab({ y, label, main }: { y: number; label: string; main?: boolean }) {
  const top = `450,${y - 125} 700,${y} 450,${y + 125} 200,${y}`;
  return (
    <g>
      <polygon points={`200,${y} 450,${y + 125} 450,${y + 139} 200,${y + 14}`} fill={main ? BLUE : '#454545'} />
      <polygon points={`450,${y + 125} 700,${y} 700,${y + 14} 450,${y + 139}`} fill={main ? '#2563EB' : '#3A3A3A'} />
      <polygon points={top} fill={main ? '#2A3950' : '#262626'} fillOpacity={0.94} />
      <g stroke={BLUE} strokeOpacity={0.18}>
        {[62.5, 125, 187.5].map((d) => (
          <g key={d}>
            <line x1={450 + d} y1={y - 125 + d / 2} x2={200 + d} y2={y + d / 2} />
            <line x1={450 - d} y1={y - 125 + d / 2} x2={700 - d} y2={y + d / 2} />
          </g>
        ))}
      </g>
      <polygon points={top} fill="none" stroke={BLUE} strokeOpacity={0.2} strokeWidth={6} />
      <polygon points={top} fill="none" stroke={BLUE} strokeWidth={1.6} />
      <text className={`${styles.layer} ${main ? styles.main : ''}`} x={438} y={y + 153}>
        {label}
      </text>
    </g>
  );
}

function Logo({ platform, r, part }: { platform: number; r: number; part?: string }) {
  return (
    <svg data-part={part} x={-r} y={-r} width={r * 2} height={r * 2} viewBox={logoBox(platform)}>
      <image href={logos} width={640} height={480} />
    </svg>
  );
}

type SceneProps = {
  svgRef: React.RefObject<SVGSVGElement | null>;
  /** Show every seat taken and the call connected, instead of the empty plane the timeline starts from. */
  still: boolean;
};

function Scene({ svgRef, still }: SceneProps) {
  const id = useId();
  const shown = still ? 1 : 0;

  return (
    <svg
      ref={svgRef}
      className={styles.scene}
      viewBox="0 30 900 710"
      role="img"
      aria-label="More than 70 voice agent platforms circle the OPBX agent plane. One by one they take seats beside your team and your business systems, and an inbound call is routed to one of them."
    >
      <defs>
        <pattern id={`${id}dots`} width={36} height={18} patternUnits="userSpaceOnUse">
          <circle cx={9} cy={4.5} r={1.4} fill={BLUE} />
          <circle cx={27} cy={13.5} r={1.4} fill={BLUE} />
        </pattern>
        <radialGradient id={`${id}fade`}>
          <stop offset={0.3} stopColor="#fff" stopOpacity={0.6} />
          <stop offset={1} stopColor="#fff" stopOpacity={0} />
        </radialGradient>
        <mask id={`${id}floor`}>
          <ellipse cx={450} cy={620} rx={430} ry={120} fill={`url(#${id}fade)`} />
        </mask>
        <linearGradient id={`${id}beam`} x1={0} y1={1} x2={0} y2={0}>
          <stop offset={0} stopColor={BLUE} stopOpacity={0.5} />
          <stop offset={1} stopColor={BLUE} stopOpacity={0} />
        </linearGradient>
        <clipPath id={`${id}plane`}>
          <polygon points="450,175 700,300 450,425 200,300" />
        </clipPath>
      </defs>

      <rect y={500} width={900} height={240} fill={`url(#${id}dots)`} mask={`url(#${id}floor)`} />
      <ellipse {...ORBIT} fill="none" stroke={BLUE} strokeOpacity={0.45} strokeWidth={1.5} />
      <ellipse {...ORBIT} rx={361} ry={163} fill="none" stroke={BLUE} strokeOpacity={0.15} />

      {LAYERS.map((layer) => (
        <Slab key={layer.label} {...layer} />
      ))}
      {[200, 700].map((x) => (
        <line key={x} className={styles.flow} x1={x} y1={545} x2={x} y2={314} stroke="#60A5FA" strokeWidth={2.5} />
      ))}
      <Slab y={AGENT_PLANE_Y} label="agent plane" main />
      <g clipPath={`url(#${id}plane)`}>
        <line data-part="scan" x1={450} y1={175} x2={700} y2={300} stroke="#60A5FA" strokeWidth={16} opacity={0} />
      </g>

      {AGENT_SEATS.map(({ x, y }) => (
        <g key={`${x},${y}`} transform={`translate(${x},${y})`}>
          <polygon points={SEAT} fill="none" stroke={BLUE} strokeOpacity={0.8} strokeDasharray="4 4" />
          <polygon data-part="taken" points={SEAT} fill={BLUE} fillOpacity={0.25} stroke={BLUE} opacity={shown} />
          <ellipse data-part="seat-ring" rx={34} ry={17} fill="none" stroke="#60A5FA" strokeWidth={2} opacity={0} />
        </g>
      ))}
      {SYSTEMS.map(({ label, x, y }) => (
        <g key={label} transform={`translate(${x},${y})`}>
          <polygon points={SEAT} fill="#B3B3B3" fillOpacity={0.1} stroke="#B3B3B3" strokeOpacity={0.5} />
          <path d="M-14,-36V-8A14,5 0 0 0 14,-8V-36Z" fill="#737373" />
          <ellipse cy={-36} rx={14} ry={5} fill="#B3B3B3" />
          <text className={styles.name} y={28}>
            {label}
          </text>
        </g>
      ))}
      {TEAM.map(({ label, x, y }) => (
        <g key={label} transform={`translate(${x},${y})`}>
          <polygon points={SEAT} fill={GREEN} fillOpacity={0.12} stroke={GREEN} strokeOpacity={0.6} />
          <path d="M-13,-6Q-13,-25 0,-25Q13,-25 13,-6Z" fill={GREEN} />
          <circle cy={-34} r={8} fill={GREEN} />
          <text className={styles.name} y={28}>
            {label}
          </text>
        </g>
      ))}

      <g fill="none" stroke="#fff" strokeLinecap="round" strokeLinejoin="round" strokeWidth={2}>
        {[561.9, 481.9].map((y) => (
          <g key={y} transform={`translate(493.8,${y})`}>
            <ellipse data-part="crossing" rx={22} ry={11} opacity={0} />
          </g>
        ))}
        <path
          data-part="call-path"
          d="M493.8,641.9V396.9L450,371"
          strokeWidth={3}
          pathLength={1}
          strokeDasharray={1}
          strokeDashoffset={1 - shown}
          opacity={shown}
        />
        <circle data-part="call-dot" cx={450} cy={371} r={6} fill={BLUE} strokeWidth={2.5} opacity={shown} />
      </g>
      <text data-part="call-label" className={styles.call} x={506} y={654} opacity={shown}>
        inbound call
      </text>

      {PLATFORMS.map((name, i) => {
        const { x, y, scale, opacity } = ringSpot(i, 0);
        return (
          <g key={name} data-part="platform" transform={`translate(${x},${y}) scale(${scale})`} opacity={opacity}>
            <circle r={14.4} fill="#fff" stroke={i % 3 ? BLUE : '#60A5FA'} strokeWidth={1.6} />
            <Logo platform={i} r={12.4} />
          </g>
        );
      })}

      <g data-part="source">
        <circle data-part="source-ring" r={16} fill="none" stroke="#60A5FA" strokeWidth={2} opacity={0} />
      </g>
      {AGENT_SEATS.map(({ x, y }, seat) => (
        <g key={`${x},${y}`}>
          <line
            data-part="beam"
            stroke="#60A5FA"
            strokeWidth={2.5}
            pathLength={1}
            strokeDasharray={1}
            strokeDashoffset={1}
            opacity={0}
          />
          <g transform={`translate(${x},${y})`}>
            <g data-part="agent" opacity={shown}>
              <path d="M-20,0L-8,-40L8,-40L20,0Z" fill={`url(#${id}beam)`} />
              <g transform="translate(0,-26)">
                <circle r={15.5} fill="#fff" stroke={BLUE} strokeWidth={2.5} />
                <Logo platform={STILL_AGENTS[seat]} r={13} part="agent-logo" />
              </g>
              <text data-part="agent-name" className={styles.name} y={21}>
                {PLATFORMS[STILL_AGENTS[seat]]}
              </text>
            </g>
          </g>
        </g>
      ))}

      <text className={styles.count} x={28} y={84}>
        70+
      </text>
      <text className={styles.countLabel} x={30} y={108}>
        voice agent platforms
      </text>
    </svg>
  );
}

const loadTimeline = () => import('./platformRingTimeline').then((module) => module.createPlatformRingTimeline);

/** Voice agent platforms circling OPBX and docking next to the team, then taking a call. */
export function PlatformRing() {
  const { svgRef, still } = useSceneTimeline(loadTimeline);

  // The key gives the static view fresh elements, free of anything a timeline left on the old ones.
  return <Scene key={String(still)} svgRef={svgRef} still={still} />;
}
