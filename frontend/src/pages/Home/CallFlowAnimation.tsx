import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import type { Timeline } from 'animejs';
import { BEATS, STEP_DONE, STEP_TODO } from './callFlowBeats';
import styles from './CallFlowAnimation.module.css';

type Point = [number, number];

/* Isometric geometry: u and v run from -1 to 1 across a platform whose center is at (CENTER, y). */
const CENTER = 450;
const HALF_WIDTH = 300;
const OPBX_Y = 360;
const CLOUDONIX_Y = 478;
const round = (n: number) => Math.round(n * 10) / 10;
const iso = (y: number, u: number, v: number): Point => [round(CENTER + (u - v) * 150), round(y + (u + v) * 75)];

const STATION = {
  entry: iso(OPBX_Y, -1, 0.2),
  clock: iso(OPBX_Y, -0.65, 0.2),
  ivr: iso(OPBX_Y, -0.3, 0.2),
  router: iso(OPBX_Y, 0, 0),
  lb: iso(OPBX_Y, 0.15, -0.4),
  a0: iso(OPBX_Y, -0.1, -0.85),
  a1: iso(OPBX_Y, 0.35, -0.85),
  a2: iso(OPBX_Y, 0.8, -0.85),
  h0: iso(OPBX_Y, 0.45, 0.55),
  h1: iso(OPBX_Y, 0.75, 0.35),
  h2: iso(OPBX_Y, 0.95, 0.05),
  rec: iso(OPBX_Y, -0.25, 0.8),
};
const { entry, clock, ivr, router, lb, a1, h1 } = STATION;
const TRUNK: Point = [132, 266];

/* a1 is the agent the load balancer picks; h1 is the person who answers. */
const AGENTS = [
  { id: 'a0', name: 'Dograh' },
  { id: 'a1', name: 'VAPI' },
  { id: 'a2', name: 'Retell' },
] as const;
/* labelY: the middle label sits lower so the three names do not touch. */
const HUMANS = [
  { id: 'h0', name: 'Lee · 203', labelY: 28 },
  { id: 'h1', name: 'Dana · 201', labelY: 42 },
  { id: 'h2', name: 'Sam · 202', labelY: 28 },
] as const;

const PATHS = {
  clock: `M${TRUNK} L${entry} L${clock}`,
  ivr: `M${clock} L${ivr}`,
  router: `M${ivr} L${router}`,
  lb: `M${router} L${lb}`,
  agent: `M${lb} L${a1[0]},${a1[1] - 6}`,
  human: `M${a1[0]},${a1[1] - 30} Q${h1[0] + 110},${h1[1] - 110} ${h1[0]},${h1[1] - 40}`,
};

/* Floor dots around the lower platform; the ones it would cover are left out. */
const FLOOR: { x: number; y: number; opacity: number }[] = [];
for (let u = -1; u <= 1; u += 0.1) {
  for (let v = -1; v <= 1; v += 0.1) {
    const distance = Math.hypot(u, v);
    const x = round(CENTER + (u - v) * 220);
    const y = round(640 + (u + v) * 90);
    const platformEdge = CLOUDONIX_Y + 12 + (HALF_WIDTH - Math.abs(x - CENTER)) / 2;
    if (distance < 1 && y > platformEdge) FLOOR.push({ x, y, opacity: round((1 - distance) * 45) / 100 });
  }
}

const TAGS = ['intent · upgrade', 'urgency · high', 'route → sales'];
const BUBBLES = [
  { text: "caller: I'd like to upgrade", ai: false },
  { text: 'ai: connecting you to sales', ai: true },
];
const CARD_LINES = ['summary', 'transcript', 'next steps'];
/* Width of a chip around 17px monospace text. */
const chipWidth = (text: string) => text.length * 10.2 + 24;

const CARD = 'hsl(var(--card))';
const BORDER = 'hsl(var(--border))';
const INK = 'hsl(var(--foreground))';

function At({ point, children, part }: { point: Point; children: ReactNode; part?: string }) {
  return (
    <g data-part={part} transform={`translate(${point})`}>
      {children}
    </g>
  );
}

function Tile({ color }: { color: string }) {
  return <polygon points="0,-15 30,0 0,15 -30,0" fill={color} fillOpacity={0.1} stroke={color} strokeOpacity={0.45} />;
}

function Ring({ part, color, visible = false }: { part: string; color: string; visible?: boolean }) {
  return (
    <ellipse
      data-part={part}
      className={styles.pop}
      rx={34}
      ry={17}
      fill="none"
      stroke={color}
      strokeWidth={2}
      opacity={visible ? 1 : 0}
    />
  );
}

type PlatformProps = { y: number; depth: number; left: string; right: string; top: string; edge: string; glow: string };

function Platform({ y, depth, left, right, top, edge, glow }: PlatformProps) {
  const [w, s, e] = [iso(y, -1, 1), iso(y, 1, 1), iso(y, 1, -1)];
  const surface = `${iso(y, -1, -1)} ${e} ${s} ${w}`;
  return (
    <>
      <polygon points={`${w} ${s} ${s[0]},${s[1] + depth} ${w[0]},${w[1] + depth}`} fill={left} />
      <polygon points={`${s} ${e} ${e[0]},${e[1] + depth} ${s[0]},${s[1] + depth}`} fill={right} />
      <polygon points={surface} fill={top} fillOpacity={0.94} />
      <g stroke={edge} strokeOpacity={0.13}>
        {[-0.5, 0, 0.5].map((k) => (
          <path key={k} d={`M${iso(y, k, -1)} L${iso(y, k, 1)} M${iso(y, -1, k)} L${iso(y, 1, k)}`} />
        ))}
      </g>
      <polygon points={surface} fill="none" stroke={edge} strokeWidth={1.6} filter={glow} />
    </>
  );
}

type SceneProps = {
  svgRef: React.RefObject<SVGSVGElement | null>;
  /** Show the finished handoff instead of the empty stage the timeline starts from. */
  still: boolean;
};

function Scene({ svgRef, still }: SceneProps) {
  // Gradients and filters need document-wide ids, so prefix them per instance.
  const id = useId();
  const ref = (name: string) => `url(#${id}${name})`;
  const shown = still ? 1 : 0;
  const beat = still ? 7 : 0;

  const monitor = [
    { label: 'active calls', part: 'active', value: still ? '13' : '12' },
    { label: 'ai-handled today', part: 'ai', value: still ? '343' : '342' },
    { label: 'warm handoffs', part: 'handoffs', value: still ? '42' : '41' },
    { label: 'recording', part: 'recording', value: 'on' },
  ];

  return (
    <svg
      ref={svgRef}
      viewBox="126 -96 648 780"
      className={styles.scene}
      role="img"
      aria-label="Animated OPBX call flow: an inbound call passes business hours and an IVR, an AI load balancer picks an AI voice agent, OPBX evaluates intent and hands the call to a sales ring group with context, while the call is recorded and shown on a live monitor"
    >
      <defs>
        {[
          { name: 'glow', blur: 3 },
          { name: 'glowStrong', blur: 4 },
        ].map(({ name, blur }) => (
          <filter key={name} id={id + name} x="-60%" y="-60%" width="220%" height="220%">
            <feGaussianBlur stdDeviation={blur} result="blur" />
            <feMerge>
              <feMergeNode in="blur" />
              <feMergeNode in="SourceGraphic" />
            </feMerge>
          </filter>
        ))}
        <linearGradient id={`${id}opbx`} x1="0" y1="0" x2="1" y2="1">
          <stop offset="0" stopColor="#2d3646" />
          <stop offset="1" stopColor="#1d232c" />
        </linearGradient>
        <linearGradient id={`${id}cloudonix`} x1="0" y1="0" x2="1" y2="1">
          <stop offset="0" stopColor="#24302f" />
          <stop offset="1" stopColor="#1b2222" />
        </linearGradient>
        <linearGradient id={`${id}agent`} x1="0" y1="0" x2="0" y2="1">
          <stop offset="0" stopColor="#7fb0ff" />
          <stop offset="1" stopColor="#3C83F6" />
        </linearGradient>
        <linearGradient id={`${id}beam`} x1="0" y1="1" x2="0" y2="0">
          <stop offset="0" stopColor="#3C83F6" stopOpacity={0.35} />
          <stop offset="1" stopColor="#3C83F6" stopOpacity={0} />
        </linearGradient>
      </defs>

      {/* Platforms */}
      {FLOOR.map(({ x, y, opacity }) => (
        <circle key={`${x},${y}`} cx={x} cy={y} r={1.4} fill="#3C83F6" opacity={opacity} />
      ))}
      <Platform
        y={CLOUDONIX_Y}
        depth={12}
        left="#173c3a"
        right="#123230"
        top={ref('cloudonix')}
        edge="#009A96"
        glow={ref('glow')}
      />
      {[CENTER - HALF_WIDTH, CENTER + HALF_WIDTH].map((x) => (
        <g key={x}>
          <path d={`M${x},${OPBX_Y + 18} V${CLOUDONIX_Y}`} stroke="#009A96" strokeOpacity={0.3} />
          <path className={styles.uplink} d={`M${x},${CLOUDONIX_Y} V${OPBX_Y + 18}`} stroke="#3C83F6" strokeWidth={2.2} />
        </g>
      ))}
      <Platform
        y={OPBX_Y}
        depth={18}
        left="#1f2a3a"
        right="#18212e"
        top={ref('opbx')}
        edge="#3C83F6"
        glow={ref('glow')}
      />
      <text className={styles.hud} x={130} y={646}>
        <tspan fill={INK}>opbx</tspan> · open-source pbx
      </text>
      <text className={styles.hud} x={130} y={670}>
        powered by <tspan fill="#2cc9c2">cloudonix</tspan>
      </text>

      {/* The call's route */}
      <path d={`M${TRUNK} L${entry}`} stroke="#7fb0ff" strokeOpacity={0.35} strokeWidth={1.5} strokeDasharray="4 5" />
      <text className={styles.hud} x={TRUNK[0] - 2} y={TRUNK[1] - 16}>
        sip trunk · pstn
      </text>
      <g fill="none" strokeLinecap="round">
        {Object.entries(PATHS).map(([name, d]) => (
          <path
            key={name}
            data-part={`path-${name}`}
            d={d}
            stroke={name === 'human' ? '#4ADE80' : '#3C83F6'}
            strokeWidth={3}
            filter={ref('glowStrong')}
            pathLength={1}
            strokeDasharray={1}
            strokeDashoffset={still ? 0 : 1}
          />
        ))}
        {AGENTS.map((agent) => (
          <path
            key={agent.id}
            data-part="probe"
            d={`M${lb} L${STATION[agent.id][0]},${STATION[agent.id][1] - 6}`}
            stroke="#7fb0ff"
            strokeWidth={1.4}
            strokeDasharray="3 4"
            opacity={0}
          />
        ))}
      </g>

      {/* Stations */}
      <At point={clock}>
        <Tile color="#3C83F6" />
        <circle cy={-16} r={17} fill="#1d232c" stroke="#7fb0ff" strokeWidth={1.6} />
        <g stroke={INK} strokeWidth={2} strokeLinecap="round">
          <path data-part="hand" d="M0,-16 V-28" />
          <path d="M0,-16 H7" />
        </g>
        <circle data-part="open" className={styles.pop} cy={-16} r={20} fill="none" stroke="#4ADE80" strokeWidth={2} opacity={0} />
        <text className={styles.station} y={26}>
          business hours
        </text>
      </At>
      <At point={ivr}>
        <Tile color="#3C83F6" />
        {[0, 1, 2, 3, 4, 5, 6, 7, 8].map((key) => (
          <rect
            key={key}
            data-part={key === 1 ? 'key2' : undefined}
            className={styles.pop}
            x={(key % 3) * 10 - 14}
            y={Math.floor(key / 3) * 10 - 40}
            width={8}
            height={8}
            rx={2}
            fill={key === 1 ? '#3C83F6' : '#3a4250'}
          />
        ))}
        <text className={styles.station} y={28}>
          ivr menu
        </text>
      </At>
      <At point={router}>
        <ellipse rx={40} ry={20} fill="#3C83F6" opacity={0.12} />
        <ellipse data-part="router" className={styles.pop} rx={30} ry={15} fill="none" stroke="#7fb0ff" strokeWidth={2} />
        <ellipse rx={18} ry={9} fill="#3C83F6" filter={ref('glowStrong')} />
        <ellipse cy={-3} rx={18} ry={9} fill="#7fb0ff" />
        <text className={styles.station} x={12} y={-28}>
          smart routing
        </text>
      </At>
      <At point={lb}>
        <polygon points="0,-10 20,0 0,10 -20,0" fill="#1d232c" stroke="#7fb0ff" />
        <path d="M-8,0 L8,0 M3,-4 L8,0 L3,4" stroke="#7fb0ff" strokeWidth={1.6} fill="none" />
        <text className={styles.station} x={24} y={44}>
          ai load balancer
        </text>
      </At>
      <At point={STATION.rec}>
        <Tile color="#f87171" />
        <rect x={-13} y={-30} width={26} height={22} rx={4} fill="#3a4250" />
        <circle data-part="rec" className={styles.pop} cy={-19} r={5} fill="#f87171" opacity={still ? 1 : 0.35} />
        <text className={styles.station} y={26}>
          call recording
        </text>
      </At>
      {AGENTS.map((agent) => (
        <At key={agent.id} point={STATION[agent.id]} part={agent.id}>
          <Tile color="#3C83F6" />
          <Ring part={`ring-${agent.id}`} color="#7fb0ff" />
          <ellipse rx={15} ry={5} fill="#000" opacity={0.3} />
          <path d="M-24,0 L-9,-52 L9,-52 L24,0Z" fill={ref('beam')} />
          <polygon
            points="0,-47 16,-37.5 16,-18.5 0,-9 -16,-18.5 -16,-37.5"
            fill={ref('agent')}
            stroke="#fff"
            strokeOpacity={0.6}
            filter={ref('glowStrong')}
          />
          <g fill="#fff">
            {[4, 8, 13, 8, 4].map((height, i) => (
              <rect key={i} className={styles.bar} x={i * 4 - 9.2} y={-28 - height / 2} width={2.4} height={height} rx={1.2} />
            ))}
          </g>
          <text className={styles.name} y={28}>
            {agent.name}
          </text>
        </At>
      ))}
      {HUMANS.map((human) => (
        <At key={human.id} point={STATION[human.id]}>
          <Tile color="#4ADE80" />
          <Ring part={`ring-${human.id}`} color="#4ADE80" visible={still && human.id === 'h1'} />
          <ellipse rx={15} ry={5} fill="#000" opacity={0.3} />
          <path d="M-13,-6Q-13,-25 0,-25Q13,-25 13,-6Z" fill="#e5e5e5" />
          <circle cy={-34} r={8} fill="#e5e5e5" />
          <text className={styles.name} y={human.labelY}>
            {human.name}
          </text>
        </At>
      ))}

      {/* What the AI hears and what OPBX makes of it */}
      {TAGS.map((tag, i) => (
        <g key={tag} transform={`translate(250,${112 + i * 34})`}>
          <g data-part="tag" opacity={shown}>
            <rect width={chipWidth(tag)} height={28} rx={7} fill={CARD} stroke={i === 2 ? '#4ADE80' : '#3C83F6'} strokeOpacity={0.7} />
            <text className={styles.chip} x={12} y={20}>
              {tag}
            </text>
          </g>
        </g>
      ))}
      {BUBBLES.map(({ text, ai }, i) => (
        <g key={text} transform={`translate(${770 - chipWidth(text)},${122 + i * 36})`}>
          <g data-part="bubble" opacity={shown}>
            <rect width={chipWidth(text)} height={30} rx={15} fill={ai ? '#1f2a3a' : CARD} stroke={ai ? '#3C83F6' : BORDER} />
            <text className={ai ? styles.chip : styles.hud} x={12} y={21}>
              {text}
            </text>
          </g>
        </g>
      ))}
      <g data-part="card" opacity={shown} transform={still ? `translate(${h1[0] + 150},${h1[1] + 130})` : undefined}>
        <g transform="translate(-75,-98)">
          <rect width={150} height={86} rx={9} fill={CARD} stroke="#4ADE80" filter={ref('glow')} />
          {CARD_LINES.map((line, i) => (
            <g key={line}>
              <circle cx={15} cy={20 + i * 24} r={3.5} fill="#4ADE80" />
              <text className={styles.chip} x={27} y={26 + i * 24}>
                {line}
              </text>
            </g>
          ))}
        </g>
      </g>
      <circle data-part="dot" r={6} fill="#fff" stroke="#3C83F6" strokeWidth={2.5} filter={ref('glowStrong')} opacity={0} />

      {/* Live monitor */}
      <g transform="translate(520,-34)">
        <rect width={250} height={136} rx={10} fill={CARD} stroke={BORDER} />
        <circle data-part="live" className={styles.pop} cx={18} cy={20} r={5} fill="#4ADE80" />
        <text className={styles.chip} x={32} y={26}>
          live monitor
        </text>
        {monitor.map(({ label, part, value }, i) => (
          <g key={part} transform={`translate(0,${51 + i * 25})`}>
            <text className={styles.hud} x={16}>
              {label}
            </text>
            <text data-part={part} className={`${styles.chip} ${styles.pop}`} x={234} textAnchor="end">
              {value}
            </text>
          </g>
        ))}
      </g>

      {/* Caption and progress */}
      <text data-part="caption" className={styles.caption} x={130} y={-68}>
        {`› ${BEATS[beat][1]}`}
      </text>
      {BEATS.map(([at], i) => (
        <rect key={at} data-part="step" x={130 + i * 24} y={-52} width={18} height={4} rx={2} fill={i <= beat ? STEP_DONE : STEP_TODO} />
      ))}
    </svg>
  );
}

const REDUCED_MOTION = '(prefers-reduced-motion: reduce)';

/** One call travelling through OPBX: trunk, business hours, IVR, AI agent, then a person. */
export function CallFlowAnimation() {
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
        const { createCallFlowTimeline } = await import('./callFlowTimeline');
        if (unmounted) return;
        timeline = createCallFlowTimeline(svg);
        if (!visible) timeline.pause();
      } catch (error) {
        console.warn('Call flow animation could not start; showing the static view.', error);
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
  }, [still]);

  // The key gives the static view fresh elements, free of anything a timeline left on the old ones.
  return <Scene key={String(still)} svgRef={svgRef} still={still} />;
}
