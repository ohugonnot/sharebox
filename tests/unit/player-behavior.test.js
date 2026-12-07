'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { createPlayer, PROBE_H264 } = require('./player-harness.js');

async function started(opts) {
  const p = createPlayer(opts);
  await p.answerProbe(PROBE_H264);
  await p.tick(10);
  return p;
}

test('harness: with the probe, the page starts a remux stream from 0', async () => {
  const p = await started();
  assert.equal(p.state().mode, 'remux');
  assert.match(p.streamSrcs().pop(), /stream=remux/);
});

// ---- helpers
const PICK = (prev, next) => ({ ok: true, prev, next, offsetPrev: prev - 0.08, offsetNext: next === null ? null : next - 0.08, delay: 0.08, ss: prev + 0.14 });
async function answerKeyframe(p, body, status) {
  const reqs = p.keyframeReqs(); const r = reqs[reqs.length - 1];
  if (body instanceof Error) r.reject(body); else r.resolve(body, status);
  await p.flush();
}
async function jumpTo(p, frac) { await p.clickBar(frac); await p.tick(900); }   // debounce 600 ms
const lastSrc = (p) => p.video.srcs[p.video.srcs.length - 1];
async function playAt(p, frac) { await p.playing(120); await jumpTo(p, frac); }

test('a transient keyframe failure (busy) transcodes this start only: not confirmed, not saved, not carried to the next jump', async () => {
  const p = await started();
  await p.playing(120);
  await jumpTo(p, 0.5);                                                    // 60 s
  assert.equal(p.keyframeReqs().length, 1);
  await answerKeyframe(p, { ok: false, reason: 'busy' });
  assert.match(lastSrc(p), /stream=transcode.*start=60\.0/, 'transcode at the asked time');
  await p.playing(120);
  assert.equal(p.state().mode, 'transcode');
  await p.tick(16000);                                                     // the periodic save (15 s)
  const cfg = JSON.parse(p.store['player_cfg_/dl/tp=film.mkv&']);
  assert.notEqual(cfg.mode, 'transcode', 'a busy probe slot must not become the mode of the file');
  // next jump: the remux is asked again
  await jumpTo(p, 0.25);
  assert.equal(p.keyframeReqs().length, 2, 'the next jump asks the keyframe again');
  await answerKeyframe(p, PICK(30, 40));
  assert.match(lastSrc(p), /stream=remux.*start=30\.000/);
  // reload (new page, same storage): the remux is chosen again
  const q = createPlayer({ storage: p.store });
  await q.answerProbe(PROBE_H264); await q.tick(10);
  assert.equal(q.state().mode, 'remux');
});

test('keyframe_unknown / network error / abandon after 4 s: same, transcode at t without confirming', async () => {
  for (const how of ['unknown', 'error', 'timeout']) {
    const p = await started();
    await p.playing(120);
    await jumpTo(p, 0.5);
    if (how === 'unknown') await answerKeyframe(p, { ok: false, reason: 'unknown' });
    else if (how === 'error') await answerKeyframe(p, new Error('net'));
    else await p.tick(4100);
    assert.match(lastSrc(p), /stream=transcode.*start=60\.0/, how);
    await p.playing(120);
    await p.tick(16000);
    assert.notEqual(JSON.parse(p.store['player_cfg_/dl/tp=film.mkv&']).mode, 'transcode', how);
  }
});

test('a forward jump whose keyframes are both unusable transcodes at t instead of going back', async () => {
  const p = await started();
  await p.playing(120);
  await jumpTo(p, 0.2);                                                    // 24 s
  await answerKeyframe(p, PICK(20, 40));
  await p.playing(120);
  p.video.currentTime = 4.1;                                               // position 24 s
  await p.key('ArrowRight');                                               // +10 -> 34 s, next unknown (GOP 20 s)
  await p.tick(900);
  await answerKeyframe(p, PICK(20, null));
  assert.match(lastSrc(p), /stream=transcode.*start=3[34]/, 'no step back to 20 s');
});

test('three stalls in 60 s: the remux falls back to a transcode that IS confirmed and saved (the line cannot follow)', async () => {
  const p = await started();
  await p.playing(120);
  await p.tick(4000);
  for (let i = 0; i < 3; i++) { p.video.dispatch('waiting'); await p.tick(5000); }
  assert.match(lastSrc(p), /stream=transcode/);
  await p.playing(120);
  await p.tick(16000);
  assert.equal(p.state().mode, 'transcode');
});

test('a +10 pressed while the keyframe is asked is not lost, and the position shown is the asked time', async () => {
  const p = await started();
  await p.playing(120);
  p.video.currentTime = 12.5;
  await jumpTo(p, 0.5);                                                    // keyframe request pending, player paused
  assert.equal(p.video.paused, true);
  assert.equal(Math.round(p.state().realTime), 60, 'position = asked time during the wait');
  await p.key('ArrowRight');
  await p.tick(900);
  assert.equal(p.keyframeReqs().length, 2, '+10 restarts the lookup at 70 s');
  assert.match(p.keyframeReqs()[1].url, /keyframe=70/);
});

test('a +10 pressed while the keyframe request fails is kept (transcode starts at 70, not 60)', async () => {
  const p = await started();
  await p.playing(120);
  await jumpTo(p, 0.5);
  await p.key('ArrowRight');                                               // pending target 70 (debounce not elapsed)
  await answerKeyframe(p, { ok: false, reason: 'busy' }, 200);             // the first request answers meanwhile
  await p.tick(900);
  const srcs = p.streamSrcs();
  assert.match(srcs[srcs.length - 1], /start=70/, 'the pressed key counts');
});

test('leaving a burnt-in picture subtitle brings the remux back; a quality chosen meanwhile keeps the transcode', async () => {
  const probe = Object.assign({}, PROBE_H264, { subtitles: [{ index: 0, type: 'image', label: 'FR', lang: 'fr' }, { index: 1, type: 'text', label: 'EN', lang: 'en' }], videoHeight: 1080 });
  for (const quality of [false, true]) {
    const p = createPlayer(); await p.answerProbe(probe); await p.tick(10);
    await p.playing(120);
    const sub = p.select('subtitle');
    sub.value = '0'; sub.dispatch('change'); await p.tick(10);
    assert.match(lastSrc(p), /stream=transcode.*burnSub=0/);
    if (quality) { const q = p.select('quality'); q.value = '480'; q.dispatch('change'); await p.tick(10); }
    sub.value = '1'; sub.dispatch('change'); await p.tick(10);
    if (quality) assert.equal(p.state().mode, 'transcode', 'viewer chose a quality: not overridden');
    else assert.equal(p.state().mode, 'remux', 'back to the remux');
  }
});

test('a 503 on the stream itself (remux_start_unknown reaches the player as a media error 4): transcode this start, not saved', async () => {
  const p = await started();
  await p.playing(120);
  await jumpTo(p, 0.5);
  await answerKeyframe(p, PICK(60, 70));
  assert.match(lastSrc(p), /stream=remux/);
  p.video.error = { code: 4 }; p.video.dispatch('error');
  await p.tick(10);
  assert.match(lastSrc(p), /stream=transcode/);
  p.video.error = null;
  await p.playing(120);
  await p.tick(16000);
  assert.notEqual(JSON.parse(p.store['player_cfg_/dl/tp=film.mkv&']).mode, 'transcode');
  await jumpTo(p, 0.25);
  assert.equal(p.keyframeReqs().length, 2, 'the remux is tried again at the next jump');
});

test('two transient fallbacks in a row become a confirmed transcode (no endless retry of a remux that cannot work)', async () => {
  const p = await started();
  await p.playing(120);
  for (let i = 0; i < 2; i++) { await jumpTo(p, 0.3 + i * 0.1); await answerKeyframe(p, { ok: false, reason: 'busy' }); await p.playing(120); }
  await jumpTo(p, 0.7);
  assert.match(lastSrc(p), /stream=transcode/, 'no more keyframe request');
  await p.tick(16000);
  assert.equal(JSON.parse(p.store['player_cfg_/dl/tp=film.mkv&']).mode, 'transcode');
});

test('a pause pressed while the keyframe is asked (after the viewer resumed the old stream) is not undone when the new stream loads', async () => {
  const p = await started();
  await p.playing(120);
  await jumpTo(p, 0.5);                       // the player paused itself to wait for the keyframe
  await p.key('k');                           // viewer: play (old stream goes on)...
  assert.equal(p.video.paused, false);
  await p.key('k');                           // ...then pause
  assert.equal(p.video.paused, true);
  const before = p.video.playCalls;
  await answerKeyframe(p, PICK(60, 70));
  assert.match(lastSrc(p), /stream=remux/);
  assert.equal(p.video.playCalls, before, 'loadSource must not call play(): the viewer paused');
});
