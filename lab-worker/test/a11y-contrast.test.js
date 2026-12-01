import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { existsSync, readFileSync } from 'node:fs';
import { createGuard } from '../ipguard.js';
import { scanPage } from '../a11y.js';
import { apply, candidates, luminance, measure, ratioOf, verdict } from '../a11y-contrast.js';

/** Three w×h RGB pictures: background `bg(x)`, letters `ink` in the middle rows of every other column. */
function pictures({ w = 40, h = 10, bg, ink, drift = 0 }) {
  const make = (withText, shift) => {
    const out = Buffer.alloc(w * h * 3);
    for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) {
      const i = (y * w + x) * 3;
      const c = withText && y >= 3 && y < 7 && x % 2 ? ink : bg(x + shift);
      out[i] = c[0]; out[i + 1] = c[1]; out[i + 2] = c[2];
    }
    return out;
  };
  return { as: make(true, 0), bare: make(false, 0), again: make(true, drift), width: w, bpp: 3 };
}
const box = [{ x: 0, y: 0, w: 40, h: 10 }];
const grey = (v) => () => [v, v, v];

test('contrast maths matches WCAG', () => {
  assert.equal(Math.round(ratioOf(luminance([255, 255, 255]), luminance([0, 0, 0]))), 21);
  assert.equal(ratioOf(luminance([119, 119, 119]), luminance([255, 255, 255])).toFixed(2), '4.48');
});

test('measure reads the letters from the difference and the background from the bare picture', () => {
  const pale = measure(pictures({ bg: grey(216), ink: [255, 255, 255] }), box, [255, 255, 255]);
  assert.equal(pale.status, 'measured');
  assert.ok(pale.median < 1.5, `${pale.median}`);
  assert.equal(verdict(pale, 4.5), 'fail');
  const dark = measure(pictures({ bg: grey(20), ink: [255, 255, 255] }), box, [255, 255, 255]);
  assert.equal(verdict(dark, 4.5), 'pass');
  // A gradient: the faintest tenth decides a pass, half under decides a fail; between is for a person.
  const ramp = measure(pictures({ bg: (x) => [x * 3.5, x * 3.5, x * 3.5], ink: [255, 255, 255] }), box, [255, 255, 255]);
  assert.equal(verdict(ramp, 4.5), 'review', JSON.stringify(ramp));
});

test('a colour read from the picture can pass but never fail on its own', () => {
  const pale = measure(pictures({ bg: grey(216), ink: [255, 255, 255] }), box, null);
  assert.equal(pale.estimated, true);
  assert.equal(pale.colour, '#ffffff');
  assert.equal(verdict(pale, 4.5), 'review');
  assert.equal(verdict(measure(pictures({ bg: grey(20), ink: [250, 250, 250] }), box, null), 4.5), 'pass');
});

test('a background that moves, or text that can\'t be found, goes to a person', () => {
  const moving = measure(pictures({ bg: (x) => (x % 4 < 2 ? [0, 0, 0] : [255, 255, 255]), ink: [120, 120, 120], drift: 1 }), box, [120, 120, 120]);
  assert.equal(moving.status, 'moving');
  assert.equal(verdict(moving, 4.5), 'review');
  assert.equal(measure(pictures({ bg: grey(200), ink: [200, 200, 200] }), box, [200, 200, 200]).status, 'no-ink');
  // What changed isn't text of the colour the page says (a button only drawn on hover, an image redrawn).
  assert.equal(measure(pictures({ bg: grey(255), ink: [80, 80, 80] }), box, [255, 255, 255]).status, 'no-ink');
});

test('over a flat background the ratio itself decides; a busy one needs a margin', () => {
  // #767676 on white: 4.54:1, just over 4.5.
  const flat = measure(pictures({ bg: grey(255), ink: [0x76, 0x76, 0x76] }), box, [0x76, 0x76, 0x76]);
  assert.equal(verdict(flat, 4.5), 'pass', JSON.stringify(flat));
  assert.equal(verdict({ ...flat, estimated: true }, 4.5), 'review', 'not when the colour was read from the picture');
  assert.equal(verdict({ ...flat, median: flat.worst + 2 }, 4.5), 'review', 'nor when the background varies');
});

test('apply moves measured elements out of axe\'s "needs review" into our rules', () => {
  const node = (sel) => ({ target: [sel], html: `<p id="${sel}">`, failureSummary: 'axe says', impact: 'serious' });
  const results = {
    violations: [], passes: [], inapplicable: [],
    incomplete: [
      { id: 'color-contrast', nodes: [node('#a'), node('#b'), node('#c'), { ...node('#d'), state: 'menu open' }] },
      { id: 'color-contrast-enhanced', nodes: [node('#a')] },
    ],
  };
  const picks = candidates(results);
  assert.deepEqual(picks.map((p) => p.target[0]), ['#a', '#b', '#c'], 'not elements only seen in a page state');
  const white = [255, 255, 255];
  const measured = new Map([
    ['["#a"]', { ...measure(pictures({ bg: grey(216), ink: white }), box, white), large: false }],
    ['["#b"]', { ...measure(pictures({ bg: grey(20), ink: white }), box, white), large: false }],
  ]);
  apply(results, picks, measured);
  const fail = results.violations.find((v) => v.id === 'pw-contrast-pixels');
  assert.deepEqual(fail.nodes.map((n) => n.target[0]), ['#a']);
  assert.match(fail.nodes[0].failureSummary, /^Measured from the page/);
  assert.ok(results.violations.some((v) => v.id === 'pw-contrast-pixels-enhanced'));
  assert.deepEqual(results.incomplete.find((r) => r.id === 'color-contrast').nodes.map((n) => n.target[0]), ['#c', '#d'], 'unmeasured stay with axe');
  assert.ok(!results.incomplete.some((r) => r.id === 'color-contrast-enhanced'), 'an emptied axe entry goes');
});

const chrome = process.env.CHROME_PATH && existsSync(process.env.CHROME_PATH);
test('text over gradients and pictures is measured on a real page', { skip: !chrome && 'no Chrome here (run in the lab-worker image)' }, async () => {
  const server = createServer((req, res) => {
    res.writeHead(200, { 'Content-Type': 'text/html' });
    res.end(readFileSync(new URL('./fixtures/a11y-contrast.html', import.meta.url)));
  });
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  const url = `http://127.0.0.1:${server.address().port}/`;
  try {
    for (const device of ['desktop', 'mobile']) {
      const { results } = await scanPage(url, device, { guard: createGuard({ allow: ['127.0.0.1'] }), tier: 'light' });
      const ids = (list, id) => (list.find((r) => r.id === id)?.nodes ?? []).map((n) => n.target.at(-1).replace(/^.*#/, '#'));
      const aa = { fail: ids(results.violations, 'pw-contrast-pixels'), review: ids(results.incomplete, 'pw-contrast-pixels'), axe: ids(results.incomplete, 'color-contrast') };
      const aaa = { fail: ids(results.violations, 'pw-contrast-pixels-enhanced'), review: ids(results.incomplete, 'pw-contrast-pixels-enhanced') };
      console.log(device, results.signals.steps['contrast over images'], 'ms', JSON.stringify({ aa, aaa }));
      assert.deepEqual(aa.fail, ['#pale'], device);
      assert.deepEqual(aa.review, ['#moving'], device);
      assert.deepEqual(aa.axe, [], `${device}: nothing left for axe's "needs review"`);
      assert.deepEqual(aaa.fail.sort(), ['#big', '#pale'], device);
      assert.ok(!aaa.review.includes('#dark') && !aaa.review.includes('#photo') && !aaa.review.includes('#faded'), device);
    }
  } finally {
    server.close();
  }
});
