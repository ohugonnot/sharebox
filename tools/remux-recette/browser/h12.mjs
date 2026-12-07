// Hypotheses H1/H2 of the plan, in a real browser. node h12.mjs [chromium|firefox] PORT
//  H1: currentTime starts at 0 and the first frame has mediaTime = delay (remux from 0 and from a keyframe)
//  H2: a sound that starts 0.3 s after the picture is NOT glued back by the browser (beep-flash lag differs by ~300 ms)
import { createRequire } from 'module';
const require = createRequire('/tmp/claude-0/s/105114953068/scratchpad/pw/');
const pw = require('playwright');
import { PROBE_JS, analyse, pair } from './lib.mjs';
const kind = process.argv[2] || 'chromium', port = process.argv[3] || '18082';
const browser = await pw[kind].launch(kind === 'chromium' ? { channel: 'chromium', args: ['--autoplay-policy=no-user-gesture-required'] } : { firefoxUserPrefs: { 'media.autoplay.default': 0, 'media.autoplay.blocking_policy': 0 } });
const ctx = await browser.newContext();
const page = await ctx.newPage();
const origin = `http://127.0.0.1:${port}`;
await page.route('**/h.html', (r) => r.fulfill({ contentType: 'text/html', body: '<video id="player" playsinline></video>' }));
await page.goto(origin + '/h.html');
async function run(url, secs = 7) {
  await page.evaluate(PROBE_JS);
  await page.evaluate(async (u) => { const v = document.getElementById('player'); v.src = u; await window.__probe.startAudio(); await v.play(); }, url);
  await page.waitForTimeout(secs * 1000);
  const res = await page.evaluate(() => { const p = window.__probe; const v = document.getElementById('player'); v.pause(); return { frames: p.frames, blocks: p.blocks, tsMap: p.tsMap, ct: v.currentTime, err: p.err }; });
  await page.evaluate(() => { const v = document.getElementById('player'); v.removeAttribute('src'); v.load(); });
  await page.reload();
  return res;
}
const q = (f, extra) => `${origin}/dl/syn?p=${f}&stream=remux&audio=0${extra || ''}`;
const out = {};
for (const [name, url] of [['g10_b from 0', q('g10_b.mkv')], ['g10_b from 20.005', q('g10_b.mkv', '&start=20.005')], ['g10_b_mp4 from 0', q('g10_b_mp4.mp4')], ['adly300 from 0', q('adly300.mkv')], ['aadv200 from 0', q('aadv200.mkv')]]) {
  const r = await run(url);
  const f0 = r.frames[0];
  const a = analyse(r);
  out[name] = { firstFrameMediaTime: f0 && +f0.mt.toFixed(4), firstFrameCt: f0 && +f0.ct.toFixed(4), barcodeFirst: f0 && f0.n, frames: r.frames.length, beepFlash: pair(a.beeps, a.flashes), err: r.err };
  console.log(name, JSON.stringify(out[name]));
}
await browser.close();
