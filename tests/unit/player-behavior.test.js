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

const CFG_KEY = 'player_cfg_/dl/tp=film.mkv&';
const cfgMode = (p) => JSON.parse(p.store[CFG_KEY]).mode;

test('P2 rule: fall, remux played, fall again -> never sticky; fall, fall -> transcode for the PAGE (never saved), reload asks the remux', async () => {
  const p = await started();
  await p.playing(120);
  await jumpTo(p, 0.3); await answerKeyframe(p, { ok: false, reason: 'busy' }); await p.playing(120);
  await jumpTo(p, 0.4); await answerKeyframe(p, PICK(48, 58)); await p.playing(120);          // the remux played in between
  assert.match(lastSrc(p), /stream=remux/);
  await jumpTo(p, 0.6); await answerKeyframe(p, { ok: false, reason: 'busy' }); await p.playing(120);   // a first fall again
  const kf = p.keyframeReqs().length;
  await jumpTo(p, 0.7);
  assert.equal(p.keyframeReqs().length, kf + 1, 'not sticky: the remux is asked again');
  await answerKeyframe(p, { ok: false, reason: 'busy' }); await p.playing(120);                // second fall in a row
  const kf2 = p.keyframeReqs().length;
  await jumpTo(p, 0.5);
  assert.equal(p.keyframeReqs().length, kf2, 'sticky for the page: no more keyframe request');
  assert.match(lastSrc(p), /stream=transcode/);
  await p.playing(120);
  await p.tick(16000);
  assert.notEqual(cfgMode(p), 'transcode', 'the page-long fallback is never saved');
  const q = createPlayer({ storage: p.store });
  await q.answerProbe(PROBE_H264); await q.tick(10);
  assert.equal(q.state().mode, 'remux', 'reload: the remux again');
});

test('P1: a decode error on the passing transcode is not turned into a lasting mode by the cascade', async () => {
  const p = await started();
  await p.playing(120);
  await jumpTo(p, 0.5); await answerKeyframe(p, PICK(60, 70));
  p.video.error = { code: 4 }; p.video.dispatch('error'); await p.tick(10);   // 503: this start only
  const n = p.streamSrcs().length;
  p.video.error = { code: 3 }; p.video.dispatch('error'); await p.tick(10);   // the transcode itself fails
  assert.equal(p.streamSrcs().length, n, 'no second cascade restart');
  assert.notEqual(p.state().mode, 'native');
});

test('R3-B: an image subtitle burnt during a passing transcode: leaving it brings the remux back, nothing saved as transcode', async () => {
  const probe = Object.assign({}, PROBE_H264, { subtitles: [{ index: 0, type: 'image', label: 'FR', lang: 'fr' }, { index: 1, type: 'text', label: 'EN', lang: 'en' }], videoHeight: 1080 });
  const p = createPlayer(); await p.answerProbe(probe); await p.tick(10);
  await p.playing(120);
  await jumpTo(p, 0.5); await answerKeyframe(p, { ok: false, reason: 'busy' }); await p.playing(120);
  const sub = p.select('subtitle');
  sub.value = '0'; sub.dispatch('change'); await p.tick(10);
  sub.value = '1'; sub.dispatch('change'); await p.tick(10);
  assert.equal(p.state().mode, 'remux');
  await answerKeyframe(p, PICK(60, 70)); await p.playing(120);
  await p.tick(16000);
  assert.notEqual(cfgMode(p), 'transcode', 'the burn saved transcode while it lasted; leaving it must save the file\'s mode again');
});

test('R3-A: the mode button during a passing transcode makes the transcode the viewer\'s choice (no silent return to the remux)', async () => {
  const p = await started({ storage: { pref_quality: '480' } }); // 720 p source at 480: the button goes to the next transcode quality
  await p.playing(120);
  await jumpTo(p, 0.5); await answerKeyframe(p, { ok: false, reason: 'busy' }); await p.playing(120);
  const modeBtn = p.created.find((e) => e.title === 'Cliquer pour changer le mode de lecture');
  const kf = p.keyframeReqs().length;
  modeBtn.dispatch('click'); await p.tick(10);
  assert.match(lastSrc(p), /stream=transcode/);
  assert.equal(p.keyframeReqs().length, kf, 'no remux request behind the x264 label');
  assert.equal(p.state().mode, 'transcode');
});

test('R3-C: a pause pressed during the wait is respected when the keyframe lookup fails too', async () => {
  for (const how of ['busy', 'timeout']) {
    const p = await started();
    await p.playing(120);
    await jumpTo(p, 0.5);
    await p.key('k'); await p.key('k');
    assert.equal(p.video.paused, true);
    const before = p.video.playCalls;
    if (how === 'busy') await answerKeyframe(p, { ok: false, reason: 'busy' }); else await p.tick(4100);
    assert.match(lastSrc(p), /stream=transcode/, how);
    assert.equal(p.video.playCalls, before, how + ': no play() after the viewer paused');
  }
});

test('R3-D: the old stream playing again during the wait does not reset the fall counter', async () => {
  const p = await started();
  await p.playing(120);
  await jumpTo(p, 0.3); await answerKeyframe(p, { ok: false, reason: 'busy' }); await p.playing(120);   // fall 1
  await jumpTo(p, 0.5);                       // remux wait, old stream paused
  await p.key('k');                           // viewer resumes the old (transcoded) stream
  await p.playing(120);
  await answerKeyframe(p, { ok: false, reason: 'busy' });   // fall 2 in a row
  await p.playing(120);
  const kf = p.keyframeReqs().length;
  await jumpTo(p, 0.2);
  assert.equal(p.keyframeReqs().length, kf, 'two falls in a row: sticky for the page');
});

// ---- T4
const AUDIO2 = Object.assign({}, PROBE_H264, { audio: [{ index: 0, codec: 'aac', start: -0.005, label: 'FR' }, { index: 1, codec: 'dts', start: -0.005, label: 'EN' }] });
async function stickyOnTrack1() {   // native-capable track 0 (aac in mkv), track 1 needs the remux; two refused starts on track 1
  const p = createPlayer({ canPlay: true }); await p.answerProbe(AUDIO2); await p.tick(10);
  await p.playing(120); await p.tick(5000);
  const audioSel = p.select('audio');
  p.video.currentTime = 30; audioSel.value = '1'; audioSel.dispatch('change'); await p.tick(10);
  await answerKeyframe(p, { ok: false, reason: 'busy' }); await p.playing(120);
  await jumpTo(p, 0.5); await answerKeyframe(p, { ok: false, reason: 'busy' }); await p.playing(120);
  return { p, audioSel };
}

test('S1: page-sticky remux fallback does not transcode a track that plays natively', async () => {
  const { p, audioSel } = await stickyOnTrack1();
  audioSel.value = '0'; audioSel.dispatch('change'); await p.tick(10);
  assert.doesNotMatch(lastSrc(p), /stream=transcode|stream=remux/, 'native URL');
  assert.equal(p.state().mode, 'native');
});

test('S1b: after that, a seek uses currentTime on the native stream (offset 0), no restart', async () => {
  const { p, audioSel } = await stickyOnTrack1();
  audioSel.value = '0'; audioSel.dispatch('change'); await p.tick(10); await p.playing(120);
  const n = p.streamSrcs().length;
  await jumpTo(p, 0.8);
  assert.equal(p.state().offset, 0);
  assert.equal(p.streamSrcs().length, n, 'no new stream: the browser seeks');
  assert.ok(Math.abs(p.video.currentTime - 96) < 1, 'currentTime = 96, got ' + p.video.currentTime);
});

test('S2: two refused starts (error 4) in a row: sticky for the page, never saved, no keyframe request at the next jump', async () => {
  const p = await started();
  await p.playing(120);
  await jumpTo(p, 0.3); await answerKeyframe(p, PICK(34, 46));
  p.video.error = { code: 4 }; p.video.dispatch('error'); await p.tick(10); p.video.error = null;
  await p.playing(120);
  await jumpTo(p, 0.5); await answerKeyframe(p, PICK(58, 70));
  p.video.error = { code: 4 }; p.video.dispatch('error'); await p.tick(10); p.video.error = null;
  await p.playing(120); await p.tick(16000);
  assert.notEqual(cfgMode(p), 'transcode');
  const kf = p.keyframeReqs().length; await jumpTo(p, 0.7);
  assert.equal(p.keyframeReqs().length, kf, 'sticky for the page');
});

test('M9: sticky for the page, native track, then the mode button to the remux: the keyframe is asked (explicit choice lifts the stickiness)', async () => {
  const { p, audioSel } = await stickyOnTrack1();
  audioSel.value = '0'; audioSel.dispatch('change'); await p.tick(10); await p.playing(120);
  assert.equal(p.state().mode, 'native');
  const kf = p.keyframeReqs().length;
  const btn = p.created.find((e) => e.title === 'Cliquer pour changer le mode de lecture');
  btn.dispatch('click'); await p.tick(10);                                  // native -> remux
  assert.equal(p.keyframeReqs().length, kf + 1, 'the remux asks its keyframe');
});

test('bonus: the old stream playing again during the keyframe wait does not confirm the remux', async () => {
  const p = createPlayer(); await p.answerProbe(PROBE_H264); await p.tick(10);
  await p.playing(120);                       // first remux playing, 3 s confirmation timer armed
  await p.tick(1000);
  await jumpTo(p, 0.5);                       // wait for the keyframe, old stream paused
  await p.key('k'); await p.playing(120);     // old stream resumed: 'playing' again
  await p.tick(3500);                         // the confirmation timers fire while the wait lasts
  assert.equal(p.state().confirmed, '', 'not confirmed by the old stream');
});

// ---- the way back to the remux once the viewer left it (lot 4 listening, 07/12/2026)
const PROBE_EAC3 = Object.assign({}, PROBE_H264, { audio: [{ index: 0, codec: 'eac3', start: -0.005, label: 'FR' }] });
const modeBtnOf = (p) => p.created.find((e) => e.title === 'Cliquer pour changer le mode de lecture');

test('quality menu: "Original (remux)" brings the remux back after a quality was chosen, and is saved', async () => {
  const p = createPlayer(); await p.answerProbe(PROBE_EAC3); await p.tick(10); await p.playing(120);
  const q = p.select('quality');
  assert.ok(q.children.some((o) => o.value === 'remux'), 'the option exists for an opt-in browser');
  q.value = '480'; q.dispatch('change'); await p.tick(10);
  assert.match(lastSrc(p), /stream=transcode/);
  await p.playing(120);
  const kf = p.keyframeReqs().length;
  q.value = 'remux'; q.dispatch('change'); await p.tick(10);
  assert.equal(p.state().mode, 'remux');
  assert.equal(p.state().confirmed, 'remux');
  assert.ok(p.keyframeReqs().length > kf || /stream=remux/.test(lastSrc(p)), 'a remux start (keyframe asked, or a remux stream from 0)');
  assert.equal(q.value, 'remux', 'the menu shows the remux');
});

test('mode button on a file the browser cannot read natively: after the last quality, back to the remux (not an endless quality loop)', async () => {
  const p = createPlayer(); await p.answerProbe(PROBE_EAC3); await p.tick(10); await p.playing(120);
  const btn = modeBtnOf(p);
  const seen = [];
  for (let i = 0; i < 5; i++) { btn.dispatch('click'); await p.tick(10); await p.playing(120); seen.push(p.state().mode); }
  assert.equal(seen[0], 'transcode', 'remux -> first quality');
  assert.ok(seen.slice(1).includes('remux'), 'the cycle comes back to the remux: ' + seen.join(','));
});

test('no remux option without the opt-in', async () => {
  const p = createPlayer({ config: { remuxMode: 'off' } }); await p.answerProbe(PROBE_EAC3); await p.tick(10);
  const q = p.select('quality');
  assert.ok(q && !q.children.some((o) => o.value === 'remux'));
});

test('cascade: native that fails goes to the remux when it can carry the file, then to the transcode', async () => {
  const PROBE_MP4_AAC = Object.assign({}, PROBE_H264, { isMKV: false, isMP4: true, audio: [{ index: 0, codec: 'aac', start: -0.005, label: 'FR' }] });
  const p = createPlayer({ canPlay: true }); await p.answerProbe(PROBE_MP4_AAC); await p.tick(10);
  assert.equal(p.state().mode, 'native', 'mp4 + aac: native first');
  p.video.error = { code: 3 }; p.video.dispatch('error'); await p.tick(10);
  assert.equal(p.state().mode, 'remux', 'native failed: remux next');
  p.video.error = { code: 3 }; p.video.dispatch('error'); await p.tick(10);
  assert.equal(p.state().mode, 'transcode', 'remux failed too: transcode');
});

test('containers a browser cannot open (MPEG-TS, MPEG-PS, ASF, FLV, AVI) never start native: remux when the streams can be copied, else transcode', async () => {
  const cases = [
    ['mpegts h264/aac', { videoCodec: 'h264', audio: [{ index: 0, codec: 'aac', start: -0.005, label: 'FR' }] }, 'remux'],
    ['m2ts h264/ac3', { videoCodec: 'h264', audio: [{ index: 0, codec: 'ac3', start: -0.005, label: 'FR' }] }, 'remux'],
    ['mpeg-ps mpeg2/mp2', { videoCodec: 'mpeg2video', audio: [{ index: 0, codec: 'mp2', start: -0.005, label: 'FR' }] }, 'transcode'],
    ['asf wmv2/wma', { videoCodec: 'wmv2', audio: [{ index: 0, codec: 'wmav2', start: -0.005, label: 'FR' }] }, 'transcode'],
    ['flv flv1/mp3', { videoCodec: 'flv1', audio: [{ index: 0, codec: 'mp3', start: -0.005, label: 'FR' }] }, 'transcode'],
    ['avi mpeg4/mp3', { videoCodec: 'mpeg4', audio: [{ index: 0, codec: 'mp3', start: -0.005, label: 'FR' }] }, 'transcode'],
  ];
  for (const [name, over, want] of cases) {
    const p = createPlayer({ canPlay: true });
    await p.answerProbe(Object.assign({}, PROBE_H264, { isMKV: false, isMP4: false }, over)); await p.tick(10);
    assert.equal(p.state().mode, want, name);
  }
});

// ---- subtitles: the server answers 503 while a pre-cache of the file runs
const VTT = 'WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nbonjour\n';
test('subtitles: a 503 (pre-cache still running) shows "Chargement des sous-titres" and is asked again, then displayed', async () => {
  const probe = Object.assign({}, PROBE_H264, { subtitles: [{ index: 0, type: 'text', label: 'FR', lang: 'fr', codec: 'subrip' }] });
  const p = createPlayer({ manualFetch: /subtitle=/ }); await p.answerProbe(probe); await p.tick(10);
  await p.playing(120);
  const sub = p.select('subtitle');
  sub.value = '0'; sub.dispatch('change'); await p.flush();
  const reqs = () => p.fetches.filter((f) => /subtitle=0/.test(f.url));
  assert.equal(reqs().length, 1);
  reqs()[0].resolve('', 503); await p.flush();
  assert.match(p.els['hint'].textContent + p.els['hint'].querySelector('.player-hint-text').textContent, /Chargement des sous-titres/);
  await p.tick(5000);
  assert.equal(reqs().length, 2, 'asked again');
  reqs()[1].resolve(VTT, 200); await p.flush();
  assert.match(p.els['hint'].querySelector('.player-hint-text').textContent, /^(?!.*Chargement des sous-titres)/, 'message gone');
});

const SUBS2 = Object.assign({}, PROBE_H264, { subtitles: [
  { index: 0, type: 'text', label: 'FR', lang: 'fr', codec: 'subrip' },
  { index: 1, type: 'text', label: 'EN', lang: 'en', codec: 'subrip' },
  { index: 2, type: 'unknown', label: 'FRE (non pris en charge)', lang: 'fr', codec: null }] });
const hintOf = (p) => p.els['hint'].querySelector('.player-hint-text').textContent;
const subReqs = (p, n) => p.fetches.filter((f) => new RegExp('subtitle=' + n + '$').test(f.url));
async function subsSetup(probe, storage) {
  const p = createPlayer({ manualFetch: /subtitle=/, storage }); await p.answerProbe(probe || SUBS2); await p.tick(10); await p.playing(120);
  return p;
}
async function choose(p, v) { const sub = p.select('subtitle'); sub.value = String(v); sub.dispatch('change'); await p.flush(); }

test('subtitles: the loading message is shown as soon as the file is asked for', async () => {
  const p = await subsSetup(); await choose(p, 0);
  assert.match(hintOf(p), /Chargement des sous-titres/);
});

test('subtitles: Retry-After is respected', async () => {
  const p = await subsSetup(); await choose(p, 0);
  subReqs(p, 0)[0].resolve('', 503, { 'retry-after': '10' }); await p.flush();
  await p.tick(9000); assert.equal(subReqs(p, 0).length, 1, 'not before Retry-After');
  await p.tick(1500); assert.equal(subReqs(p, 0).length, 2);
});

test('subtitles: the wait is a time budget (40 min), not a few tries; a long wait says the file is big', async () => {
  const p = await subsSetup(); await choose(p, 0);
  let n = 0, last = '';
  for (; n < 200; n++) {
    const r = subReqs(p, 0); if (r.length <= n) break;
    r[n].resolve('', 503, { 'retry-after': '30' }); await p.flush(); last = hintOf(p);
    if (n === 3) assert.match(hintOf(p), /Chargement des sous-titres/);
    if (n === 4) assert.match(hintOf(p), /gros fichier/, 'after ~30 s: says it is long');
    await p.tick(30100);
  }
  assert.ok(n >= 70 && n <= 90, 'about 40 minutes of waiting, got ' + n + ' requests');
  assert.equal(last, 'Sous-titres indisponibles');
});

test('subtitles: the wait spent on one track is not charged to the next one', async () => {
  const p = await subsSetup(); await choose(p, 0);
  for (let n = 0; n < 41; n++) { const r = subReqs(p, 0); if (r.length <= n) break; r[n].resolve('', 503, { 'retry-after': '60' }); await p.flush(); await p.tick(60100); }
  await choose(p, 1);
  subReqs(p, 1)[0].resolve('', 503, { 'retry-after': '4' }); await p.flush();
  assert.match(hintOf(p), /Chargement/, 'not given up');
  await p.tick(4100);
  assert.equal(subReqs(p, 1).length, 2, 'track 1 starts with a whole budget');
});

test('subtitles: switching the subtitles off removes the loading message', async () => {
  const p = await subsSetup(); await choose(p, 0);
  subReqs(p, 0)[0].resolve('', 503); await p.flush();
  assert.match(hintOf(p), /Chargement/);
  await choose(p, -1);
  assert.doesNotMatch(hintOf(p), /Chargement/);
});

test('subtitles: empty answers are retried 5 times at most, the count is not reset by each retry', async () => {
  const p = await subsSetup(); await choose(p, 0);
  let last = '';
  for (let i = 0; i < 20; i++) { const r = subReqs(p, 0); if (r.length <= i) break; r[i].resolve('', 200); await p.flush(); last = hintOf(p); await p.tick(5100); }
  assert.ok(subReqs(p, 0).length <= 5, 'requests: ' + subReqs(p, 0).length);
  assert.equal(last, 'Sous-titres indisponibles');
});

test('subtitles: a server error (extraction failed) says so instead of staying on "Chargement"', async () => {
  const p = await subsSetup(); await choose(p, 0);
  subReqs(p, 0)[0].resolve('', 500); await p.flush();
  assert.equal(hintOf(p), 'Sous-titres indisponibles');
});

test('subtitles: an unsupported track asks nothing and says it is not supported', async () => {
  const p = await subsSetup(); const before = p.fetches.length;
  await choose(p, 2); await p.tick(1000);
  assert.equal(p.fetches.filter((f) => /subtitle=/.test(f.url)).length, 0);
  assert.equal(hintOf(p), 'Sous-titres non pris en charge');
  assert.equal(p.fetches.length, before);
});

test('subtitles: pref_subs never picks an unsupported track', async () => {
  const probe = Object.assign({}, PROBE_H264, { subtitles: [
    { index: 0, type: 'unknown', label: 'FRE (non pris en charge)', lang: 'fr', codec: null },
    { index: 1, type: 'text', label: 'FR', lang: 'fr', codec: 'subrip' }] });
  const p = await subsSetup(probe, { pref_subs: 'fr' });
  assert.equal(subReqs(p, 0).length, 0);
  assert.equal(subReqs(p, 1).length, 1);
  assert.equal(String(p.select('subtitle').value), '1');
});

test('subtitles: the wait budget is real time (the server holds each request), not the sum of the Retry-After', async () => {
  const p = await subsSetup(); await choose(p, 0);
  let n = 0, last = '';
  for (; n < 1000; n++) {
    const r = subReqs(p, 0); if (r.length <= n) break;
    await p.tick(4000);                                   // the server waits 4 s before answering 503
    r[n].resolve('', 503, { 'retry-after': '4' }); await p.flush(); last = hintOf(p);
    await p.tick(4100);
  }
  assert.ok(n >= 270 && n <= 310, '40 minutes of clock = about 300 requests of 8 s, got ' + n);
  assert.equal(last, 'Sous-titres indisponibles');
});

test('subtitles: leaving the page stops the waiting (no request after __destroyPlayer)', async () => {
  const p = await subsSetup(); await choose(p, 0);
  subReqs(p, 0)[0].resolve('', 503, { 'retry-after': '4' }); await p.flush();
  p.win.__destroyPlayer();
  await p.tick(20000);
  assert.equal(subReqs(p, 0).length, 1);
});

test('subtitles: the waiting message does not hide another message', async () => {
  const p = await subsSetup(); await choose(p, 0);
  p.els['hint'].querySelector('.player-hint-text').textContent = 'Erreur de lecture définitive';
  subReqs(p, 0)[0].resolve('', 503, { 'retry-after': '4' }); await p.flush();
  assert.equal(hintOf(p), 'Erreur de lecture définitive');
});

test('next-episode preload asks for the probe without the subtitle pre-cache', async () => {
  const src = require('node:fs').readFileSync(require('node:path').join(__dirname, '..', '..', 'player.js'), 'utf8');
  assert.match(src, /'probe=1&noprecache=1'|probe=1\&noprecache=1/);
});

// A repaired H.264 (undeclared reordering) is announced with a four frames delay (0.167 s at 24 i/s) and the extra fields
// reorder/dtsShift/tb: the player takes the delay as it takes any other, offset = prev - delay, nothing else changes.
test('a 0.167 s delay (repaired reordering) sets the offset and keeps the displayed position right while waiting', async () => {
  const p = await started();
  await p.playing(120);
  await jumpTo(p, 0.5);                                                    // 60 s
  await answerKeyframe(p, { ok: true, prev: 60, next: 70, delay: 0.167, offsetPrev: 60 - 0.167, offsetNext: 70 - 0.167, ss: 60.136, reorder: 'fix', dtsShift: 458, tb: '1/1000' });
  assert.match(lastSrc(p), /stream=remux.*start=60\.000/);
  assert.ok(Math.abs(p.state().offset - (60 - 0.167)) < 1e-6, 'offset = keyframe - delay');
  await p.playing(120);
  assert.ok(Math.abs(p.state().realTime - (p.state().offset + p.video.currentTime)) < 1e-6, 'position = offset + media time');
});

// ---- click on Télécharger
const stopReqs = (p) => p.fetches.filter((f) => /precache_stop=1/.test(f.url));
async function clickDownload(p) { p.els['dl-btn'].dispatch('click'); await p.flush(); }
const BROWSER = { asyncEvents: true };

test('Télécharger stops the stream and the subtitle extraction; play starts again at the same position', async () => {
  const p = await started(BROWSER);
  p.els['play-btn'].setAttribute = function (k, v) { if (k === 'aria-pressed') this.aria = v; };
  await p.playing(120);
  p.video.currentTime = 40; const at = p.state().realTime;
  await clickDownload(p);
  assert.equal(lastSrc(p), '', 'the stream is dropped');
  assert.equal(p.video.paused, true);
  assert.equal(p.els['play-btn'].aria, 'false', 'the button offers to play');
  assert.equal(stopReqs(p).length, 1);
  assert.ok(Math.abs(p.state().realTime - at) < 0.01, 'the position is kept');
  const n = p.streamSrcs().length;
  await p.tick(130000);
  assert.equal(p.streamSrcs().length, n, 'nothing starts by itself');
  p.video.play(); await p.flush();
  assert.equal(p.keyframeReqs().length, 1);
  await answerKeyframe(p, PICK(38, 48));
  assert.match(lastSrc(p), /stream=remux.*start=38\.000/);
  assert.equal(p.video.paused, false, 'one press on play is enough');
});

test('Télécharger before the probe answers: the stream never starts, play still works', async () => {
  const p = createPlayer(BROWSER);
  await clickDownload(p);
  await p.answerProbe(PROBE_H264); await p.tick(5000);
  assert.equal(p.streamSrcs().length, 0);
  p.video.play(); await p.flush();
  assert.match(lastSrc(p), /stream=remux/);
});

test('Télécharger while the resume banner waits: its 8 s timer starts nothing and play resumes there', async () => {
  const p = createPlayer({ asyncEvents: true, storage: { 'player_seek_/dl/tp=film.mkv&': '60' } });
  await p.answerProbe(PROBE_H264); await p.tick(10);
  await clickDownload(p);
  await p.tick(9000);
  assert.equal(p.streamSrcs().length, 0);
  p.video.play(); await p.flush();
  assert.match(p.keyframeReqs()[0].url, /keyframe=60\.000/);
});

test('Télécharger while a keyframe is asked: the late answer starts nothing', async () => {
  const p = await started(BROWSER);
  await p.playing(120);
  await jumpTo(p, 0.5);
  const n = p.streamSrcs().length;
  await clickDownload(p);
  await answerKeyframe(p, PICK(58, 68)); await p.tick(5000);
  assert.equal(p.streamSrcs().length, n);
  assert.equal(Math.round(p.state().realTime), 60, 'the asked position is kept');
});

test('Télécharger while a subtitle is awaited: no more request, asked again on play', async () => {
  const p = createPlayer({ asyncEvents: true, manualFetch: /subtitle=/, storage: { 'player_cfg_/dl/tp=film.mkv&': JSON.stringify({ mode: 'remux', sub: 0, burnSub: -1 }) } });
  await p.answerProbe(Object.assign({}, PROBE_H264, { subtitles: [{ index: 0, type: 'text', codec: 'subrip', label: 'FR' }] })); await p.tick(10);
  const subs = () => p.fetches.filter((f) => /subtitle=/.test(f.url));
  if (subs().length === 0) { const s = p.select('subtitle'); s.value = '0'; s.dispatch('change'); await p.flush(); }
  assert.equal(subs().length, 1);
  await clickDownload(p);
  subs()[0].resolve('', 503, { 'retry-after': '4' }); await p.flush(); await p.tick(10000);
  assert.equal(subs().length, 1);
  p.video.play(); await p.flush();
  assert.equal(subs().length, 2);
});

test('a jump made while stopped by Télécharger is where play starts, native or remux', async () => {
  for (const native of [false, true]) {
    const p = createPlayer({ asyncEvents: true, canPlay: native });
    await p.answerProbe(PROBE_H264); await p.tick(10);
    await p.playing(120);
    p.video.currentTime = 40;
    await clickDownload(p);
    await jumpTo(p, 0.75);
    assert.equal(Math.round(p.state().realTime), 90);
    assert.equal(p.els['time-current'].textContent, '1:30', 'the bar shows it');
    const n = p.streamSrcs().length;
    p.video.play(); await p.flush();
    if (native) { assert.equal(p.streamSrcs().length, n + 1); p.video.dispatch('loadedmetadata'); assert.equal(p.video.currentTime, 90); }
    else assert.match(p.keyframeReqs().pop().url, /keyframe=90\.000/);
  }
});

test('Télécharger at the end of an episode cancels the countdown to the next one', async () => {
  const p = await started({ asyncEvents: true, config: { episodeNav: { prev: null, next: { name: 'E02', url: '/dl/t?p=e2.mkv&play=1' } } } });
  await p.playing(120);
  let left = 0; p.ctx.location = { search: '', set href(v) { left++; }, assign() { left++; } }; p.win.location = p.ctx.location;
  p.video.currentTime = 120; p.video.ended = true; p.video.dispatch('ended'); await p.flush();
  let gone = false; p.created.find((e) => e.className === 'autonext-overlay').remove = () => { gone = true; };
  await clickDownload(p);
  await p.tick(10000);
  assert.equal(left, 0);
  assert.equal(gone, true, 'its panel is removed');
  assert.equal(p.state().realTime, 0, 'play starts the episode again');
});
