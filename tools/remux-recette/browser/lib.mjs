// Browser-side probes shared by the level-B scripts. Injected into a same-origin page (the audio tap needs CORS-clean media).
// Frame probe: requestVideoFrameCallback -> mediaTime, display time, 16-bit barcode (top row, 20 px boxes of a 320x180 frame),
// luma of the flash band. Sound probe: AudioWorklet energy per 128-sample block mapped on performance.now().
export const PROBE_JS = `
window.__probe = (function () {
  const out = { frames: [], blocks: [], tsMap: null };
  const v = document.getElementById('player') || document.querySelector('video');
  const cv = document.createElement('canvas'); cv.width = 320; cv.height = 180;
  const cx = cv.getContext('2d', { willReadFrequently: true });
  function onFrame(now, md) {
    try {
      cx.drawImage(v, 0, 0, 320, 180);
      const top = cx.getImageData(0, 0, 320, 20).data;
      let n = 0;
      for (let k = 0; k < 16; k++) { const i = ((10) * 320 + k * 20 + 10) * 4; const lum = (top[i] + top[i + 1] + top[i + 2]) / 3; if (lum > 128) n |= (1 << k); }
      const fl = cx.getImageData(10, 100, 4, 4).data; let lum = 0; for (let i = 0; i < fl.length; i += 4) lum += fl[i]; lum /= (fl.length / 4);
      out.frames.push({ mt: md.mediaTime, disp: md.expectedDisplayTime, now, ct: v.currentTime, n, flash: lum, rt: window.__sbPlayer ? window.__sbPlayer.state().realTime : null, off: window.__sbPlayer ? window.__sbPlayer.state().offset : null });
    } catch (e) { out.err = String(e); }
    v.requestVideoFrameCallback(onFrame);
  }
  v.requestVideoFrameCallback(onFrame);
  out.startAudio = async function () {
    const ac = new (window.AudioContext || window.webkitAudioContext)({ sampleRate: 48000 });
    const code = 'class T extends AudioWorkletProcessor{process(i){const c=i[0][0];if(c){let s=0;for(let k=0;k<c.length;k++)s+=c[k]*c[k];this.port.postMessage([currentTime,Math.sqrt(s/c.length)]);}return true;}}registerProcessor("tap",T);';
    await ac.audioWorklet.addModule(URL.createObjectURL(new Blob([code], { type: 'application/javascript' })));
    const src = ac.createMediaElementSource(v); const node = new AudioWorkletNode(ac, 'tap');
    src.connect(node); node.connect(ac.destination);
    node.port.onmessage = (e) => { out.blocks.push(e.data); if (out.blocks.length % 200 === 0 || !out.tsMap) { const ts = ac.getOutputTimestamp(); if (ts.performanceTime) out.tsMap = { ctx: ts.contextTime, perf: ts.performanceTime }; } };
    out.ac = ac; await ac.resume();
  };
  return out;
})();`;

// Beep onsets (rms rising above a threshold after >=0.5 s of quiet) in performance.now() ms, and flash onsets likewise.
export function analyse(res, opts = {}) {
  const map = res.tsMap; const off = map ? map.perf - map.ctx * 1000 : 0;
  const beeps = []; let quiet = true, last = -1e9;
  for (const [t, rms] of res.blocks) {
    const ms = t * 1000 + off;
    if (rms > (opts.thr ?? 0.12) && ms - last > 500) { beeps.push(ms); }
    if (rms > (opts.thr ?? 0.12)) last = ms;
  }
  const flashes = []; let lastF = -1e9;
  for (const f of res.frames) { if (f.flash > 128 && f.disp - lastF > 500) flashes.push(f.disp); if (f.flash > 128) lastF = f.disp; }
  return { beeps, flashes, off };
}

export function pair(beeps, flashes) {
  const lags = [];
  for (const b of beeps) { let best = null; for (const f of flashes) if (best === null || Math.abs(f - b) < Math.abs(best - b)) best = f; if (best !== null && Math.abs(best - b) < 600) lags.push(b - best); }
  lags.sort((a, b) => a - b);
  return { n: lags.length, median: lags.length ? lags[Math.floor(lags.length / 2)] : null, min: lags[0], max: lags[lags.length - 1] };
}
