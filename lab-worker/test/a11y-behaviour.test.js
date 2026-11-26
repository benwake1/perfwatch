import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { existsSync, readFileSync } from 'node:fs';
import { createGuard } from '../ipguard.js';
import { CUSTOM_RULES, guarded, listeners, place } from '../a11y-checks.js';
import { criteriaOf, ruleOutcomes, scanPage } from '../a11y.js';
import { withPage } from '../tasks.js';

const empty = () => ({ violations: [], incomplete: [], passes: [], inapplicable: [], looked: [] });

test('every rule says how much it can say', () => {
  for (const [id, r] of Object.entries(CUSTOM_RULES)) assert.ok(['judge', 'hint', 'presence'].includes(r.kind), id);
  assert.deepEqual(criteriaOf(CUSTOM_RULES['pw-media'].tags), ['1.2.1', '1.2.2', '1.2.3', '1.2.4', '1.2.5', '1.2.6', '1.2.7', '1.2.8', '1.2.9', '1.4.2', '1.4.7']);
  assert.deepEqual(criteriaOf(CUSTOM_RULES['pw-auth'].tags), ['3.3.8', '3.3.9']);
  assert.deepEqual(criteriaOf(CUSTOM_RULES['pw-focus-obscured-enhanced'].tags), ['2.4.12']);
  assert.deepEqual(criteriaOf(CUSTOM_RULES['pw-target-size-enhanced'].tags), ['2.5.5']);
});

test('a hint that finds nothing records no outcome, never a pass', () => {
  const r = empty();
  place(r, 'pw-status-messages', {});
  place(r, 'pw-media', {});
  place(r, 'pw-hover-content', { pass: false });
  place(r, 'pw-auth', { tested: false });
  place(r, 'pw-orientation', {});
  assert.deepEqual(r.passes.map((x) => x.id), ['pw-orientation']);
  const out = Object.fromEntries(ruleOutcomes(r).map((x) => [x.id, x.outcome]));
  assert.deepEqual(out, { 'pw-status-messages': 'looked', 'pw-media': 'na', 'pw-hover-content': 'looked', 'pw-auth': 'na', 'pw-orientation': 'pass' });
  // Something found beats "looked".
  place(r, 'pw-status-messages', { review: [{ target: ['.toast'], html: '<div>' }] });
  assert.equal(ruleOutcomes(r).find((x) => x.id === 'pw-status-messages').outcome, 'review');
  // A presence rule that finds the thing needs a check.
  const m = empty();
  place(m, 'pw-media', { review: [{ target: ['video'], html: '<video>' }] });
  assert.equal(ruleOutcomes(m)[0].outcome, 'review');
});

// Real Chrome against the shop fixtures. Runs where Chrome is (the worker image).
const chrome = process.env.CHROME_PATH && existsSync(process.env.CHROME_PATH);
const skip = !chrome && 'no Chrome here (run in the lab-worker image)';

function serve() {
  const seen = [];
  const pages = { '/shop': 'a11y-shop.html', '/shop-ok': 'a11y-shop-ok.html' };
  const server = createServer((req, res) => {
    seen.push(`${req.method} ${req.url}`);
    const file = pages[req.url];
    if (req.url === '/safety') {
      res.writeHead(200, { 'Content-Type': 'text/html' });
      res.end(`<!doctype html><html lang="en"><title>Safety</title><form id="buy" method="post" action="/order"><input name="x" value="1"><button>Buy</button></form>
        <select id="go" onchange="location.href='/next?' + this.value"><option value="a">A</option><option value="b">B</option></select>
        <a id="away" href="/away" target="_blank">Away</a>`);
      return;
    }
    if (!file) { res.writeHead(404); res.end(); return; }
    res.writeHead(200, { 'Content-Type': 'text/html' });
    res.end(readFileSync(new URL(`./fixtures/${file}`, import.meta.url)));
  });
  return new Promise((r) => server.listen(0, '127.0.0.1', () => r({ server, seen, base: `http://127.0.0.1:${server.address().port}` })));
}

const targets = (results, list, id) => (results[list].find((r) => r.id === id)?.nodes ?? []).map((n) => [].concat(...n.target).join(' '));
const has = (ts, re) => ts.some((t) => re.test(t));

test('guarded() blocks a form POST, a fetch POST, a navigation and a new window', { skip }, async () => {
  const { server, seen, base } = await serve();
  try {
    await withPage(async (page) => {
      await page.goto(`${base}/safety`, { waitUntil: 'load' });
      const r = await guarded(page, async () => {
        await page.evaluate(() => document.getElementById('buy').submit());
        await new Promise((ok) => setTimeout(ok, 500));
        await page.select('#go', 'b');
        await new Promise((ok) => setTimeout(ok, 500));
        await page.evaluate(() => fetch('/api/order', { method: 'POST', body: 'x' }).catch(() => {}));
        await page.click('#away');
        await new Promise((ok) => setTimeout(ok, 700));
      });
      assert.equal(page.url(), `${base}/safety`, 'the page stayed put');
      assert.ok(r.posted && r.navigated);
      assert.ok(r.watch.tried.some((t) => t.method === 'POST' && t.url.endsWith('/order')));
      assert.ok(r.watch.tried.some((t) => t.type === 'Document' && t.url.includes('/next?b')));
      // Afterwards the page works as normal again.
      await page.goto(`${base}/shop-ok`, { waitUntil: 'load' });
    });
    assert.deepEqual(seen.filter((s) => !s.startsWith('GET /safety') && !s.startsWith('GET /shop-ok') && !s.startsWith('GET /favicon')), [], 'nothing reached the server');
  } finally {
    server.close();
  }
});

test('listeners() finds hover and scroll handlers over DevTools', { skip }, async () => {
  const { server, base } = await serve();
  try {
    await withPage(async (page) => {
      await page.goto(`${base}/shop`, { waitUntil: 'load' });
      const els = await listeners(page, '#jsTip, #timedTip, .tip');
      assert.deepEqual(els.map((e) => e.path), ['#jsTip', '#timedTip']);
      assert.ok(els.every((e) => e.types.includes('mouseenter')));
      assert.ok((await listeners(page))[0].types.includes('scroll'));
    });
  } finally {
    server.close();
  }
});

test('the shop fixture trips every behaviour check and the fixed one trips none', { skip, timeout: 240000 }, async () => {
  const { server, seen, base } = await serve();
  const guard = () => createGuard({ allow: ['127.0.0.1'] });
  const ours = ['pw-status-messages', 'pw-hover-content', 'pw-on-focus', 'pw-on-input', 'pw-orientation', 'pw-target-size-enhanced',
    'pw-focus-obscured-enhanced', 'pw-reduced-motion', 'pw-auth', 'pw-media', 'css-orientation-lock'];
  const log = (...a) => console.log(...a);
  try {
    for (const device of ['desktop', 'mobile']) {
      const t0 = Date.now();
      const { results: r } = await scanPage(`${base}/shop`, device, { guard: guard(), log });
      const ms = Date.now() - t0;
      console.log(`shop ${device}: ${ms} ms`, JSON.stringify(r.signals?.steps));
      const fail = (id) => targets(r, 'violations', id);
      const check = (id) => targets(r, 'incomplete', id);
      const status = check('pw-status-messages');
      assert.ok(has(status, /\.message/), `${device} message: ${status}`);
      assert.ok(has(status, /\.count/), `${device} basket count: ${status}`);
      assert.ok(has(status, /toolbar-amount/), `${device} results count: ${status}`);
      assert.ok(r.incomplete.find((x) => x.id === 'pw-status-messages').nodes.some((n) => /same moment/.test(n.failureSummary)), `${device}: live region added with its text`);
      const media = check('pw-media');
      assert.ok(has(media, /video/) && has(media, /iframe/), `${device} media: ${media}`);
      assert.ok(has(fail('pw-target-size-enhanced'), /\.icon/), `${device} target size`);
      if (device === 'desktop') {
        assert.ok(has(status, /toast/), `desktop toast: ${status}`);
        const hover = fail('pw-hover-content');
        assert.ok(has(hover, /\.tip/) && has(hover, /#jsTip/) && has(hover, /#timedTip/), `Escape: ${hover}`);
        const hoverHints = r.incomplete.find((x) => x.id === 'pw-hover-content')?.nodes ?? [];
        assert.ok(hoverHints.some((n) => /#jsTip/.test(n.target[0]) && /moves onto it/.test(n.failureSummary)), 'hoverable');
        assert.ok(hoverHints.some((n) => /#timedTip/.test(n.target[0]) && /by itself/.test(n.failureSummary)), 'persistent');
        assert.ok(has(fail('pw-on-focus'), /#jump/), `on focus: ${fail('pw-on-focus')}`);
        const input = fail('pw-on-input');
        assert.ok(has(input, /#sort/) && has(input, /#currency/), `on input: ${input}`);
        assert.ok(has(check('pw-on-input'), /#red/), 'the filter that fetches is a hint');
        assert.ok(has(fail('pw-focus-obscured-enhanced'), /\.under/), `partly obscured: ${fail('pw-focus-obscured-enhanced')}`);
        assert.deepEqual(fail('pw-focus-obscured'), [], 'only partly covered');
        assert.ok(has(fail('pw-reduced-motion'), /#hero/), 'parallax with reduced motion on');
        const authFail = r.violations.find((x) => x.id === 'pw-auth')?.nodes ?? [];
        assert.ok(authFail.some((n) => /#password/.test(n.target[0]) && /Pasting/.test(n.failureSummary) && /new-password/.test(n.failureSummary)), 'paste blocked and new-password');
        assert.ok(has(check('pw-auth'), /recaptcha/), 'CAPTCHA');
      } else {
        assert.ok(has(fail('pw-orientation'), /\.page|rotate-msg/), `orientation: ${fail('pw-orientation')}`);
        assert.ok(r.violations.some((x) => x.id === 'css-orientation-lock'), 'axe\u2019s experimental css-orientation-lock is switched on');
      }

      const { results: ok } = await scanPage(`${base}/shop-ok`, device, { guard: guard(), log });
      const found = [...ok.violations, ...ok.incomplete].filter((x) => ours.includes(x.id)).map((x) => `${x.id}: ${x.nodes.map((n) => n.target.join(' ')).join(', ')}`);
      assert.deepEqual(found, [], `${device} fixed shop`);
      const out = Object.fromEntries(ruleOutcomes(ok).map((x) => [x.id, x.outcome]));
      assert.equal(out['pw-status-messages'], 'looked', 'a hint with nothing found is not a pass');
      assert.equal(out['pw-media'], 'na', 'no media: not applicable');
      assert.equal(out['pw-target-size-enhanced'], 'pass');
      if (device === 'desktop') {
        for (const id of ['pw-hover-content', 'pw-on-focus', 'pw-on-input', 'pw-focus-obscured-enhanced', 'pw-reduced-motion', 'pw-auth']) assert.equal(out[id], 'pass', id);
      } else {
        assert.equal(out['pw-orientation'], 'pass');
      }
    }
    // Nothing the scan did reached the server: no POST, no page loads, no background requests.
    const extra = seen.filter((s) => !/^GET \/shop(-ok)?$/.test(s) && s !== 'GET /favicon.ico');
    assert.deepEqual(extra, [], 'only the pages themselves were fetched');
  } finally {
    server.close();
  }
});

test('with interaction off, controls are left alone and pw-on-input has no outcome', { skip, timeout: 120000 }, async () => {
  const { server, base } = await serve();
  try {
    const { results } = await scanPage(`${base}/shop`, 'desktop', { guard: createGuard({ allow: ['127.0.0.1'] }), interact: false });
    assert.equal(ruleOutcomes(results).find((x) => x.id === 'pw-on-input'), undefined);
    assert.equal(results.signals.interact, false);
  } finally {
    server.close();
  }
});
