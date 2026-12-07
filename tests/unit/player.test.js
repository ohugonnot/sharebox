'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');

const PlayerSeek = require(path.join(__dirname, '..', '..', 'player.js'));

// Manual clock: a timer fires only when advance() reaches its due time.
function fakeClock() {
  let now = 0, nextId = 1;
  const timers = new Map();
  return {
    setTimer: (fn, ms) => { const id = nextId++; timers.set(id, { fn, at: now + ms }); return id; },
    clearTimer: (id) => { timers.delete(id); },
    advance(ms) {
      const end = now + ms;
      for (;;) {
        let best = null;
        for (const [id, t] of timers) if (t.at <= end && (best === null || t.at < timers.get(best).at)) best = id;
        if (best === null) break;
        const t = timers.get(best); timers.delete(best); now = t.at; t.fn();
      }
      now = end;
    },
    count: () => timers.size,
  };
}
function setup() {
  const clock = fakeClock();
  const commits = [];
  const co = PlayerSeek.createCoalescer({ commit: (t) => commits.push(t), setTimer: clock.setTimer, clearTimer: clock.clearTimer });
  return { clock, commits, co };
}

test('module import touches no window/document', () => {
  assert.equal(typeof window, 'undefined');
  assert.equal(typeof document, 'undefined');
  assert.equal(typeof PlayerSeek.createCoalescer, 'function');
});

test('6 requests in a burst give 1 commit on the last target', () => {
  const { clock, commits, co } = setup();
  for (let i = 1; i <= 6; i++) { co.request(i * 10, 600); clock.advance(400); }
  assert.deepEqual(commits, []);
  clock.advance(200);
  assert.deepEqual(commits, [60]);
  assert.equal(co.pending(), null);
  assert.equal(clock.count(), 0);
});

test('requests further apart than the delay each commit', () => {
  const { clock, commits, co } = setup();
  co.request(10, 600); clock.advance(700);
  co.request(20, 600); clock.advance(700);
  assert.deepEqual(commits, [10, 20]);
});

test('pending() returns the waiting target until the commit', () => {
  const { clock, co } = setup();
  assert.equal(co.pending(), null);
  co.request(0, 300);
  assert.equal(co.pending(), 0);
  clock.advance(300);
  assert.equal(co.pending(), null);
});

test('hold blocks the commit, release arms it', () => {
  const { clock, commits, co } = setup();
  co.hold();
  co.request(42, 600);
  clock.advance(5000);
  assert.deepEqual(commits, []);
  assert.equal(co.pending(), 42);
  co.release();
  clock.advance(599);
  assert.deepEqual(commits, []);
  clock.advance(1);
  assert.deepEqual(commits, [42]);
});

test('hold cancels a timer that was already armed', () => {
  const { clock, commits, co } = setup();
  co.request(7, 600);
  clock.advance(300);
  co.hold();
  clock.advance(1000);
  assert.deepEqual(commits, []);
  co.release();
  clock.advance(600);
  assert.deepEqual(commits, [7]);
});

test('release without a waiting target arms nothing', () => {
  const { clock, commits, co } = setup();
  co.hold();
  co.release();
  assert.equal(clock.count(), 0);
  clock.advance(5000);
  assert.deepEqual(commits, []);
});

test('cancel drops timer and target, no commit', () => {
  const { clock, commits, co } = setup();
  co.request(10, 600);
  co.cancel();
  assert.equal(co.pending(), null);
  assert.equal(clock.count(), 0);
  clock.advance(5000);
  assert.deepEqual(commits, []);
});

test('cancel does not lift a hold', () => {
  const { clock, commits, co } = setup();
  co.hold();
  co.request(10, 600);
  co.cancel();
  co.request(20, 600);
  clock.advance(5000);
  assert.deepEqual(commits, []);
  co.release();
  clock.advance(600);
  assert.deepEqual(commits, [20]);
});

test('cancel on an idle coalescer is a no-op', () => {
  const { commits, co } = setup();
  co.cancel();
  assert.equal(co.pending(), null);
  assert.deepEqual(commits, []);
});

test('non-numeric targets are ignored', () => {
  const { clock, commits, co } = setup();
  co.request(NaN, 600);
  co.request(undefined, 600);
  co.request('12', 600);
  assert.equal(co.pending(), null);
  assert.equal(clock.count(), 0);
  clock.advance(5000);
  assert.deepEqual(commits, []);
});

test('a target of 0 is a valid target', () => {
  const { clock, commits, co } = setup();
  co.request(0, 100);
  clock.advance(100);
  assert.deepEqual(commits, [0]);
});

test('commit may re-request without losing the new target', () => {
  const clock = fakeClock();
  const commits = [];
  let co;
  co = PlayerSeek.createCoalescer({
    commit: (t) => { commits.push(t); if (t === 1) co.request(2, 100); },
    setTimer: clock.setTimer, clearTimer: clock.clearTimer,
  });
  co.request(1, 100);
  clock.advance(100);
  clock.advance(100);
  assert.deepEqual(commits, [1, 2]);
});

test('clampTarget bounds to [0, duration - margin]', () => {
  assert.equal(PlayerSeek.clampTarget(-5, 100, 2), 0);
  assert.equal(PlayerSeek.clampTarget(50, 100, 2), 50);
  assert.equal(PlayerSeek.clampTarget(100, 100, 2), 98);
  assert.equal(PlayerSeek.clampTarget(500, 100, 2), 98);
});

test('clampTarget on a clip shorter than the margin or unknown duration gives 0', () => {
  assert.equal(PlayerSeek.clampTarget(1, 1, 2), 0);
  assert.equal(PlayerSeek.clampTarget(30, 0, 2), 0);
});

test('relativeTarget starts from the playhead when nothing is pending', () => {
  assert.equal(PlayerSeek.relativeTarget(null, 30, 10, 600, 2), 40);
  assert.equal(PlayerSeek.relativeTarget(null, 30, -10, 600, 2), 20);
});

test('relativeTarget never goes backwards on a forward jump near the end', () => {
  assert.equal(PlayerSeek.relativeTarget(null, 599.5, 10, 600, 2), 599.5);
  assert.equal(PlayerSeek.relativeTarget(null, 599.5, 10, 600, 0), 600);
  assert.equal(PlayerSeek.relativeTarget(null, 1.0, 10, 1.5, 2), 1.0);
  assert.equal(PlayerSeek.relativeTarget(null, 599.5, -10, 600, 2), 589.5);
});

test('relativeTarget starts from the pending target, even 0', () => {
  assert.equal(PlayerSeek.relativeTarget(100, 30, 10, 600, 2), 110);
  assert.equal(PlayerSeek.relativeTarget(0, 30, 10, 600, 2), 10);
});

test('6 chained +10 give +60, bounded by duration - margin', () => {
  let pending = null;
  for (let i = 0; i < 6; i++) pending = PlayerSeek.relativeTarget(pending, 100, 10, 1000, 2);
  assert.equal(pending, 160);
  pending = null;
  for (let i = 0; i < 6; i++) pending = PlayerSeek.relativeTarget(pending, 100, 10, 130, 2);
  assert.equal(pending, 128);
});

test('6 chained -10 are bounded at 0', () => {
  let pending = null;
  for (let i = 0; i < 6; i++) pending = PlayerSeek.relativeTarget(pending, 25, -10, 1000, 2);
  assert.equal(pending, 0);
});

test('coalescer + relativeTarget: 6 key presses 400 ms apart commit once at +60', () => {
  const { clock, commits, co } = setup();
  for (let i = 0; i < 6; i++) {
    co.request(PlayerSeek.relativeTarget(co.pending(), 100, 10, 1000, 2), 800);
    clock.advance(400);
  }
  clock.advance(400);
  assert.deepEqual(commits, [160]);
});

// ── Remux start (video copy begins on a keyframe the server announces) ──────────────────────────────

test('resolveRemux: off never, optin only on sb_remux=1, on unless sb_remux=0', () => {
  const r = PlayerSeek.resolveRemux;
  for (const f of [null, '1', '0', 'x']) assert.equal(r('off', f), false);
  assert.deepEqual([null, '1', '0'].map((f) => r('optin', f)), [false, true, false]);
  assert.deepEqual([null, '1', '0', 'x'].map((f) => r('on', f)), [true, true, false, true]);
  assert.equal(r(undefined, '1'), false);
  assert.equal(r('garbage', '1'), false);
});

const KF = { prev: 20.005, next: 30.005, offsetPrev: 19.925, offsetNext: 29.925 };

test('pickKeyframe: slider and resume take the previous keyframe', () => {
  assert.deepEqual(PlayerSeek.pickKeyframe(KF, undefined), { start: 20.005, offset: 19.925, which: 'prev' });
});

test('pickKeyframe: a +10 inside a GOP longer than 10 s still moves forward (next keyframe)', () => {
  // playing at 19.8, +10 asks 29.8: prev is 20.005 which is NOT past 19.8 + 0.5 -> next
  assert.deepEqual(PlayerSeek.pickKeyframe(KF, 19.8), { start: 30.005, offset: 29.925, which: 'next' });
  // already well past the previous keyframe: going back to it would still be a forward jump? no, prev > from + 0.5
  assert.equal(PlayerSeek.pickKeyframe(KF, 12).which, 'prev');
  assert.equal(PlayerSeek.pickKeyframe(KF, 19.5).which, 'prev', 'prev is 0.505 s ahead of the position: a forward jump');
  assert.equal(PlayerSeek.pickKeyframe(KF, 20.4).which, 'next');
});

test('pickKeyframe: no next keyframe (end of file) stays on prev; unknown answer is null', () => {
  assert.equal(PlayerSeek.pickKeyframe({ prev: 50, next: null, offsetPrev: 49.9, offsetNext: null }, 49.9).which, 'prev');
  assert.equal(PlayerSeek.pickKeyframe(null, 1), null);
  assert.equal(PlayerSeek.pickKeyframe({ ok: false }, 1), null);
});

const H264 = { videoCodec: 'h264', pixFmt: 'yuv420p', profile: 'High', videoDelay: 0.08, bitrate: 5000, colorTransfer: 'bt709' };
const opts = { maxKbps: 12000, burnSub: -1, filter: 'none' };

test('remuxEligible: H.264 8-bit 4:2:0 under the ceiling, nothing burnt in', () => {
  assert.equal(PlayerSeek.remuxEligible(H264, opts), true);
  assert.equal(PlayerSeek.remuxEligible(Object.assign({}, H264, { pixFmt: 'yuvj420p' }), opts), true);
});

test('remuxEligible: Hi10P, 4:2:2, 4:4:4, other codecs and HDR transcode', () => {
  const no = (patch) => PlayerSeek.remuxEligible(Object.assign({}, H264, patch), opts);
  assert.equal(no({ pixFmt: 'yuv420p10le', profile: 'High 10' }), false);
  assert.equal(no({ pixFmt: 'yuv422p', profile: 'High 4:2:2' }), false);
  assert.equal(no({ pixFmt: 'yuv444p', profile: 'High 4:4:4 Predictive' }), false);
  assert.equal(no({ profile: 'High 10' }), false);
  assert.equal(no({ videoCodec: 'hevc' }), false);
  assert.equal(no({ videoCodec: 'mpeg4' }), false);
  assert.equal(no({ colorTransfer: 'smpte2084' }), false);
  assert.equal(no({ pixFmt: undefined }), false, 'old probe cache without pixFmt');
});

test('remuxEligible: unknown delay, bitrate over the ceiling or missing, burnt-in subtitle, filter -> transcode', () => {
  const no = (patch, o) => PlayerSeek.remuxEligible(Object.assign({}, H264, patch), Object.assign({}, opts, o));
  assert.equal(no({ videoDelay: null }), false);
  assert.equal(no({ videoDelay: undefined }), false);
  assert.equal(no({ bitrate: 12001 }), false);
  assert.equal(no({ bitrate: undefined }), false);
  assert.equal(no({ bitrate: 20000 }, { maxKbps: 0 }), true, 'ceiling 0 = none');
  assert.equal(no({}, { burnSub: 0 }), false);
  assert.equal(no({}, { filter: 'anime' }), false);
  assert.equal(PlayerSeek.remuxEligible(null, opts), false);
});

test('remuxEligible: a video starting well after the sound would come out late (re-based on its own dts): transcode', () => {
  const d = (vs, as) => Object.assign({}, H264, { videoStart: vs, audio: [{ index: 0, start: as }] });
  assert.equal(PlayerSeek.remuxEligible(d(0.2, -0.005), opts), false, 'video 205 ms after the sound: measured 125 ms of desync');
  assert.equal(PlayerSeek.remuxEligible(d(0.007, -0.007), opts), true, 'House: 14 ms is fine');
  assert.equal(PlayerSeek.remuxEligible(d(0, 0.295), opts), true, 'sound later than the picture is kept as is');
  assert.equal(PlayerSeek.remuxEligible(d(0, 0), Object.assign({}, opts, { audioIdx: 3 })), true, 'unknown track: no verdict from this rule');
  assert.equal(PlayerSeek.remuxEligible(Object.assign({}, H264, { audio: [{ index: 0, start: null }], videoStart: null }), opts), true);
});

test('remuxShouldFallback: three stalls within 60 s', () => {
  const f = PlayerSeek.remuxShouldFallback;
  assert.equal(f([], 100000), false);
  assert.equal(f([90000, 95000], 100000), false);
  assert.equal(f([60000, 90000, 95000], 100000), true, 'the oldest is 40 s old: counted');
  assert.equal(f([30000, 90000, 95000], 100000), false, '70 s old does not count');
  assert.equal(f([50000, 90000, 95000], 100000), true);
  assert.equal(f([30000, 39000, 90000, 95000], 100000), false, 'only two within the last 60 s');
});
