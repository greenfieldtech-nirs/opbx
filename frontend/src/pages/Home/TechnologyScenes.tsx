import { at, BLUE, GREEN, MUTED, PANEL, TEXT, Tick } from './sceneParts';
import styles from './StoryCards.module.css';

const LIGHT = '#60A5FA';
const STEPS = ['Read AGENTS.md', 'Found the right module', 'Followed the design'];

export function AiGuideScene() {
  return (
    <svg className={styles.scene} viewBox="0 0 360 230" role="img" aria-label="A developer asks for a call-back option, and the AI reads the project guide and builds it">
      <rect x={14} y={12} width={332} height={206} rx={12} fill={PANEL} stroke={BLUE} strokeOpacity={0.5} />
      <text className={`${styles.mono} ${styles.type}`} style={at(0.3)} x={32} y={44} fontSize={17} fill={TEXT}>
        <tspan fill={LIGHT}>&gt;</tspan> add a call-back option
      </text>
      <path d="M14,62H346" stroke={BLUE} strokeOpacity={0.3} />
      {STEPS.map((step, i) => (
        <g key={step}>
          <Tick x={41} y={86 + i * 28} delay={1.7 + i * 0.7} />
          <text className={styles.show} style={at(1.6 + i * 0.7)} x={60} y={92 + i * 28} fontSize={16} fill={MUTED}>
            {step}
          </text>
        </g>
      ))}
      <g className={styles.pop} style={at(3.8)}>
        <rect x={32} y={170} width={296} height={36} rx={18} fill={GREEN} fillOpacity={0.16} stroke={GREEN} />
        <text x={180} y={194} fontSize={17} fontWeight={700} textAnchor="middle" fill={GREEN}>
          Feature built
        </text>
      </g>
    </svg>
  );
}

const RED = '#F87171';
const CHECKS = ['Code style', 'Automated tests', 'Build'];

export function SafetyNetScene() {
  return (
    <svg className={styles.scene} viewBox="0 0 360 230" role="img" aria-label="A test catches a mistake, the AI fixes it, and every check passes">
      {CHECKS.map((check, i) => {
        const y = 12 + i * 48;
        // The tests fail first and pass once the AI has fixed the code.
        const passes = [0.8, 3.6, 4][i];
        return (
          <g key={check}>
            <rect x={14} y={y} width={332} height={40} rx={10} fill={PANEL} stroke={BLUE} strokeOpacity={0.5} />
            <text x={32} y={y + 26} fontSize={16} fontWeight={600} fill={TEXT}>
              {check}
            </text>
            <text className={styles.show} style={at(passes)} x={302} y={y + 26} fontSize={16} fontWeight={600} textAnchor="end" fill={GREEN}>
              Passed
            </text>
            <Tick x={325} y={y + 20} delay={passes} />
          </g>
        );
      })}
      <g className={styles.slide} style={at(1.6)}>
        <rect x={14} y={164} width={150} height={48} rx={24} fill={RED} fillOpacity={0.12} stroke={RED} strokeWidth={1.5} />
        <text x={89} y={194} fontSize={16} fontWeight={600} textAnchor="middle" fill={RED}>
          Mistake found
        </text>
      </g>
      <path className={styles.draw} style={at(2.4)} d="M166,188H194M187,181L194,188L187,195" pathLength={1} strokeDasharray={1} fill="none" stroke={LIGHT} strokeWidth={2.5} strokeLinecap="round" />
      <g className={styles.slide} style={at(2.8)}>
        <rect x={196} y={164} width={150} height={48} rx={24} fill={GREEN} fillOpacity={0.12} stroke={GREEN} strokeWidth={1.5} />
        <text x={271} y={194} fontSize={16} fontWeight={600} textAnchor="middle" fill={GREEN}>
          AI fixed it
        </text>
      </g>
    </svg>
  );
}

const BRANCH = 'M80,60C118,60 104,142 142,142H218C256,142 242,60 280,60';

export function ShareScene() {
  return (
    <svg className={styles.scene} viewBox="0 0 360 230" role="img" aria-label="You fork OPBX, build your feature, and it merges back for everyone">
      <text x={24} y={34} fontSize={16} fontWeight={600} fill={MUTED}>
        OPBX
      </text>
      <path d="M24,60H336" stroke={MUTED} strokeOpacity={0.6} strokeWidth={3} strokeLinecap="round" />
      <path className={styles.draw} style={{ ...at(0.6), animationDuration: '2.6s' }} d={BRANCH} pathLength={1} strokeDasharray={1} fill="none" stroke={BLUE} strokeWidth={3} />
      <circle cx={80} cy={60} r={8} fill={PANEL} stroke={LIGHT} strokeWidth={3} />
      {[150, 180, 210].map((x, i) => (
        <circle key={x} className={styles.pop} style={at(1.4 + i * 0.4)} cx={x} cy={142} r={8} fill={BLUE} />
      ))}
      <text className={styles.show} style={at(0.8)} x={46} y={118} fontSize={16} fontWeight={600} fill={LIGHT}>
        Fork
      </text>
      <text className={styles.show} style={at(1.6)} x={180} y={124} fontSize={16} fontWeight={600} textAnchor="middle" fill={TEXT}>
        Your feature
      </text>
      <text className={styles.show} style={at(3)} x={276} y={118} fontSize={16} fontWeight={600} fill={LIGHT}>
        Merge
      </text>
      <circle className={styles.ring} style={at(3.2)} cx={280} cy={60} r={14} fill="none" stroke={GREEN} strokeWidth={3} />
      <g transform="translate(280,60) scale(1.5)">
        <Tick x={0} y={0} delay={3.2} />
      </g>
      <g className={styles.pop} style={at(3.8)}>
        <rect x={14} y={170} width={332} height={46} rx={23} fill={GREEN} fillOpacity={0.16} stroke={GREEN} strokeWidth={1.5} />
        <text x={180} y={199} fontSize={18} fontWeight={700} textAnchor="middle" fill={GREEN}>
          Better for everyone
        </text>
      </g>
    </svg>
  );
}
