import { at, BLUE, GREEN, MUTED, PANEL, TEXT, Tick } from './sceneParts';
import styles from './StoryCards.module.css';

const LIGHT = '#60A5FA';
const CALLS = [122, 152, 182, 212, 242, 272, 302, 332];

export function CoverageScene() {
  return (
    <svg className={styles.scene} viewBox="0 0 360 230" role="img" aria-label="Your team covers office hours, AI agents cover day and night, and every call has someone to answer it">
      <text x={174} y={26} fontSize={16} fontWeight={600} textAnchor="middle" fill={MUTED}>
        Day
      </text>
      <text x={288} y={26} fontSize={16} fontWeight={600} textAnchor="middle" fill={MUTED}>
        Night
      </text>
      <path d="M231,12V158" stroke={MUTED} strokeOpacity={0.4} strokeDasharray="4 5" />
      <text x={14} y={61} fontSize={16} fontWeight={600} fill={TEXT}>
        Your team
      </text>
      <path className={styles.draw} style={at(0.4)} d="M130,56H218" pathLength={1} strokeDasharray={1} stroke={GREEN} strokeWidth={30} />
      <text x={14} y={105} fontSize={16} fontWeight={600} fill={TEXT}>
        AI agents
      </text>
      <path className={styles.draw} style={{ ...at(1.2), animationDuration: '1.6s' }} d="M110,100H346" pathLength={1} strokeDasharray={1} stroke={BLUE} strokeWidth={30} />
      <text x={14} y={147} fontSize={16} fontWeight={600} fill={TEXT}>
        Calls
      </text>
      {CALLS.map((x, i) => (
        <Tick key={x} x={x} y={142} delay={1.4 + i * 0.25} />
      ))}
      <g className={styles.pop} style={at(3.8)}>
        <rect x={14} y={170} width={332} height={46} rx={23} fill={GREEN} fillOpacity={0.16} stroke={GREEN} strokeWidth={1.5} />
        <text x={180} y={199} fontSize={18} fontWeight={700} textAnchor="middle" fill={GREEN}>
          Covered around the clock
        </text>
      </g>
    </svg>
  );
}

const JOBS = ['Support queue created', 'Weekend hours set'];

export function ApprovalScene() {
  return (
    <svg className={styles.scene} viewBox="0 0 360 230" role="img" aria-label="You ask for weekend support, the AI sets it up, and it waits for your approval before removing the old menu">
      <g className={styles.slide} style={at(0.2)}>
        <rect x={66} y={12} width={280} height={42} rx={14} fill={BLUE} />
        <text x={206} y={39} fontSize={17} fontWeight={600} textAnchor="middle" fill="#fff">
          “Set up weekend support”
        </text>
      </g>
      {JOBS.map((job, i) => (
        <g key={job}>
          <Tick x={27} y={80 + i * 30} delay={1.2 + i * 0.6} />
          <text className={styles.show} style={at(1.1 + i * 0.6)} x={46} y={86 + i * 30} fontSize={16} fill={TEXT}>
            {job}
          </text>
        </g>
      ))}
      <g className={styles.slide} style={at(2.4)}>
        <rect x={14} y={134} width={332} height={82} rx={14} fill={PANEL} stroke={LIGHT} strokeWidth={1.5} />
        <text x={32} y={169} fontSize={17} fontWeight={600} fill={TEXT}>
          Remove old menu?
        </text>
        <text x={32} y={195} fontSize={16} fill={MUTED}>
          Waiting for you
        </text>
      </g>
      <g className={styles.pop} style={at(3.6)}>
        <rect x={210} y={154} width={120} height={42} rx={21} fill={GREEN} />
        <text x={270} y={181} fontSize={17} fontWeight={700} textAnchor="middle" fill="#0b2a17">
          Approve
        </text>
      </g>
      <rect className={styles.ring} style={at(4)} x={210} y={154} width={120} height={42} rx={21} fill="none" stroke={GREEN} strokeWidth={2} />
    </svg>
  );
}

const WAVE = [10, 22, 34, 18, 40, 26, 14, 30, 20, 36, 16];
const ACTIONS = ['Listen', 'Coach', 'Join'];

export function SupervisorScene() {
  return (
    <svg className={styles.scene} viewBox="0 0 360 230" role="img" aria-label="A supervisor listens to a live call, coaches the agent, then joins the call">
      {[
        { x: 58, label: 'Customer', color: LIGHT },
        { x: 302, label: 'Your agent', color: GREEN },
      ].map(({ x, label, color }) => (
        <g key={label}>
          <circle cx={x} cy={44} r={30} fill={PANEL} stroke={color} strokeWidth={2} />
          <circle cx={x} cy={36} r={9} fill={color} />
          <path d={`M${x - 16},62a16,13 0 0 1 32,0z`} fill={color} />
          <text x={x} y={98} fontSize={16} fontWeight={600} textAnchor="middle" fill={TEXT}>
            {label}
          </text>
        </g>
      ))}
      {WAVE.map((height, i) => (
        <rect key={i} className={styles.grow} style={at(0.3 + i * 0.1)} x={108 + i * 14} y={44 - height / 2} width={5} height={height} rx={2.5} fill={BLUE} />
      ))}
      <path className={styles.draw} style={at(1.5)} d="M180,130V76M173,83L180,76L187,83" pathLength={1} strokeDasharray={1} fill="none" stroke={MUTED} strokeWidth={2.5} strokeLinecap="round" />
      <text className={styles.show} style={at(1.3)} x={180} y={152} fontSize={16} fontWeight={600} textAnchor="middle" fill={MUTED}>
        Supervisor
      </text>
      {ACTIONS.map((action, i) => (
        <g key={action} className={styles.pop} style={at(2 + i * 0.9)}>
          <rect x={14 + i * 114} y={168} width={104} height={46} rx={23} fill={i === 2 ? GREEN : BLUE} fillOpacity={0.16} stroke={i === 2 ? GREEN : LIGHT} strokeWidth={1.5} />
          <text x={66 + i * 114} y={197} fontSize={17} fontWeight={700} textAnchor="middle" fill={i === 2 ? GREEN : TEXT}>
            {action}
          </text>
        </g>
      ))}
    </svg>
  );
}
