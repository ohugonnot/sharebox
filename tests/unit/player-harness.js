'use strict';
// Loads the real player.js in a node:vm context with a fake <video>, a fake DOM, a fake clock and a scripted fetch.
// Behaviour tests drive it like the browser would: answer fetches, fire media events, advance time.
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');

const SRC = fs.readFileSync(process.env.PLAYER_JS || path.join(__dirname, '..', '..', 'player.js'), 'utf8');

function makeListeners(obj) {
  const L = {};
  obj.addEventListener = (t, fn) => { (L[t] = L[t] || []).push(fn); };
  obj.removeEventListener = (t, fn) => { L[t] = (L[t] || []).filter((f) => f !== fn); };
  obj.dispatch = (t, ev) => { for (const f of (L[t] || []).slice()) f(ev || { type: t, preventDefault() {}, target: obj }); };
  return L;
}

function fakeEl(name) {
  const el = {
    _name: name, style: { setProperty() {}, removeProperty() {} }, dataset: {}, children: [], childNodes: [], textContent: '', innerHTML: '', className: '', value: '',
    offsetHeight: 0, offsetWidth: 0, parentNode: null, hidden: false, title: '', href: '', disabled: false,
    classList: { add() {}, remove() {}, toggle() {}, contains: () => false },
    appendChild(c) { this.children.push(c); if (c && typeof c === 'object') c.parentNode = this; return c; },
    insertBefore(c) { return this.appendChild(c); },
    remove() {}, setAttribute() {}, getAttribute: () => null, removeAttribute() {}, focus() {}, blur() {}, click() {},
    querySelector(sel) { this._q = this._q || {}; return this._q[sel] || (this._q[sel] = fakeEl(sel)); }, querySelectorAll: () => [], closest: () => null, contains: () => false,
    getBoundingClientRect: () => ({ left: 0, top: 0, right: 100, bottom: 10, width: 100, height: 10 }),
    cloneNode() { return fakeEl(name); }, append() {}, prepend() {}, replaceChildren() {},
  };
  makeListeners(el);
  el.dispatchEvent = (ev) => { el.dispatch(ev.type, ev); return true; };
  return el;
}

function createPlayer(opts = {}) {
  // ---- fake clock
  let now = 1000000; let nextId = 1; const timers = new Map();
  const clock = {
    now: () => now,
    setTimeout: (fn, ms) => { const id = nextId++; timers.set(id, { fn, at: now + (ms || 0), every: 0 }); return id; },
    setInterval: (fn, ms) => { const id = nextId++; timers.set(id, { fn, at: now + ms, every: ms }); return id; },
    clear: (id) => { timers.delete(id); },
    advance(ms) {
      const end = now + ms;
      for (;;) {
        let best = null;
        for (const [id, t] of timers) if (t.at <= end && (best === null || t.at < timers.get(best).at)) best = id;
        if (best === null) break;
        const t = timers.get(best); now = t.at;
        if (t.every) t.at += t.every; else timers.delete(best);
        t.fn();
      }
      now = end;
    },
  };
  // ---- storage
  const store = Object.assign({}, opts.storage || {});
  const localStorage = { getItem: (k) => (k in store ? store[k] : null), setItem: (k, v) => { store[k] = String(v); }, removeItem: (k) => { delete store[k]; } };
  // ---- video element
  const video = fakeEl('player');
  Object.assign(video, { paused: true, currentTime: 0, readyState: 0, duration: NaN, videoWidth: 0, videoHeight: 0, error: null, src: '', playbackRate: 1, volume: 1, muted: false, buffered: { length: 0 }, textTracks: [], seekable: { length: 0 } });
  video.srcs = [];
  video.load = function () { this.srcs.push(this.src); this.readyState = 0; this.currentTime = 0; };
  video.playCalls = 0;
  video.play = function () { this.playCalls++; if (this.paused) { this.paused = false; this.dispatch('play'); } return Promise.resolve(); };
  video.pause = function () { if (!this.paused) { this.paused = true; this.dispatch('pause'); } };
  // Like a browser: play/pause events are queued tasks, and load() drops those still waiting. removeAttribute('src') works.
  if (opts.asyncEvents) {
    let queue = [];
    const fire = (type) => { const t = { type }; queue.push(t); setImmediate(() => { const i = queue.indexOf(t); if (i >= 0) { queue.splice(i, 1); video.dispatch(type); } }); };
    video.play = function () { this.playCalls++; if (this.paused) { this.paused = false; fire('play'); } return Promise.resolve(); };
    video.pause = function () { if (!this.paused) { this.paused = true; fire('pause'); } };
    video.load = function () { queue = []; this.srcs.push(this.src); this.readyState = 0; this.currentTime = 0; this.paused = true; };
    video.removeAttribute = function (a) { if (a === 'src') this.src = ''; };
  }
  video.requestVideoFrameCallback = () => 0;
  // ---- fetch (scripted)
  const fetches = [];
  function fetchImpl(url, init) {
    const u = String(url);
    const rec = { url: u, init };
    fetches.push(rec);
    return new Promise((resolve, reject) => {
      rec.resolve = (body, status = 200, headers = {}) => resolve({ ok: status >= 200 && status < 300, status, headers: { get: (k) => (String(k).toLowerCase() in headers ? headers[String(k).toLowerCase()] : null) }, json: async () => body, text: async () => (typeof body === 'string' ? body : JSON.stringify(body)) });
      rec.reject = (e) => reject(e || new Error('network'));
      if (init && init.signal) init.signal.addEventListener('abort', () => reject(Object.assign(new Error('aborted'), { name: 'AbortError' })));
      // Auto answers (everything but the player's own keyframe / probe requests)
      if (!/keyframe=|probe=1/.test(u) && !(opts.manualFetch && opts.manualFetch.test(u))) rec.resolve('', 200);
    });
  }
  const created = [];
  const els = { player: video };
  const document = Object.assign(fakeEl('document'), {
    hidden: false, title: 'film', body: fakeEl('body'), head: fakeEl('head'), documentElement: fakeEl('html'), fullscreenElement: null,
    getElementById: (id) => els[id] || (els[id] = fakeEl(id)),
    createElement: (tag) => { const e = fakeEl(tag); e.tagName = tag.toUpperCase(); created.push(e); if (tag === 'video') { e.canPlayType = () => (opts.canPlay ? 'maybe' : ''); } return e; },
    createElementNS: () => fakeEl('ns'), createTextNode: (t) => ({ textContent: t }),
  });
  video.parentNode = fakeEl('card'); video.closest = () => video.parentNode;
  video.canPlayType = () => '';
  const win = {};
  const ctx = {
    document, localStorage, window: win, navigator: { userAgent: 'Mozilla/5.0 Chrome/120', platform: 'Linux', maxTouchPoints: 0 },
    location: { search: '' }, fetch: fetchImpl,
    Event: class { constructor(type) { this.type = type; } }, AbortController, Promise, JSON, Math, Date: Object.assign(function () { return new global.Date(now); }, { now: () => now }), parseInt, parseFloat, isFinite, isNaN, Object, Array, String, Number, Error, RegExp,
    setTimeout: clock.setTimeout, clearTimeout: clock.clear, setInterval: clock.setInterval, clearInterval: clock.clear,
    requestAnimationFrame: (fn) => clock.setTimeout(fn, 16), cancelAnimationFrame: clock.clear,
    console: { log() {}, warn() {}, error() {} }, performance: { now: () => now },
    PLAYER_CONFIG: Object.assign({ isVideo: true, baseUrl: '/dl/t', pp: 'p=film.mkv&', episodeNav: { prev: null, next: null }, remuxMode: 'on', remuxMaxKbps: 12000, dlUrl: '/dl', sourceHeight: 1080, uhdMinHeight: 2160, watchCsrf: null, watchPath: null }, opts.config || {}),
    Subs: undefined, MSStream: undefined, ResizeObserver: undefined, Element: function () {}, HTMLElement: function () {},
  };
  Object.assign(win, ctx, { chrome: {}, addEventListener() {}, removeEventListener() {}, innerWidth: 1280, innerHeight: 800 });
  ctx.window = win; ctx.self = win; ctx.globalThis = win;
  ctx.addEventListener = () => {}; ctx.removeEventListener = () => {};
  vm.createContext(ctx);
  vm.runInContext(SRC, ctx, { filename: 'player.js' });
  // ---- helpers for the tests
  const flush = async () => { for (let i = 0; i < 8; i++) await new Promise((r) => setImmediate(r)); };
  const api = {
    clock, video, fetches, created, store, els, win, ctx, flush,
    state: () => win.__sbPlayer.state(),
    keyframeReqs: () => fetches.filter((f) => /keyframe=/.test(f.url)),
    streamSrcs: () => video.srcs.filter((s) => /stream=/.test(s)),
    // answer the probe request
    async answerProbe(d) { const p = fetches.find((f) => /probe=1/.test(f.url)); p.resolve(d); await flush(); },
    // the stream plays: what the browser does after a good response
    async playing(duration = 120) {
      video.paused = false; video.readyState = 4; video.videoWidth = 320; video.videoHeight = 180; video.duration = duration;
      video.dispatch('loadedmetadata'); video.dispatch('playing'); await flush();
    },
    select: (track) => created.find((e) => e.dataset && e.dataset.track === track),
    // click on the seek bar at a fraction of the duration (the bar is 100 px wide in the fake DOM)
    async clickBar(frac) {
      els['seek-bar'].dispatch('mousedown', { button: 0, clientX: frac * 100, preventDefault() {} });
      document.dispatch('mouseup'); await flush();
    },
    async key(k) { document.dispatch('keydown', { key: k, preventDefault() {}, target: { tagName: 'BODY' } }); await flush(); },
    async tick(ms) { clock.advance(ms); await flush(); },
  };
  return api;
}

// A probe answer that makes the remux possible
const PROBE_H264 = { videoCodec: 'h264', pixFmt: 'yuv420p', profile: 'High', videoDelay: 0.08, videoOffset0: -0.075, videoStart: -0.005, isMKV: true, isMP4: false, duration: 120, bitrate: 4000, videoHeight: 720,
  audio: [{ index: 0, codec: 'ac3', start: -0.005, label: 'FR' }], subtitles: [], colorTransfer: '' };

module.exports = { createPlayer, PROBE_H264 };
