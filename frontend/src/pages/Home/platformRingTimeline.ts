import { createTimeline, stagger, type Timeline } from 'animejs';
import { AGENT_SEATS, logoBox, ORBIT, PLATFORMS, ringSpot } from './platformRingData';

const TURN_MS = 150_000;
const FIRST_DOCK = 900;
const DOCK_EVERY = 1900;
const CALL_AT = FIRST_DOCK + AGENT_SEATS.length * DOCK_EVERY;

/** Turns the ring, docks a platform into every seat and routes a call to the last one, in a loop. Loaded on demand. */
export function createPlatformRingTimeline(svg: SVGSVGElement): Timeline {
  const all = <T extends SVGElement = SVGElement>(part: string) => [...svg.querySelectorAll<T>(`[data-part="${part}"]`)];
  const one = <T extends SVGElement = SVGElement>(part: string) => all<T>(part)[0];

  const platforms = all('platform');
  const agents = all('agent');
  const agentLogos = all('agent-logo');
  const agentNames = all('agent-name');
  const beams = all('beam');
  const taken = all('taken');
  const seatRings = all('seat-ring');

  let turn = 0;
  const docked = new Set<number>();

  // currentTime keeps growing across loops, so the ring never jumps back.
  const turnRing = (tl: Timeline) => {
    turn = (tl.currentTime / TURN_MS) * 2 * Math.PI;
    platforms.forEach((node, i) => {
      const { x, y, scale, opacity } = ringSpot(i, turn);
      node.setAttribute('transform', `translate(${x.toFixed(2)},${y.toFixed(2)}) scale(${scale.toFixed(3)})`);
      node.setAttribute('opacity', opacity.toFixed(3));
    });
  };
  const tl = createTimeline({ loop: true, defaults: { ease: 'outCubic' }, onUpdate: turnRing });

  const pulse = (ring: SVGElement, at: number, duration = 700) => {
    tl.add(ring, { scale: [0.6, 1.6], duration, ease: 'outQuad' }, at)
      .add(ring, { opacity: [0, 1], duration: 60 }, at)
      .add(ring, { opacity: [1, 0], duration: duration - 60 }, at + 60);
  };

  /** Picks the free platform on the far side of the ring that is right behind the seat, and aims the beam. */
  const choosePlatform = (seat: number) => {
    const { x, y } = AGENT_SEATS[seat];
    const behind = -Math.acos((x - ORBIT.cx) / ORBIT.rx);
    const count = PLATFORMS.length;
    let platform = Math.round(((behind - turn) / (2 * Math.PI)) * count);
    platform = ((platform % count) + count) % count;
    while (docked.has(platform)) platform = (platform + 1) % count;
    docked.add(platform);

    const from = ringSpot(platform, turn);
    one('source').setAttribute('transform', `translate(${from.x},${from.y})`);
    const line = { x1: from.x, y1: from.y, x2: x, y2: y - 28 };
    for (const [name, value] of Object.entries(line)) beams[seat].setAttribute(name, String(value));
    agentLogos[seat].setAttribute('viewBox', logoBox(platform));
    agentNames[seat].textContent = PLATFORMS[platform];
  };

  const scan = one('scan');
  tl.call(() => docked.clear(), 0)
    .add(scan, { translateX: [0, -250], translateY: [0, 125], duration: 1800, ease: 'inOutSine' }, 0)
    .add(scan, { opacity: [0, 0.4], duration: 300 }, 0)
    .add(scan, { opacity: [0.4, 0], duration: 400 }, 1400);

  AGENT_SEATS.forEach((_, seat) => {
    const at = FIRST_DOCK + seat * DOCK_EVERY;
    tl.call(() => choosePlatform(seat), at);
    pulse(one('source-ring'), at + 20, 600);
    tl.add(beams[seat], { opacity: [0, 1], duration: 60 }, at + 200)
      .add(beams[seat], { strokeDashoffset: [1, 0], duration: 500, ease: 'inOutQuad' }, at + 200)
      .add(beams[seat], { opacity: [1, 0], duration: 500 }, at + 900)
      .add(taken[seat], { opacity: [0, 1], duration: 250 }, at + 700)
      .add(agents[seat], { opacity: [0, 1], duration: 200 }, at + 700)
      .add(agents[seat], { scale: [0.3, 1], duration: 500, ease: 'outBack' }, at + 700);
    pulse(seatRings[seat], at + 700);
  });

  // The inbound call climbs through the layers to the last seat.
  const path = one<SVGPathElement>('call-path');
  const dot = one('call-dot');
  const length = path.getTotalLength();
  const ride = { value: 0 };
  const moveDot = () => {
    const { x, y } = path.getPointAtLength(ride.value * length);
    dot.setAttribute('cx', String(x));
    dot.setAttribute('cy', String(y));
  };
  tl.add([one('call-label'), path, dot], { opacity: [0, 1], duration: 200 }, CALL_AT)
    .add(path, { strokeDashoffset: [1, 0], duration: 2000, ease: 'inOutQuad' }, CALL_AT + 200)
    .add(ride, { value: [0, 1], duration: 2000, ease: 'inOutQuad', onUpdate: moveDot }, CALL_AT + 200);
  const [lower, upper] = all('crossing');
  pulse(lower, CALL_AT + 930);
  pulse(upper, CALL_AT + 1240);
  pulse(seatRings[seatRings.length - 1], CALL_AT + 2200);
  pulse(seatRings[seatRings.length - 1], CALL_AT + 2900);

  // Clear the plane so the loop restarts clean.
  const end = CALL_AT + 5000;
  tl.add([one('call-label'), path, dot], { opacity: [1, 0], duration: 400 }, end)
    .add([...agents, ...taken], { opacity: [1, 0], delay: stagger(60), duration: 400 }, end + 200)
    .call(() => {}, end + 1600);

  return tl;
}
