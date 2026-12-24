import { at, BLUE, GREEN, MUTED, PANEL, TEXT, Tick } from './sceneParts';
import styles from './StoryCards.module.css';

const FLOORS = ['Built to scale', 'Secure by design', 'Reliable calls'];

export function BlueprintScene() {
  return (
    <svg className={styles.scene} viewBox="0 0 360 230" role="img" aria-label="An architect's blueprint of OPBX is drawn floor by floor and approved">
      <rect x={14} y={12} width={332} height={206} rx={12} fill="#14233d" stroke={BLUE} strokeOpacity={0.5} />
      <g stroke={BLUE} strokeOpacity={0.14}>
        {Array.from({ length: 12 }, (_, i) => (
          <path key={`v${i}`} d={`M${40 + i * 26},12V218`} />
        ))}
        {Array.from({ length: 7 }, (_, i) => (
          <path key={`h${i}`} d={`M14,${38 + i * 26}H346`} />
        ))}
      </g>
      {/* From the ground floor up. */}
      {FLOORS.map((label, i) => {
        const y = 148 - i * 46;
        return (
          <g key={label}>
            <rect className={styles.show} style={at(1.1 + i * 0.9)} x={50} y={y} width={190} height={40} rx={4} fill={BLUE} fillOpacity={0.28} />
            <rect
              className={styles.draw}
              style={at(0.4 + i * 0.9)}
              x={50}
              y={y}
              width={190}
              height={40}
              rx={4}
              fill="none"
              stroke="#7fb0ff"
              strokeWidth={2}
              pathLength={1}
              strokeDasharray={1}
            />
            <text className={styles.show} style={at(1.1 + i * 0.9)} x={145} y={y + 26} fontSize={17} fontWeight={600} textAnchor="middle" fill={TEXT}>
              {label}
            </text>
          </g>
        );
      })}
      <path className={styles.draw} style={at(3)} d="M42,50L145,24L248,50" pathLength={1} strokeDasharray={1} fill="none" stroke="#7fb0ff" strokeWidth={2.5} />
      <path d="M262,56V188M256,56H268M256,188H268" stroke={MUTED} strokeWidth={1.5} />
      <g className={styles.pop} style={at(3.8)}>
        <circle cx={302} cy={122} r={31} fill={GREEN} fillOpacity={0.16} stroke={GREEN} strokeWidth={2.5} />
        <path d="M288,122L298,133L317,110" fill="none" stroke={GREEN} strokeWidth={5} strokeLinecap="round" strokeLinejoin="round" />
      </g>
    </svg>
  );
}

/** Indent, width and color of each line of code. */
const CODE: [number, number, string][] = [
  [0, 92, '#7fb0ff'],
  [14, 104, MUTED],
  [14, 76, GREEN],
  [28, 88, MUTED],
  [28, 58, '#7fb0ff'],
  [14, 96, MUTED],
  [0, 44, '#7fb0ff'],
];
const STAGES = ['AI writes', 'People review', 'Tests pass', 'You get it'];

export function PipelineScene() {
  return (
    <svg className={styles.scene} viewBox="0 0 360 230" role="img" aria-label="AI writes code, people review it, tests pass and the feature reaches you">
      <rect x={14} y={12} width={154} height={206} rx={12} fill={PANEL} stroke={BLUE} strokeOpacity={0.5} />
      {CODE.map(([indent, width, color], i) => (
        <rect key={i} className={styles.type} style={at(0.2 + i * 0.22)} x={32 + indent} y={34 + i * 25} width={width} height={9} rx={4.5} fill={color} fillOpacity={0.8} />
      ))}
      <path className={styles.draw} style={at(1.4)} d="M204,38V192" pathLength={1} strokeDasharray={1} stroke={BLUE} strokeWidth={2.5} />
      {STAGES.map((stage, i) => (
        <g key={stage}>
          <circle cx={204} cy={38 + i * 51} r={11} fill={PANEL} stroke={BLUE} strokeWidth={2} />
          <circle className={styles.ring} style={at(1.4 + i * 0.8)} cx={204} cy={38 + i * 51} r={11} fill="none" stroke={GREEN} strokeWidth={2} />
          <Tick x={204} y={38 + i * 51} delay={1.4 + i * 0.8} />
          <text className={styles.show} style={at(1.4 + i * 0.8)} x={226} y={44 + i * 51} fontSize={17} fontWeight={600} fill={i === STAGES.length - 1 ? GREEN : TEXT}>
            {stage}
          </text>
        </g>
      ))}
    </svg>
  );
}

export function AskAiScene() {
  return (
    <svg className={styles.scene} viewBox="0 0 360 230" role="img" aria-label="You ask an AI tool for a VIP line, it changes the code, and the VIP line is ready">
      <g className={styles.slide} style={at(0.3)}>
        <rect x={76} y={12} width={270} height={46} rx={16} fill={BLUE} />
        <text className={styles.type} style={at(0.6)} x={211} y={41} fontSize={17} fontWeight={600} textAnchor="middle" fill="#0b1626">
          Add a VIP line for top clients
        </text>
      </g>
      <g className={styles.slide} style={at(1.7)}>
        <rect x={14} y={70} width={236} height={82} rx={16} fill={PANEL} stroke={BLUE} strokeOpacity={0.5} />
        <Tick x={36} y={96} delay={2.2} />
        <text className={styles.show} style={at(2.1)} x={54} y={102} fontSize={16} fill={TEXT}>
          Found the right place
        </text>
        <Tick x={36} y={126} delay={2.9} />
        <text className={styles.show} style={at(2.8)} x={54} y={132} fontSize={16} fill={TEXT}>
          Code changed, tested
        </text>
      </g>
      <g className={styles.pop} style={at(3.8)}>
        <rect x={14} y={168} width={332} height={48} rx={24} fill={GREEN} fillOpacity={0.16} stroke={GREEN} strokeWidth={1.5} />
        <text x={180} y={198} fontSize={18} fontWeight={700} textAnchor="middle" fill={GREEN}>
          Your VIP line is ready
        </text>
      </g>
    </svg>
  );
}
