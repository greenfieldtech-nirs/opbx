import { at, BLUE, GREEN, MUTED, PANEL, TEXT, Tick } from './sceneParts';
import styles from './StoryCards.module.css';

const LEADS = ['New leads', 'Past customers', 'Renewals due'];

export function DialListScene() {
  return (
    <svg className={styles.scene} viewBox="0 0 360 230" role="img" aria-label="OPBX calls everyone on your lists during the hours you set">
      <g className={styles.slide} style={at(0.2)}>
        <rect x={14} y={12} width={332} height={40} rx={20} fill="#2A3950" stroke={BLUE} strokeWidth={1.5} />
        <circle cx={38} cy={32} r={9} fill="none" stroke="#60A5FA" strokeWidth={2} />
        <path d="M38,27V32L42,34" fill="none" stroke="#60A5FA" strokeWidth={2} strokeLinecap="round" />
        <text x={58} y={38} fontSize={16} fontWeight={600} fill={TEXT}>
          Mon to Fri, 9:00 to 17:00
        </text>
      </g>
      {LEADS.map((lead, i) => {
        const y = 64 + i * 53;
        return (
          <g key={lead} className={styles.slide} style={at(0.7 + i * 0.25)}>
            <rect x={14} y={y} width={332} height={46} rx={10} fill={PANEL} stroke={BLUE} strokeOpacity={0.5} />
            <text x={32} y={y + 22} fontSize={16} fontWeight={600} fill={TEXT}>
              {lead}
            </text>
            <rect x={32} y={y + 31} width={270} height={6} rx={3} fill={BLUE} fillOpacity={0.2} />
            <rect className={styles.type} style={at(1.6 + i * 1.1)} x={32} y={y + 31} width={270} height={6} rx={3} fill={BLUE} />
            <text className={styles.show} style={at(2.4 + i * 1.1)} x={302} y={y + 22} fontSize={16} fontWeight={600} textAnchor="end" fill={GREEN}>
              Called
            </text>
            <Tick x={325} y={y + 23} delay={2.4 + i * 1.1} />
          </g>
        );
      })}
    </svg>
  );
}

const TARGETS = ['AI agent', 'Sales team', 'Call queue'];

export function AnswerScene() {
  return (
    <svg className={styles.scene} viewBox="0 0 360 230" role="img" aria-label="Answered calls go to an AI agent, your sales team or a call queue">
      {TARGETS.map((target, i) => {
        const route = `M66,115C140,115 150,${41 + i * 74} 216,${41 + i * 74}`;
        return (
          <g key={target}>
            <path className={styles.draw} style={at(0.8 + i)} d={route} pathLength={1} strokeDasharray={1} fill="none" stroke={BLUE} strokeWidth={2.5} />
            <circle className={styles.packet} style={{ ...at(1.2 + i), offsetPath: `path("${route}")` }} r={5} fill="#60A5FA" />
            <g className={styles.pop} style={at(1.2 + i)}>
              <rect x={210} y={18 + i * 74} width={136} height={46} rx={23} fill={PANEL} stroke={BLUE} strokeWidth={1.5} />
              <text x={278} y={47 + i * 74} fontSize={17} fontWeight={600} textAnchor="middle" fill={TEXT}>
                {target}
              </text>
            </g>
            <Tick x={338} y={22 + i * 74} delay={2.1 + i} />
          </g>
        );
      })}
      <circle className={styles.ring} style={at(0.3)} cx={66} cy={115} r={44} fill="none" stroke={GREEN} strokeWidth={3} />
      <circle cx={66} cy={115} r={44} fill="#2A3950" stroke={BLUE} strokeWidth={3} />
      <path
        transform="translate(46,95) scale(1.7)"
        d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"
        fill="none"
        stroke={GREEN}
        strokeWidth={1.8}
        strokeLinejoin="round"
      />
      <text className={styles.show} style={at(0.4)} x={66} y={186} fontSize={17} fontWeight={600} textAnchor="middle" fill={GREEN}>
        Answered
      </text>
    </svg>
  );
}

const RETRY = [
  { label: 'Busy', x: 14, width: 72, color: MUTED },
  { label: 'Try later', x: 114, width: 96, color: '#60A5FA' },
  { label: 'Answered', x: 238, width: 108, color: GREEN },
];
const ANSWERS = [22, 30, 38, 48, 60, 74, 90];

export function LiveCampaignScene() {
  return (
    <svg className={styles.scene} viewBox="0 0 360 230" role="img" aria-label="A busy number is tried again later and answers, while the live chart of answered calls grows">
      <path className={styles.draw} style={at(1)} d="M86,33H114" pathLength={1} strokeDasharray={1} stroke={BLUE} strokeWidth={2.5} />
      <path className={styles.draw} style={at(2)} d="M210,33H238" pathLength={1} strokeDasharray={1} stroke={BLUE} strokeWidth={2.5} />
      {RETRY.map(({ label, x, width, color }, i) => (
        <g key={label} className={styles.pop} style={at(0.4 + i)}>
          <rect x={x} y={12} width={width} height={42} rx={21} fill={PANEL} stroke={color} strokeWidth={1.5} />
          <text x={x + width / 2} y={39} fontSize={16} fontWeight={600} textAnchor="middle" fill={color}>
            {label}
          </text>
        </g>
      ))}
      <rect x={14} y={68} width={332} height={150} rx={12} fill={PANEL} stroke={BLUE} strokeOpacity={0.5} />
      <circle cx={34} cy={91} r={5} fill={GREEN} />
      <circle className={styles.ring} style={at(0.6)} cx={34} cy={91} r={8} fill="none" stroke={GREEN} strokeWidth={2} />
      <text x={48} y={97} fontSize={16} fontWeight={600} fill={TEXT}>
        Live answers
      </text>
      <path d="M32,206H328" stroke={MUTED} strokeOpacity={0.4} />
      {ANSWERS.map((height, i) => (
        <rect
          key={height}
          className={styles.grow}
          style={at(2.4 + i * 0.3)}
          x={36 + i * 42}
          y={205 - height}
          width={30}
          height={height}
          rx={3}
          fill={i === ANSWERS.length - 1 ? GREEN : BLUE}
        />
      ))}
    </svg>
  );
}
