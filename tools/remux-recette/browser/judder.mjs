// Level B "regularity": plays each file in Chromium and records requestVideoFrameCallback (mediaTime, presentedFrames, display time)
// and getVideoPlaybackQuality (dropped frames). A remux that glues frames together shows as dropped frames and as 83 ms media-time
// steps instead of 42. usage: node judder.mjs FPS SRC... [--secs 14]
//   SRC = a local file (served here with Range support, read only) or an http(s) URL (a stream of the recette server).
// Real site: JUDDER_SITE=https://host JUDDER_USER=login JUDDER_PWFILE=file (Digest through the browser context; the video is created in a page of that site,
// SRC are then paths like /dl/home?p=...&stream=remux&... on the site, the password is never printed).
// Env PW_DIR: directory holding node_modules/playwright (default: the scratch install used by the other level-B scripts).
import { createRequire } from 'module';
import http from 'http';
import fs from 'fs';
const require = createRequire((process.env.PW_DIR || '/tmp/claude-0/s/105114953068/scratchpad/pw') + '/');
const { chromium } = require('playwright');
const args = process.argv.slice(2);
const secsI = args.indexOf('--secs'); const maxSecs = secsI >= 0 ? +args.splice(secsI, 2)[1] : 14;
const [fpsS, ...srcs] = args; const fps = Number(fpsS);
const files = new Map();
const srv = http.createServer((req, res) => {
  const u = decodeURIComponent(req.url.split('?')[0]);
  if (u === '/page.html') { res.setHeader('content-type', 'text/html'); return res.end('<!doctype html><video width=640 playsinline></video>'); }
  const f = files.get(u); if (!f) { res.statusCode = 404; return res.end(); }
  const size = fs.statSync(f).size; const m = /bytes=(\d*)-(\d*)/.exec(req.headers.range || '');
  const a = m && m[1] ? +m[1] : 0; const b = m && m[2] ? +m[2] : size - 1;
  res.writeHead(m ? 206 : 200, { 'content-type': f.endsWith('.mp4') ? 'video/mp4' : 'video/x-matroska', 'accept-ranges': 'bytes', 'content-length': b - a + 1, ...(m ? { 'content-range': `bytes ${a}-${b}/${size}` } : {}) });
  fs.createReadStream(f, { start: a, end: b }).pipe(res);
});
await new Promise((r) => srv.listen(0, '127.0.0.1', r));
const base = `http://127.0.0.1:${srv.address().port}`;
const site = process.env.JUDDER_SITE;
const b = await chromium.launch({ args: ['--autoplay-policy=no-user-gesture-required'] });
for (const s of srcs) {
  let src = s; if (!site && !/^https?:/.test(s)) { src = '/f' + files.size + '.' + s.split('.').pop(); files.set(src, s); src = base + src; }
  const ctx = site ? await b.newContext({ httpCredentials: { username: process.env.JUDDER_USER, password: fs.readFileSync(process.env.JUDDER_PWFILE, 'utf8').trim() } }) : await b.newContext();
  const p = await ctx.newPage();
  if (site) { await p.goto(site + '/'); await p.evaluate(() => { document.body.innerHTML = '<video width=640 playsinline></video>'; }); src = site + s; }
  else await p.goto(base + '/page.html');
  const r = await p.evaluate(async ({ src, maxSecs }) => {
    const v = document.querySelector('video'); v.muted = true; v.src = src;
    const fr = []; const cb = (now, m) => { fr.push([m.mediaTime, m.presentedFrames, m.expectedDisplayTime]); v.requestVideoFrameCallback(cb); };
    v.requestVideoFrameCallback(cb);
    await v.play(); await new Promise((res) => { v.onended = res; setTimeout(res, maxSecs * 1000 + 6000); });
    const q = v.getVideoPlaybackQuality();
    return { fr, total: q.totalVideoFrames, dropped: q.droppedVideoFrames, dur: v.duration, err: v.error && v.error.message };
  }, { src, maxSecs });
  const fr = r.fr.slice(3); const T = 1000 / fps; // the first 3 callbacks are the start-up
  const d = fr.slice(1).map((x, i) => (x[0] - fr[i][0]) * 1000);
  const skipped = fr.slice(1).reduce((t, x, i) => t + (x[1] - fr[i][1] - 1), 0);
  const ok = d.filter((x) => Math.abs(x - T) <= 2.5).length;
  const hist = {}; for (const x of d) { const k = Math.round(x / (T / 2)) * (T / 2) | 0; hist[k] = (hist[k] || 0) + 1; }
  console.log(JSON.stringify({ f: s.replace(/^.*\//, '').slice(0, 60), cb: fr.length, total: r.total, dropped: r.dropped, mediaTime_ok: ok, mediaTime_anormaux: d.length - ok, sautees_presentedFrames: skipped, hist_dMediaTime_ms: hist, err: r.err }));
  await p.close(); await ctx.close();
}
await b.close(); srv.close();
