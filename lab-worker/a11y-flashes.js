// Flashes (2.3.1, 2.3.2): record a few seconds of the page through DevTools'
// screencast and compare the frames. Opt-in per site, and only on pages where
// something moved or there's video, because it's the slowest check.
//
// WCAG's rule of thumb: a flash is a pair of opposing changes in relative
// luminance of 10% or more, where the darker state is below 0.80, over an
// area of at least 25% of any 341 by 256 pixel rectangle (about 10 degrees
// of vision at a normal distance). More than three in any one second fails
// 2.3.1; 2.3.2 (AAA) has no size or brightness threshold, so any flashing
// found needs a check. Red flashes aren't measured separately.

import { inflateSync } from 'node:zlib';
import { installHelpers, place } from './a11y-checks.js';

export const RECORD_MS = 5000;
/** The frame width asked for: a quarter of the desktop viewport, so each frame pixel is 4 CSS pixels across. */
const FRAME_WIDTH = 342;
const WINDOW = { w: 341, h: 256 };
const AREA = 0.25;
const STEP = 0.1;
const DARK = 0.8;

/** A PNG (8-bit, not interlaced, as Chrome makes them) to raw pixels. */
export function decodePng(buf) {
  let p = 8;
  let w = 0;
  let h = 0;
  let depth = 0;
  let type = 0;
  let laced = 0;
  const idat = [];
  while (p < buf.length) {
    const len = buf.readUInt32BE(p);
    const kind = buf.toString('ascii', p + 4, p + 8);
    const data = buf.subarray(p + 8, p + 8 + len);
    if (kind === 'IHDR') {
      w = data.readUInt32BE(0);
      h = data.readUInt32BE(4);
      depth = data[8];
      type = data[9];
      laced = data[12];
    } else if (kind === 'IDAT') idat.push(data);
    else if (kind === 'IEND') break;
    p += 12 + len;
  }
  const bpp = { 0: 1, 2: 3, 4: 2, 6: 4 }[type];
  if (depth !== 8 || laced || !bpp) throw new Error('PNG not supported');
  const raw = inflateSync(Buffer.concat(idat));
  const stride = w * bpp;
  const out = Buffer.alloc(h * stride);
  for (let y = 0; y < h; y++) {
    const filter = raw[y * (stride + 1)];
    const line = raw.subarray(y * (stride + 1) + 1, (y + 1) * (stride + 1));
    const cur = out.subarray(y * stride, (y + 1) * stride);
    const prev = y ? out.subarray((y - 1) * stride, y * stride) : null;
    for (let x = 0; x < stride; x++) {
      const a = x >= bpp ? cur[x - bpp] : 0;
      const b = prev ? prev[x] : 0;
      const c = prev && x >= bpp ? prev[x - bpp] : 0;
      let v = line[x];
      if (filter === 1) v += a;
      else if (filter === 2) v += b;
      else if (filter === 3) v += (a + b) >> 1;
      else if (filter === 4) {
        const pp = a + b - c;
        const pa = Math.abs(pp - a);
        const pb = Math.abs(pp - b);
        const pc = Math.abs(pp - c);
        v += pa <= pb && pa <= pc ? a : pb <= pc ? b : c;
      }
      cur[x] = v & 255;
    }
  }
  return { width: w, height: h, channels: bpp, data: out };
}

const LINEAR = Array.from({ length: 256 }, (_, i) => { const v = i / 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; });

/** Relative luminance of every pixel. */
export function luminance({ width, height, channels, data }) {
  const out = new Float32Array(width * height);
  for (let i = 0; i < out.length; i++) {
    const o = i * channels;
    out[i] = channels < 3 ? LINEAR[data[o]] : 0.2126 * LINEAR[data[o]] + 0.7152 * LINEAR[data[o + 1]] + 0.0722 * LINEAR[data[o + 2]];
  }
  return out;
}

/**
 * Frames ({t in ms, lum, width, height}) → for each 341×256 rectangle (in CSS
 * pixels; `scale` CSS pixels per frame pixel), the most flashes in any one
 * second. Rectangles overlap by half, so a flash on a boundary is still seen.
 */
export function countFlashes(frames, scale) {
  if (frames.length < 3) return [];
  const { width, height } = frames[0];
  const ww = Math.max(1, Math.round(WINDOW.w / scale));
  const wh = Math.max(1, Math.round(WINDOW.h / scale));
  // Starts every half rectangle, and one flush with the far edge, so the whole frame is covered.
  const starts = (size, total) => {
    const out = [];
    for (let p = 0; p + size < total; p += Math.ceil(size / 2)) out.push(p);
    out.push(Math.max(0, total - size));
    return [...new Set(out)];
  };
  const windows = [];
  for (const y of starts(wh, height)) {
    for (const x of starts(ww, width)) windows.push({ x, y, w: Math.min(ww, width - x), h: Math.min(wh, height - y), changes: [] });
  }
  for (let f = 1; f < frames.length; f++) {
    const a = frames[f - 1].lum;
    const b = frames[f].lum;
    for (const win of windows) {
      let up = 0;
      let down = 0;
      for (let y = win.y; y < win.y + win.h; y++) {
        for (let x = win.x; x < win.x + win.w; x++) {
          const i = y * width + x;
          const d = b[i] - a[i];
          if (Math.abs(d) < STEP || Math.min(a[i], b[i]) >= DARK) continue;
          if (d > 0) up++;
          else down++;
        }
      }
      // The flashing area is measured against the whole rectangle, as WCAG does.
      const need = AREA * (WINDOW.w / scale) * (WINDOW.h / scale);
      const dir = up >= need ? 1 : down >= need ? -1 : 0;
      if (dir && win.changes.at(-1)?.dir !== dir) win.changes.push({ dir, t: frames[f].t });
    }
  }
  return windows.map((win) => {
    // A flash is two opposing changes; the most in any one second.
    let most = 0;
    for (let i = 0; i < win.changes.length; i++) {
      let j = i;
      while (j + 1 < win.changes.length && win.changes[j + 1].t - win.changes[i].t <= 1000) j++;
      most = Math.max(most, Math.floor((j - i + 1) / 2));
    }
    return { x: win.x * scale, y: win.y * scale, w: win.w * scale, h: win.h * scale, flashes: most };
  }).filter((w) => w.flashes > 0).sort((p, q) => q.flashes - p.flashes);
}

/* c8 ignore start */
function describeAt(x, y, why) {
  const el = document.elementFromPoint(x, y);
  return el ? window.__pw.describe(el, why) : null;
}
/* c8 ignore stop */

/** Record the page as it loads for `ms` and look for flashes. */
export async function flashes(page, results, ctx = {}, { ms = RECORD_MS } = {}) {
  await page.goto(ctx.url ?? page.url(), { waitUntil: 'networkidle2', timeout: 30000 });
  await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }));
  const vp = page.viewport() ?? { width: 1366, height: 768 };
  const cdp = await page.createCDPSession();
  const frames = [];
  const pending = [];
  let t0 = null;
  cdp.on('Page.screencastFrame', (f) => {
    cdp.send('Page.screencastFrameAck', { sessionId: f.sessionId }).catch(() => {});
    const t = (f.metadata.timestamp ?? Date.now() / 1000) * 1000;
    t0 ??= t;
    pending.push({ t: t - t0, data: f.data });
  });
  try {
    await cdp.send('Page.startScreencast', { format: 'png', maxWidth: FRAME_WIDTH, maxHeight: Math.round((FRAME_WIDTH * vp.height) / vp.width), everyNthFrame: 2 });
    await new Promise((r) => setTimeout(r, ms));
    await cdp.send('Page.stopScreencast').catch(() => {});
  } finally {
    await cdp.detach().catch(() => {});
  }
  for (const f of pending) {
    try {
      const img = decodePng(Buffer.from(f.data, 'base64'));
      if (frames.length && (img.width !== frames[0].width || img.height !== frames[0].height)) continue;
      frames.push({ t: f.t, width: img.width, height: img.height, lum: luminance(img) });
    } catch {}
  }
  results.signals = { ...results.signals, flashFrames: frames.length };
  if (frames.length < 3) {
    // The page didn't change: nothing to compare, and nothing flashed.
    place(results, 'pw-flashes', { pass: false });
    return;
  }
  const scale = vp.width / frames[0].width;
  const found = countFlashes(frames, scale);
  await page.evaluate(installHelpers);
  const fail = [];
  const review = [];
  for (const w of found.slice(0, 5)) {
    const cx = Math.round(w.x + w.w / 2);
    const cy = Math.round(w.y + w.h / 2);
    if (w.flashes > 3) {
      const n = await page.evaluate(describeAt, cx, cy, `Something here flashed about ${w.flashes} times in one second over a large area (more than 3 fails). Slow it down, make it smaller, or lower its contrast.`);
      if (n) fail.push(n);
    } else if (w.flashes >= 1) {
      const n = await page.evaluate(describeAt, cx, cy, `Something here flashed ${w.flashes === 1 ? 'once' : `${w.flashes} times`} within a second. Check it never flashes more than three times a second.`);
      if (n) review.push(n);
    }
  }
  const key = (n) => n.target.join(' ');
  const uniq = (l) => l.filter((n, i) => l.findIndex((m) => key(m) === key(n)) === i);
  place(results, 'pw-flashes', { fail: uniq(fail), review: uniq(review).filter((n) => !fail.some((f) => key(f) === key(n))), pass: false });
}
