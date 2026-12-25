// Fire test Q1, the web phone: drives the WebPhone in Chromium (fake microphone = a 1000 Hz tone) and the phone 1005.
//   node scripts/fire-test/webphone.mjs [q1a|q1b|--login-only]     (no argument: Q1a, then Q1b)
// Q1a: the WebPhone dials 1005; 1005 hears ~1000 Hz and the WebPhone hears 1005's 800 Hz.
// Q1b: 1005 dials the web user's extension; the WebPhone answers; the same two checks.
// FIRE_ROOT = the checkout that has .env.click-to-call, frontend/node_modules and docker/sip-phones/recordings (default: this one).
// Prints "PASS ..." and exits 0, or prints "FAIL: <reason>" and exits 1. Nothing secret is ever printed.
import { execFileSync, spawnSync } from 'node:child_process';
import { createRequire } from 'node:module';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const ROOT = process.env.FIRE_ROOT || path.resolve(path.dirname(new URL(import.meta.url).pathname), '../..');
const BASE = process.env.FIRE_WEB_URL || 'http://localhost';
const WEB_EXTENSION = process.env.FIRE_WEB_EXTENSION || '10000';
const PHONE = '1005', PHONE_HZ = 800, MIC_HZ = 1000;
const { chromium } = createRequire(path.join(ROOT, 'frontend/package.json'))('playwright');

// Which part of the test is running, for the failure message.
let part = process.argv[2] === 'q1b' ? 'before Q1b' : 'before Q1a';

class Failed extends Error {}
const check = (ok, message) => { if (!ok) throw new Failed(message); };
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

function env(name) {
  const line = fs.readFileSync(path.join(ROOT, '.env.click-to-call'), 'utf8').split('\n').find((l) => l.startsWith(name + '='));
  if (!line) throw new Failed(`${name} is missing in .env.click-to-call`);
  return line.slice(name.length + 1).trim().replace(/^['"]|['"]$/g, '');
}

const tell = (command) => execFileSync('docker', ['exec', `opbx-sip-phones-phone-${PHONE}-1`, 'sh', '-c', `echo "${command}" > /tmp/keys`]);

// Whether a call got to the phone (it rang, or a call of its own was established) since `since`.
function phoneReached(since) {
  const done = spawnSync('docker', ['logs', '--since', new Date(since).toISOString(), `opbx-sip-phones-phone-${PHONE}-1`], { encoding: 'utf8' });
  if (done.status !== 0) return 'in an unknown state (no phone log)';
  return new RegExp(`INVITE sip:${PHONE}-0x|Call established`).test(done.stdout + done.stderr) ? 'reached' : 'not reached';
}

// One line, without anything that looks like an email, a domain or a phone number.
const redact = (text) => text.replace(/\S+@\S+/g, '[email]').replace(/\b[\w-]+(\.[\w-]+)*\.[a-z]{2,}\b/gi, '[domain]')
  .replace(/\+?\d[\d ().-]{5,}\d/g, '[number]').split('\n').map((line) => line.trim()).filter(Boolean).join(' / ');

// Same Goertzel measure as run.py loudness_at: about 1 when the signal is that one tone.
function loudnessAt(hz, samples, rate) {
  const factor = 2 * Math.cos((2 * Math.PI * hz) / rate);
  let a = 0, b = 0, energy = 0;
  for (const s of samples) { [a, b] = [s + factor * a - b, a]; energy += s * s; }
  return ((a * a + b * b - factor * a * b) * 2) / (samples.length * (energy || 1));
}

function toneWav(file, hz, seconds = 30, rate = 48000) {
  const data = Buffer.alloc(rate * seconds * 2);
  for (let i = 0; i < rate * seconds; i++) data.writeInt16LE(Math.round(12000 * Math.sin((2 * Math.PI * hz * i) / rate)), i * 2);
  const head = Buffer.alloc(44);
  head.write('RIFF', 0); head.writeUInt32LE(36 + data.length, 4); head.write('WAVEfmt ', 8);
  head.writeUInt32LE(16, 16); head.writeUInt16LE(1, 20); head.writeUInt16LE(1, 22); head.writeUInt32LE(rate, 24);
  head.writeUInt32LE(rate * 2, 28); head.writeUInt16LE(2, 32); head.writeUInt16LE(16, 34); head.write('data', 36); head.writeUInt32LE(data.length, 40);
  fs.writeFileSync(file, Buffer.concat([head, data]));
}

// Seconds of the phone's last recording in which the tone is clearly there (the recording must be newer than `since`).
function secondsHeardByPhone(hz, since) {
  const file = path.join(ROOT, 'docker/sip-phones/recordings', `${PHONE}-heard.wav`);
  check(fs.existsSync(file) && fs.statSync(file).mtimeMs >= since, `${PHONE} recorded nothing in this call`);
  const buf = fs.readFileSync(file);
  const rate = buf.readUInt32LE(24), channels = buf.readUInt16LE(22);
  const pcm = new Int16Array(buf.buffer.slice(buf.byteOffset + 44, buf.byteOffset + 44 + ((buf.length - 44) & ~1)));
  const mono = channels === 1 ? pcm : pcm.filter((_, i) => i % channels === 0);
  let seconds = 0;
  for (let i = 0; i + rate <= mono.length; i += rate) seconds += loudnessAt(hz, mono.subarray(i, i + rate), rate) > 0.4 ? 1 : 0;
  return seconds;
}

// In the page: seconds (of `watch`) in which the remote audio of the newest peer connection carries the tone.
const measureRemote = ({ hz, watch }) => new Promise((resolve) => {
  const pc = window.__pcs.at(-1);
  const track = pc && pc.getReceivers().map((r) => r.track).find((t) => t && t.kind === 'audio');
  if (!track) return resolve({ seconds: 0, note: 'no remote audio track' });
  const ctx = new AudioContext();
  const analyser = ctx.createAnalyser();
  analyser.fftSize = 8192;
  ctx.createMediaStreamSource(new MediaStream([track])).connect(analyser);
  const buf = new Float32Array(analyser.fftSize), rate = ctx.sampleRate;
  let seconds = 0, last = 0;
  const loud = () => {
    analyser.getFloatTimeDomainData(buf);
    const f = 2 * Math.cos((2 * Math.PI * hz) / rate);
    let a = 0, b = 0, e = 0;
    for (const s of buf) { [a, b] = [s + f * a - b, a]; e += s * s; }
    return e > 0.0001 * buf.length && ((a * a + b * b - f * a * b) * 2) / (buf.length * e) > 0.4;
  };
  const timer = setInterval(() => { if (loud()) seconds += 0.5; if (++last >= watch * 2) { clearInterval(timer); ctx.close(); resolve({ seconds }); } }, 500);
});

async function main(what) {
  const tmp = fs.mkdtempSync(path.join(process.env.FACTORY_TMP || os.tmpdir(), 'webphone-'));
  let browser;
  try {
    const wav = path.join(tmp, 'mic.wav');
    toneWav(wav, MIC_HZ);
    // The Playwright in frontend/ may want a newer Chromium than the one installed: then use the newest installed headless shell.
    let executablePath = process.env.FIRE_CHROMIUM;
    if (!executablePath && !fs.existsSync(chromium.executablePath())) {
      const cache = path.join(os.homedir(), 'Library/Caches/ms-playwright');
      const shells = fs.existsSync(cache) ? fs.readdirSync(cache).filter((d) => d.startsWith('chromium_headless_shell-')).sort() : [];
      const found = shells.map((d) => path.join(cache, d, 'chrome-headless-shell-mac-arm64/chrome-headless-shell')).filter(fs.existsSync).at(-1);
      check(found, 'no Chromium is installed for Playwright (set FIRE_CHROMIUM)');
      executablePath = found;
    }
    browser = await chromium.launch({ executablePath, args: ['--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', `--use-file-for-fake-audio-capture=${wav}`] });
    const page = await (await browser.newContext({ permissions: ['microphone'] })).newPage();
    await page.addInitScript(() => {
      window.__pcs = [];
      const Native = window.RTCPeerConnection;
      window.RTCPeerConnection = class extends Native { constructor(...args) { super(...args); window.__pcs.push(this); } };
    });
    if (process.env.FIRE_DEBUG) page.on('console', (m) => console.error('[page]', m.text().slice(0, 300)));
    await page.goto(`${BASE}/ui/login`);
    await page.getByPlaceholder('admin@example.com').fill(env('FIRE_WEB_EMAIL'));
    await page.getByPlaceholder('Enter your password').fill(env('FIRE_WEB_PASSWORD'));
    await page.getByPlaceholder('Enter your password').press('Enter');
    await page.waitForURL((url) => !url.pathname.endsWith('/login'), { timeout: 20000 }).catch(() => { throw new Failed('login did not complete'); });
    await page.getByRole('button', { name: 'Open Web Phone' }).click();
    await page.getByText('Registered', { exact: true }).waitFor({ timeout: 30000 }).catch(() => { throw new Failed('the WebPhone did not reach Registered'); });
    if (what === '--login-only') return 'logged in, WebPhone Registered';

    const connected = (label, since) => page.getByRole('button', { name: /^(Show|Hide) keypad$/ }).waitFor({ timeout: 30000 }).catch(async () => {
      // The panel header holds the registration badge and, during a call, its status line.
      const shown = await page.getByRole('button', { name: 'Close Web Phone' }).locator('..').innerText({ timeout: 2000 }).catch(() => 'no panel');
      // In Q1b the phone is the caller, so "reached" says nothing about it.
      const reached = label === 'Q1a' ? `; phone ${PHONE} was ${phoneReached(since)}` : '';
      throw new Failed(`${label}: the call did not connect in the WebPhone; the panel showed "${redact(shown)}"${reached}`);
    });
    async function bothHear(label, since) {
      const [remote] = await Promise.all([page.evaluate(measureRemote, { hz: PHONE_HZ, watch: 5 })]);
      check(remote.seconds >= 2, `${label}: the WebPhone did not hear ${PHONE_HZ} Hz from ${PHONE} (${remote.note || remote.seconds + ' s'})`);
      await page.getByRole('button', { name: 'Hang Up' }).click();
      await sleep(1500);
      const heard = secondsHeardByPhone(MIC_HZ, since);
      check(heard >= 2, `${label}: ${PHONE} did not hear the WebPhone's ${MIC_HZ} Hz (${heard} s)`);
    }

    const results = [];
    if (what !== 'q1b') {
      part = 'Q1a';
      const since = Date.now();
      await page.getByLabel('Phone number').fill(PHONE);
      await page.getByRole('button', { name: 'Call', exact: true }).click();
      await connected('Q1a', since);
      await bothHear('Q1a', since);
      results.push('Q1a');
      if (!what) part = 'between the two calls';
      // Let the PBX close the first call before the second: right after it, the call to the same extension is declined.
      await page.getByText('Registered', { exact: true }).waitFor({ timeout: 30000 });
      await sleep(8000); // shortcut: fixed 8 s wait, poll the PBX call state instead if the PBX close time varies
    }
    if (what !== 'q1a') {
      part = 'Q1b';
      const since = Date.now();
      tell(`/dial ${WEB_EXTENSION}`);
      await page.getByRole('button', { name: 'Answer' }).click({ timeout: 40000 }).catch(() => { throw new Failed('Q1b: the WebPhone did not ring'); });
      await connected('Q1b', since);
      await bothHear('Q1b', since);
      results.push('Q1b');
    }
    return results.join(' and ') + ' passed';
  } finally {
    if (what !== '--login-only') try { tell('/hangupall'); } catch { /* the phone is already idle or gone */ }
    await browser?.close();
    fs.rmSync(tmp, { recursive: true, force: true });
  }
}

main(process.argv[2]).then(
  (message) => { console.log(`PASS ${message}`); },
  (error) => {
    const message = error instanceof Failed ? error.message : 'unexpected: ' + String(error.message).split('\n')[0];
    console.error(`FAIL: ${message.startsWith(part) ? message : `${part}: ${message}`}`);
    process.exit(1);
  },
);
