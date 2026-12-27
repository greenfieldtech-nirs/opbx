import { createTimeline, stagger, type Timeline } from 'animejs';
import { BEATS, STEP_DONE, STEP_TODO } from './callFlowBeats';

/** Plays the call through the scene drawn by CallFlowAnimation, in a loop. Loaded on demand: it pulls in anime.js. */
export function createCallFlowTimeline(svg: SVGSVGElement): Timeline {
  const all = <T extends SVGElement = SVGElement>(part: string) => [...svg.querySelectorAll<T>(`[data-part="${part}"]`)];
  const one = <T extends SVGElement = SVGElement>(part: string) => all<T>(part)[0];

  const dot = one('dot');
  const caption = one('caption');
  const steps = all('step');
  const agent = one('a1');

  const setBeat = (beat: number) => {
    caption.textContent = `› ${BEATS[beat][1]}`;
    steps.forEach((step, i) => step.setAttribute('fill', i <= beat ? STEP_DONE : STEP_TODO));
  };
  const setMonitor = (active: string, ai: string, handoffs: string) => {
    one('active').textContent = active;
    one('ai').textContent = ai;
    one('handoffs').textContent = handoffs;
  };

  const tl = createTimeline({ loop: true, defaults: { ease: 'outCubic' } });

  // Reset at the top of every loop.
  tl.call(() => {
    setMonitor('12', '342', '41');
    agent.removeAttribute('data-talking');
  }, 0);
  BEATS.forEach(([at], beat) => {
    tl.call(() => setBeat(beat), at);
    tl.add(caption, { opacity: [0, 1], translateX: [-10, 0], duration: 300 }, at);
  });

  /** Calls `place` with each point along the path as time passes. */
  const follow = (path: SVGPathElement, at: number, duration: number, place: (p: DOMPoint) => void) => {
    const length = path.getTotalLength();
    const progress = { value: 0 };
    const onUpdate = () => place(path.getPointAtLength(progress.value * length));
    tl.add(progress, { value: [0, 1], duration, ease: 'inOutQuad', onUpdate }, at);
  };
  /** The dot rides a path, drawing it as it goes. */
  const ride = (part: string, at: number, duration: number) => {
    const path = one<SVGPathElement>(part);
    tl.add(path, { strokeDashoffset: [1, 0], duration, ease: 'inOutQuad' }, at);
    follow(path, at, duration, ({ x, y }) => {
      dot.setAttribute('cx', String(x));
      dot.setAttribute('cy', String(y));
    });
  };
  const pulse = (part: string, at: number, duration = 700) => {
    const ring = one(part);
    tl.add(ring, { scale: [0.6, 1.7], duration, ease: 'outQuad' }, at)
      .add(ring, { opacity: [0, 1], duration: 60 }, at)
      .add(ring, { opacity: [1, 0], duration: duration - 60 }, at + 60);
  };
  const pop = (part: string, at: number) =>
    tl.add(one(part), { scale: [1, 1.6, 1], duration: 400, ease: 'outQuad' }, at);

  // 1. Inbound call
  tl.add(dot, { opacity: [0, 1], duration: 150 }, 0);
  ride('path-clock', 100, 1300);
  tl.call(() => setMonitor('13', '342', '41'), 300);
  pop('active', 300);

  // 2. Business hours
  const hand = one('hand');
  const turn = { angle: 0 };
  const turnHand = () => hand.setAttribute('transform', `rotate(${turn.angle} 0 -16)`);
  tl.add(turn, { angle: [0, 360], duration: 900, ease: 'inOutSine', onUpdate: turnHand }, 1500);
  pulse('open', 2300);

  // 3. IVR
  ride('path-ivr', 2800, 450);
  pop('key2', 3500);
  tl.add(one('key2'), { fill: ['#3C83F6', '#4ADE80'], duration: 200 }, 3500)
    .add(one('key2'), { fill: ['#4ADE80', '#3C83F6'], duration: 400 }, 4100);
  ride('path-router', 4200, 450);
  pulse('router', 4600);

  // 4. The load balancer probes all three agents and picks the least busy
  ride('path-lb', 4800, 350);
  tl.add(all('probe'), { opacity: [0, 1], delay: stagger(120), duration: 150 }, 5200)
    .add(all('probe'), { opacity: [1, 0], duration: 300 }, 5800);
  ride('path-agent', 5800, 400);

  // 5. The AI agent answers and talks
  pulse('ring-a1', 6200, 800);
  tl.call(() => {
    agent.setAttribute('data-talking', '');
    setMonitor('13', '343', '41');
  }, 6200);
  pop('ai', 6200);
  tl.add(all('bubble'), { opacity: [0, 1], translateY: [8, 0], delay: stagger(1000), duration: 350 }, 6700);

  // 6. OPBX evaluates
  pulse('router', 8600);
  tl.add(all('tag'), { opacity: [0, 1], translateX: [-12, 0], delay: stagger(300), duration: 300 }, 8700);

  // 7. Warm handoff: the ring group rings, Dana answers, the context travels with the call
  tl.call(() => agent.removeAttribute('data-talking'), 10400);
  for (const at of [10400, 11000]) {
    for (const ring of ['ring-h0', 'ring-h1', 'ring-h2']) pulse(ring, at, 600);
  }
  ride('path-human', 11900, 900);
  const card = one('card');
  tl.add(card, { opacity: [0, 1], duration: 200 }, 11900);
  follow(one<SVGPathElement>('path-human'), 11900, 900, ({ x, y }) =>
    card.setAttribute('transform', `translate(${x},${y})`),
  );
  tl.add(one('ring-h1'), { scale: [0.6, 1.2], duration: 400 }, 12800)
    .add(one('ring-h1'), { opacity: [0, 1], duration: 200 }, 12800);
  tl.call(() => setMonitor('13', '343', '42'), 12900);
  pop('handoffs', 12900);

  // 8. Recorded and monitored
  tl.add(one('rec'), { opacity: [0.35, 1], duration: 200 }, 14600);
  pop('rec', 14600);
  pop('rec', 15200);
  pop('live', 14800);
  pop('recording', 15000);

  // Clear the stage so the loop restarts clean.
  const paths = ['clock', 'ivr', 'router', 'lb', 'agent', 'human'].map((name) => one(`path-${name}`));
  tl.add(paths, { strokeDashoffset: [0, 1], duration: 500 }, 16400)
    .add([...all('tag'), ...all('bubble'), card, dot], { opacity: 0, duration: 400 }, 16400)
    .add(one('ring-h1'), { opacity: [1, 0], duration: 400 }, 16400)
    .add(one('rec'), { opacity: [1, 0.35], duration: 400 }, 16400)
    .add(caption, { opacity: [1, 0], duration: 300 }, 16900)
    .call(() => {}, 17400);

  return tl;
}
