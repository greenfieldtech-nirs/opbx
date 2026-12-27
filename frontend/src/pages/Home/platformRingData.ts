/** The platforms on the ring, in the order of the logos in voice-agent-platforms.webp (8 per row, 80px each). */
export const PLATFORMS = [
  'Synthflow', 'Dasha', 'Superdash', 'Ultravox', 'ElevenLabs', 'Deepvox', 'RelayHawk', 'Retell',
  'Vapi', 'Fonio', 'SigmaMind', 'PureTalk', 'Millis', 'Rapida', 'Voicehub', 'Dograh',
  'AssemblyAI', 'Smallest.ai', 'Call2Me', 'RevRing', 'xAI', 'OpenAI', 'Cloudonix', 'Vogent',
  'OmniDimension', 'Ringg', 'Vomyra', 'Telnyx', 'Rasen', 'Voxmith', 'VIER', 'Bolna',
  'Tabbly', 'Modon', 'Insighto', 'Vodex', 'Nabrah', 'Guava', 'Speko', 'Bland',
  'Cartesia', 'AethexAI', 'Agora', 'Convocore', 'Freya', 'Omilia', 'Phonic',
];

/** The part of the sprite that holds a platform's logo. */
export const logoBox = (platform: number) => `${(platform % 8) * 80} ${Math.floor(platform / 8) * 80} 80 80`;

export const ORBIT = { cx: 450, cy: 300, rx: 395, ry: 178 };

/** Where a platform sits once the ring has turned by `turn` radians. The far side is smaller and dimmer. */
export function ringSpot(platform: number, turn: number) {
  const angle = (platform / PLATFORMS.length) * 2 * Math.PI + turn;
  const depth = Math.sin(angle);
  return {
    x: ORBIT.cx + ORBIT.rx * Math.cos(angle),
    y: ORBIT.cy + ORBIT.ry * depth,
    scale: 0.925 + 0.225 * depth,
    opacity: 0.725 + 0.275 * depth,
  };
}

/** The seats AI agents dock into, in docking order. The inbound call goes to the last one. */
export const AGENT_SEATS = [
  { x: 525, y: 262.5 },
  { x: 375, y: 262.5 },
  { x: 525, y: 337.5 },
  { x: 375, y: 337.5 },
  { x: 450, y: 375 },
];
