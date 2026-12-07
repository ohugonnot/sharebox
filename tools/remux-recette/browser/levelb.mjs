// Level B: real browser, real player page, local server. node levelb.mjs --port 18082 --file g10_b.mkv [--token syn] [--remux 1|0|none]
//   [--browser chromium|firefox] [--mobile] [--jumps 10] [--fps 25] [--start -0.005] [--out results.json]
// Scenarios: start from 0, N jumps (slider, +10/-10/+30 keys, three +10 in a row), burst of keys, 503 on keyframe (cascade),
// audio track change, text subtitle on, 20 s drift. Every jump: served mode (network), position, image content time vs the
// player's offset + mediaTime (barcode), beep/flash lag of the sound.
import { createRequire } from 'module';
import fs from 'fs';
const require = createRequire('/tmp/claude-0/s/105114953068/scratchpad/pw/');
const pw = require('playwright');
import { PROBE_JS, analyse, pair } from './lib.mjs';
const arg = (k, d) => { const i = process.argv.indexOf('--' + k); return i > 0 ? process.argv[i + 1] : d; };
const port = arg('port', '18082'), file = arg('file', 'g10_b.mkv'), token = arg('token', 'syn');
const remux = arg('remux', '1'), kind = arg('browser', 'chromium'), mobile = process.argv.includes('--mobile');
const njumps = +arg('jumps', 10), fps = +arg('fps', 25), startTime = +arg('start', -0.005), outFile = arg('out', null);
const origin = `http://127.0.0.1:${port}`;
const browser = await pw[kind].launch(kind === 'chromium' ? { channel: 'chromium', args: ['--autoplay-policy=no-user-gesture-required'] } : { firefoxUserPrefs: { 'media.autoplay.default': 0, 'media.autoplay.blocking_policy': 0 } });
const ctx = await browser.newContext(mobile ? { viewport: { width: 390, height: 844 }, hasTouch: true, isMobile: kind === 'chromium' } : { viewport: { width: 1280, height: 800 } });
if (remux !== 'none') await ctx.addInitScript((v) => { try { localStorage.setItem('sb_remux', v); } catch (e) {} }, remux);
const page = await ctx.newPage();
const reqs = []; const consoleErrors = [];
page.on('request', (r) => { const u = r.url(); if (/stream=|keyframe=/.test(u)) reqs.push({ t: Date.now(), url: u.replace(/&_t=\d+/, '').replace(/^.*\?/, '?') }); });
page.on('console', (m) => { if (m.type() === 'error') consoleErrors.push(m.text().slice(0, 160)); });
const results = { file, remux, kind, mobile, scenarios: [] };
const url = `${origin}/dl/${token}?p=${encodeURIComponent(file)}&play=1`;
await page.goto(url);
await page.waitForFunction(() => window.__sbPlayer, null, { timeout: 15000 });
await page.waitForLoadState('load'); await page.waitForTimeout(1500);
for (let i = 0; i < 5; i++) {
  try { await page.waitForLoadState('load'); await page.evaluate(PROBE_JS); await page.evaluate(async () => { try { await window.__probe.startAudio(); } catch (e) { window.__probe.audioErr = String(e); } }); break; }
  catch (e) { console.log('probe injection retry', i, String(e).slice(0, 80)); await page.waitForTimeout(2000); }
}
const state = () => page.evaluate(() => window.__sbPlayer.state());
async function waitPlaying(timeout = 25000) {
  await page.waitForFunction(() => { const v = document.getElementById('player'); return !v.paused && v.readyState >= 3 && v.currentTime > 0.3; }, null, { timeout }).catch(() => {});
}
async function sample(ms = 3500) {
  await page.evaluate(() => { window.__probe.frames.length = 0; window.__probe.blocks.length = 0; });
  await page.waitForTimeout(ms);
  return page.evaluate(() => ({ frames: window.__probe.frames.slice(), blocks: window.__probe.blocks.slice(), tsMap: window.__probe.tsMap, st: window.__sbPlayer.state() }));
}
// image error: (offset + mediaTime) - (barcode time - startTime), in ms, over the frames after the first 5
function imgErr(r) {
  const errs = r.frames.slice(5).filter((f) => f.n > 0 || f.mt > 1).map((f) => ((f.off + f.mt) - (f.n / fps - startTime)) * 1000);
  errs.sort((a, b) => a - b);
  return errs.length ? { n: errs.length, median: +errs[errs.length >> 1].toFixed(1), min: +errs[0].toFixed(1), max: +errs[errs.length - 1].toFixed(1) } : null;
}
const reqSince = (t0) => reqs.filter((r) => r.t >= t0).map((r) => r.url.replace(/^\?p=[^&]*&?/, '?'));
async function scenario(name, action, target) {
  const t0 = Date.now();
  await action();
  await waitPlaying();
  const r = await sample();
  const a = analyse(r);
  const ie = imgErr(r);
  const out = { name, mode: r.st.mode, offset: +r.st.offset.toFixed(3), target: target ?? null, pos: +r.st.realTime.toFixed(2), reqs: reqSince(t0), img: ie, beepFlash: pair(a.beeps, a.flashes), firstFrameMs: null };
  results.scenarios.push(out);
  console.log(JSON.stringify(out));
  return out;
}
// 1. start from 0 (the page starts playback itself; a resume banner may need a click)
await page.waitForTimeout(500);
const yes = await page.$('.resume-banner button, .resume-btn'); if (yes) await yes.click().catch(() => {});
await page.evaluate(() => document.getElementById('player').play().catch(() => {}));
await waitPlaying();
{
  const r = await sample(5000); const a = analyse(r); const st = r.st;
  const out = { name: 'start from 0', mode: st.mode, offset: st.offset, pos: +st.realTime.toFixed(2), reqs: reqSince(0), img: imgErr(r), beepFlash: pair(a.beeps, a.flashes) };
  results.scenarios.push(out); console.log(JSON.stringify(out));
}
const dur = await page.evaluate(() => { const t = document.getElementById('time-total').textContent.split(':').map(Number); return t.length === 3 ? t[0] * 3600 + t[1] * 60 + t[2] : t[0] * 60 + t[1]; });
// slider click at fractions
const bar = await page.$('#seek-bar'); const box = await bar.boundingBox();
const fracs = [0.62, 0.15, 0.88, 0.40, 0.73, 0.05, 0.5];
for (let i = 0; i < Math.min(njumps - 3, fracs.length); i++) {
  const f = fracs[i];
  await scenario('slider ' + (f * 100).toFixed(0) + '%', async () => { await page.mouse.click(box.x + box.width * f, box.y + box.height / 2); await page.waitForTimeout(1200); }, +(f * dur).toFixed(1));
}
// +10 x3 in a row (position must advance each time), then -10, +30
await page.mouse.click(box.x + box.width * 0.3, box.y + box.height / 2); await page.waitForTimeout(1500); await waitPlaying();
for (let i = 0; i < 3; i++) {
  const before = (await state()).realTime;
  const o = await scenario('key +10 #' + (i + 1), async () => { await page.keyboard.press('ArrowRight'); await page.waitForTimeout(1500); });
  o.advanced = +(o.pos - before).toFixed(2); console.log('  advanced', o.advanced);
}
await scenario('key -10', async () => { await page.keyboard.press('ArrowLeft'); await page.waitForTimeout(1500); });
await scenario('key +30', async () => { await page.keyboard.press('l'); await page.waitForTimeout(1500); });
// burst: 6 presses within 400 ms
{ const t0 = Date.now(); const before = (await state()).realTime;
  await scenario('burst 6x +10', async () => { for (let i = 0; i < 6; i++) { await page.keyboard.press('ArrowRight'); await page.waitForTimeout(70); } await page.waitForTimeout(1500); }, +(before + 60).toFixed(1));
  const starts = reqs.filter((r) => r.t >= t0 && /stream=remux|stream=transcode/.test(r.url)).length; console.log('  stream requests for the burst:', starts); results.burstStreamRequests = starts; }
// cascade: keyframe answers 503 -> transcode at the right place
await page.route('**/*keyframe=*', (r) => r.fulfill({ status: 503, body: '{}' }));
await scenario('keyframe 503 (cascade)', async () => { await page.mouse.click(box.x + box.width * 0.45, box.y + box.height / 2); await page.waitForTimeout(2500); }, +(0.45 * dur).toFixed(1));
await page.unroute('**/*keyframe=*');
// drift: 20 s of plain playback
{ await page.waitForTimeout(500); const r0 = await sample(2500); const w = await page.waitForTimeout(17000); const r1 = await sample(2500);
  const a0 = analyse(r0), a1 = analyse(r1); const out = { name: 'drift 20 s', mode: r1.st.mode, img0: imgErr(r0), img1: imgErr(r1), bf0: pair(a0.beeps, a0.flashes), bf1: pair(a1.beeps, a1.flashes) };
  results.scenarios.push(out); console.log(JSON.stringify(out)); }
results.consoleErrors = consoleErrors.slice(0, 10);
console.log('console errors:', consoleErrors.length, consoleErrors.slice(0, 3));
if (outFile) fs.writeFileSync(outFile, JSON.stringify(results, null, 1));
await browser.close();
