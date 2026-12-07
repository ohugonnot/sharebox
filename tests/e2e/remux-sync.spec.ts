/**
 * E2E: after a jump, the player's offset + the frame's mediaTime is the content time shown in the picture (< 45 ms), and
 * a +10 s key moves forward. Needs a barcode clip (tools/remux-recette/fixtures.py: every frame carries its number in a
 * 16-box barcode, top row of a 320x180 frame) served by the local recette server in remux mode:
 *   python3 tools/remux-recette/fixtures.py /var/tmp/sbr/syn g10_b
 *   SBR_REMUX_MODE=on tools/remux-recette/serve-local.sh . 18082 /var/tmp/sbr/work-e2e /var/tmp/sbr/syn &
 *   SBR_REMUX_URL=http://127.0.0.1:18082 SBR_REMUX_FILE=g10_b.mkv npx playwright test tests/e2e/remux-sync.spec.ts
 * Skipped without SBR_REMUX_URL. Chromium only (the page is read through requestVideoFrameCallback).
 * The full level-B scenarios (sound, subtitles, cascade, burst) live in tools/remux-recette/browser/levelb.mjs.
 */
import { test, expect, Page } from '@playwright/test';

const URL = process.env.SBR_REMUX_URL || '';
const FILE = process.env.SBR_REMUX_FILE || 'g10_b.mkv';
const FPS = parseFloat(process.env.SBR_REMUX_FPS || '25');
const START_TIME = parseFloat(process.env.SBR_REMUX_START || '-0.005'); // format start_time of the clip

test.skip(!URL, 'SBR_REMUX_URL not set (local recette server needed)');

const PROBE = `
window.__frames = [];
(function () {
  const v = document.getElementById('player');
  const cv = document.createElement('canvas'); cv.width = 320; cv.height = 180;
  const cx = cv.getContext('2d', { willReadFrequently: true });
  function cb(now, md) {
    cx.drawImage(v, 0, 0, 320, 180);
    const d = cx.getImageData(0, 0, 320, 20).data;
    let n = 0;
    for (let k = 0; k < 16; k++) { const i = (10 * 320 + k * 20 + 10) * 4; if ((d[i] + d[i + 1] + d[i + 2]) / 3 > 128) n |= (1 << k); }
    window.__frames.push({ mt: md.mediaTime, n, off: window.__sbPlayer.state().offset });
    v.requestVideoFrameCallback(cb);
  }
  v.requestVideoFrameCallback(cb);
})();`;

async function settle(page: Page, ms = 3000) {
  await page.waitForFunction(() => { const v = document.getElementById('player') as HTMLVideoElement; return !v.paused && v.readyState >= 3 && v.currentTime > 0.3; }, null, { timeout: 25000 });
  await page.evaluate(() => { (window as any).__frames.length = 0; });
  await page.waitForTimeout(ms);
}
/** Median of (offset + mediaTime) - content time of the barcode, in ms. */
async function imageError(page: Page): Promise<number> {
  const fr: { mt: number; n: number; off: number }[] = await page.evaluate(() => (window as any).__frames.slice(5));
  expect(fr.length).toBeGreaterThan(20);
  const e = fr.map((f) => ((f.off + f.mt) - (f.n / FPS - START_TIME)) * 1000).sort((a, b) => a - b);
  return e[e.length >> 1];
}

test('remux: offset + mediaTime matches the picture after 10 jumps, +10 s moves forward', async ({ page }) => {
  test.setTimeout(240000);
  await page.addInitScript(() => localStorage.setItem('sb_remux', '1'));
  const modes: string[] = [];
  page.on('request', (r) => { const m = /stream=(\w+)/.exec(r.url()); if (m) modes.push(m[1]); });
  await page.goto(`${URL}/dl/syn?p=${encodeURIComponent(FILE)}&play=1`);
  await page.waitForFunction(() => (window as any).__sbPlayer, null, { timeout: 15000 });
  await page.evaluate(PROBE);
  await page.evaluate(() => (document.getElementById('player') as HTMLVideoElement).play().catch(() => {}));
  await settle(page, 2500);
  expect(Math.abs(await imageError(page))).toBeLessThan(45);

  const bar = (await (await page.$('#seek-bar'))!.boundingBox())!;
  for (const f of [0.62, 0.15, 0.88, 0.4, 0.73, 0.05, 0.5]) {
    await page.mouse.click(bar.x + bar.width * f, bar.y + bar.height / 2);
    await page.waitForTimeout(1200);
    await settle(page);
    expect(Math.abs(await imageError(page)), `slider at ${f}`).toBeLessThan(45);
  }
  // three +10 in a row: the position moves forward every time (a 10 s jump inside a 10.4 s GOP must not go back)
  await page.mouse.click(bar.x + bar.width * 0.3, bar.y + bar.height / 2);
  await page.waitForTimeout(1500); await settle(page, 500);
  for (let i = 0; i < 3; i++) {
    const before = await page.evaluate(() => (window as any).__sbPlayer.state().realTime);
    await page.keyboard.press('ArrowRight');
    await page.waitForTimeout(1500); await settle(page);
    const st = await page.evaluate(() => (window as any).__sbPlayer.state());
    expect(st.realTime, `+10 #${i + 1}`).toBeGreaterThan(before + 5);
    expect(Math.abs(await imageError(page))).toBeLessThan(45);
  }
  expect(modes.filter((m) => m !== 'remux')).toEqual([]); // never fell back to transcode
});
