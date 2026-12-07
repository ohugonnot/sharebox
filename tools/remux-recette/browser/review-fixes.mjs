// Review T1 fixes, real Chromium on the local recette server. node review-fixes.mjs --port 18091 [--file g10_b.mkv]
// 1. keyframe= request delayed by 2 s (page.route): the position shown during the wait is the asked time, a +10 pressed
//    meanwhile is taken into account (its debounce expires before the answer).
// 2. three +10 in a row from 24 s on a 20 s GOP file: the position advances each time, never goes back.
import { createRequire } from 'module';
const require = createRequire(process.env.SBR_PW || '/tmp/claude-0/s/105114953068/scratchpad/pw/');
const pw = require('playwright');
const arg = (k, d) => { const i = process.argv.indexOf('--' + k); return i > 0 ? process.argv[i + 1] : d; };
const port = arg('port', '18091');
const out = { port, delay: null, gop20: [] };
const browser = await pw.chromium.launch({ channel: 'chromium', args: ['--autoplay-policy=no-user-gesture-required'] });

async function open(file) {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  await ctx.addInitScript(() => { try { localStorage.setItem('sb_remux', '1'); } catch (e) {} });
  const page = await ctx.newPage();
  const reqs = [];
  page.on('request', (r) => { const u = r.url(); if (/stream=|keyframe=/.test(u)) reqs.push({ t: Date.now(), url: u.replace(/^.*\?/, '?').replace(/^\?p=[^&]*&?/, '?') }); });
  await page.goto(`http://127.0.0.1:${port}/dl/syn?p=${encodeURIComponent(file)}&play=1`);
  await page.waitForFunction(() => window.__sbPlayer, null, { timeout: 15000 });
  await page.waitForTimeout(1500);
  const yes = await page.$('.resume-banner button, .resume-btn'); if (yes) await yes.click().catch(() => {});
  await page.evaluate(() => document.getElementById('player').play().catch(() => {}));
  await waitPlaying(page);
  return { ctx, page, reqs };
}
const waitPlaying = (page, timeout = 25000) => page.waitForFunction(() => { const v = document.getElementById('player'); return !v.paused && v.readyState >= 3 && v.currentTime > 0.3; }, null, { timeout }).catch(() => {});
const st = (page) => page.evaluate(() => { const s = window.__sbPlayer.state(); const v = document.getElementById('player'); return { rt: +s.realTime.toFixed(2), mode: s.mode, off: +s.offset.toFixed(2), paused: v.paused, shown: document.getElementById('time-current').textContent }; });

// ---- 1. delayed keyframe
{
  const { ctx, page, reqs } = await open(arg('file', 'g10_b.mkv'));
  await page.waitForTimeout(3000);
  await page.route('**/*keyframe=*', async (route) => { await new Promise((r) => setTimeout(r, 2000)); await route.continue(); });
  const bar = await page.$('#seek-bar'); const box = await bar.boundingBox();
  const T0 = Date.now(); reqs.length = 0;
  await page.mouse.click(box.x + box.width * 0.5, box.y + box.height / 2);   // 60 s of 120
  const samples = [];
  await page.waitForTimeout(1000); samples.push({ at: Date.now() - T0, ...(await st(page)) });
  await page.keyboard.press('ArrowRight');                                  // +10 during the wait
  const tPress = Date.now() - T0;
  await page.waitForTimeout(500); samples.push({ at: Date.now() - T0, ...(await st(page)) });
  await page.waitForTimeout(500); samples.push({ at: Date.now() - T0, ...(await st(page)) });
  await waitPlaying(page); await page.waitForTimeout(1500);
  const fin = await st(page);
  out.delay = { pressedAtMs: tPress, duringWait: samples, final: fin, reqs: reqs.map((r) => r.url) };
  console.log(JSON.stringify(out.delay));
  await ctx.close();
}
// ---- 2. three +10 on a 20 s GOP file
{
  const { ctx, page, reqs } = await open('g20_b.mkv');
  const bar = await page.$('#seek-bar'); const box = await bar.boundingBox();
  await page.mouse.click(box.x + box.width * 0.2, box.y + box.height / 2);   // 24 s
  await page.waitForTimeout(2500); await waitPlaying(page); await page.waitForTimeout(500);
  for (let i = 0; i < 3; i++) {
    const before = await st(page); const t0 = Date.now();
    await page.keyboard.press('ArrowRight');
    await page.waitForTimeout(2500); await waitPlaying(page); await page.waitForTimeout(1200);
    const after = await st(page);
    const r = reqs.filter((x) => x.t >= t0).map((x) => x.url);
    out.gop20.push({ before: before.rt, after: after.rt, advanced: +(after.rt - before.rt).toFixed(2), mode: after.mode, reqs: r });
    console.log(JSON.stringify(out.gop20[i]));
  }
  await ctx.close();
}
// ---- 3. keyframe answers busy once, then ok: this start transcodes, nothing is saved, the next jump and a reload remux again
{
  const { ctx, page, reqs } = await open(arg('file', 'g10_b.mkv'));
  await page.waitForTimeout(2000);
  let n = 0;
  await page.route('**/*keyframe=*', async (route) => { if (n++ === 0) await route.fulfill({ status: 200, contentType: 'application/json', body: '{"ok":false,"reason":"busy"}' }); else await route.continue(); });
  const bar = await page.$('#seek-bar'); const box = await bar.boundingBox();
  reqs.length = 0;
  await page.mouse.click(box.x + box.width * 0.5, box.y + box.height / 2);
  await page.waitForTimeout(2500); await waitPlaying(page); await page.waitForTimeout(500);
  const a = await st(page);
  const streamsA = reqs.filter((r) => /stream=/.test(r.url)).map((r) => r.url);
  await page.waitForTimeout(16000);                                          // the 15 s save
  const saved = await page.evaluate(() => { const k = Object.keys(localStorage).find((x) => x.startsWith('player_cfg_')); return k ? JSON.parse(localStorage.getItem(k)).mode : null; });
  reqs.length = 0;
  await page.mouse.click(box.x + box.width * 0.25, box.y + box.height / 2);
  await page.waitForTimeout(2500); await waitPlaying(page); await page.waitForTimeout(500);
  const b = await st(page);
  const streamsB = reqs.filter((r) => /stream=/.test(r.url)).map((r) => r.url);
  await page.unroute('**/*keyframe=*');
  await page.reload(); await page.waitForFunction(() => window.__sbPlayer, null, { timeout: 15000 }); await page.waitForTimeout(2500);
  const c = await st(page);
  out.busy = { firstJump: { mode: a.mode, streams: streamsA }, savedModeAfter16s: saved, nextJump: { mode: b.mode, streams: streamsB }, afterReload: c.mode };
  console.log(JSON.stringify(out.busy));
  await ctx.close();
}
await browser.close();
console.log('RESULT', JSON.stringify({ delayFinal: out.delay.final.rt, advances: out.gop20.map((g) => g.advanced) }));
