import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { existsSync, readFileSync } from 'node:fs';
import { createGuard } from '../ipguard.js';
import {
  criteriaOf, criterionOf, fingerprint, generatedClass, handleA11y, normaliseSelector, ruleOutcomes, scanPage, scrub, selectorOf, toA11yRows,
} from '../a11y.js';

test('criterionOf reads WCAG success criteria from axe tags', () => {
  assert.equal(criterionOf('wcag143'), '1.4.3');
  assert.equal(criterionOf('wcag1410'), '1.4.10');
  assert.equal(criterionOf('wcag2411'), '2.4.11');
  assert.equal(criterionOf('wcag2aa'), null);
  assert.equal(criterionOf('wcag21aa'), null);
  assert.equal(criterionOf('cat.color'), null);
  assert.deepEqual(criteriaOf(['wcag2a', 'wcag412', 'wcag244', 'wcag412', 'ACT']), ['2.4.4', '4.1.2']);
});

test('normaliseSelector drops what changes from page to page', () => {
  assert.equal(normaliseSelector('ul > li:nth-child(3) > a'), 'ul > li > a');
  assert.equal(normaliseSelector('#product-12345 > .price'), '.price');
  assert.equal(normaliseSelector('div > #ember123 > button'), 'div button');
  assert.equal(normaliseSelector('#main-nav > button.menu-toggle'), '#main-nav > button.menu-toggle');
  assert.equal(normaliseSelector('.Header_nav__a8F3k > a'), 'a');
  assert.equal(normaliseSelector('button.sc-bdVaJa.menu'), 'button.menu');
  assert.equal(normaliseSelector('div.md\\:flex.w-\\[10px\\].card'), 'div.card');
  assert.equal(normaliseSelector('input[id="qty-981"]'), 'input');
  assert.equal(normaliseSelector('iframe#chat-77 >>> button'), 'iframe >>> button');
  assert.equal(normaliseSelector(''), '');
});

test('generatedClass keeps names people chose', () => {
  for (const c of ['menu-toggle', 'col-12', 'btn-primary', 'product-item-photo', 'h-10']) assert.equal(generatedClass(c), false, c);
  for (const c of ['css-1q2w3e', 'sc-bdVaJa', 'Header_nav__a8F3k', 'card_x9Fk2a', 'md\\:flex', 'tile-a8f3k2']) assert.equal(generatedClass(c), true, c);
});

test('the same component on two pages gets one fingerprint', () => {
  const a = fingerprint({ rule: 'button-name', pageType: 'Product page', selector: 'ul > li:nth-child(2) > button', structure: 'button||li<ul<div|class,type' });
  const b = fingerprint({ rule: 'button-name', pageType: 'Product page', selector: 'ul > li:nth-child(7) > button', structure: 'button||li<ul<div|class,type' });
  assert.equal(a, b);
  assert.notEqual(a, fingerprint({ rule: 'button-name', pageType: 'Home', selector: 'ul > li > button', structure: 'button||li<ul<div|class,type' }));
  assert.notEqual(a, fingerprint({ rule: 'link-name', pageType: 'Product page', selector: 'ul > li > button', structure: 'button||li<ul<div|class,type' }));
  assert.match(a, /^[0-9a-f]{20}$/);
});

test('scrub takes personal details out of snippets', () => {
  assert.equal(scrub('<a href="mailto:jo@shop.example">jo@shop.example</a>'), '<a href="mailto:[email]">[email]</a>');
  assert.equal(scrub('<span>4111 1111 1111 1111</span>'), '<span>[number]</span>');
  assert.equal(scrub('<span>+44 (0)20 7946 0000</span>'), '<span>[phone]</span>');
  assert.equal(scrub('x'.repeat(700)).length, 600);
});

test('ruleOutcomes: a failure beats a pass on the same rule', () => {
  const out = ruleOutcomes({
    violations: [{ id: 'image-alt', impact: 'critical', tags: ['wcag111'] }],
    incomplete: [{ id: 'color-contrast', impact: 'serious', tags: ['wcag143'] }],
    passes: [{ id: 'image-alt', tags: ['wcag111'] }, { id: 'html-has-lang', tags: ['wcag311'] }],
    inapplicable: [{ id: 'video-caption', tags: ['wcag122'] }],
  });
  assert.deepEqual(out.map((r) => [r.id, r.outcome]), [['color-contrast', 'review'], ['html-has-lang', 'pass'], ['image-alt', 'fail'], ['video-caption', 'na']]);
  assert.deepEqual(out.find((r) => r.id === 'image-alt').criteria, ['1.1.1']);
});

test('selectorOf joins iframe and shadow DOM paths', () => {
  assert.equal(selectorOf({ target: ['#a'] }), '#a');
  assert.equal(selectorOf({ target: ['iframe', 'button'] }), 'iframe >>> button');
  assert.equal(selectorOf({ target: [['my-el', 'button']] }), 'my-el >>> button');
});

const job = { site_id: 3, task_id: 'task-1', url: 'https://shop.example/p/1', device: 'mobile', page_type: 'Product page' };

test('toA11yRows makes a scan row and one row per element', () => {
  const results = {
    testEngine: { version: '4.14.0' },
    violations: [{ id: 'button-name', impact: 'critical', tags: ['wcag2a', 'wcag412'], help: 'Buttons must have discernible text', helpUrl: 'https://dequeuniversity.com/rules/axe/4.14/button-name',
      nodes: [{ target: ['button.x'], html: '<button class="x"></button>', impact: 'critical', failureSummary: 'Fix any of the following', structure: 'button||div|class' }] }],
    incomplete: [{ id: 'color-contrast', impact: 'serious', tags: ['wcag143'], nodes: [{ target: ['p'], html: '<p>hi</p>', structure: 'p||main|' }] }],
    passes: [{ id: 'html-has-lang', tags: ['wcag311'] }],
    inapplicable: [],
  };
  const { scan, instances } = toA11yRows(job, results, { ms: 1200, finalUrl: 'https://shop.example/p/1?x=1' });
  assert.equal(scan.path, '/p/1');
  assert.equal(scan.violations, 1);
  assert.equal(scan.incomplete, 1);
  assert.equal(JSON.parse(scan.rules).length, 3);
  assert.deepEqual(instances.map((i) => [i.rule, i.kind, i.criteria.join()]), [['button-name', 'fail', '4.1.2'], ['color-contrast', 'review', '1.4.3']]);
  assert.equal(instances[0].page_type, 'Product page');
  assert.equal(instances[0].task_id, 'task-1');
});

test('handleA11y turns a failed scan into a row with the error', async () => {
  const { scan, instances } = await handleA11y(job, async () => { throw new Error('The page answered 404'); });
  assert.equal(scan.error, 'The page answered 404');
  assert.deepEqual(instances, []);
});

// Known answers: real Chrome and axe against the fixture pages. Runs where Chrome is (the worker image).
const chrome = process.env.CHROME_PATH && existsSync(process.env.CHROME_PATH);
test('the broken fixture fails exactly its seeded rules and the clean one passes', { skip: !chrome && 'no Chrome here (run in the lab-worker image)' }, async () => {
  const pages = { '/broken': 'a11y-broken.html', '/ok': 'a11y-ok.html' };
  const server = createServer((req, res) => {
    const file = pages[req.url];
    if (!file) { res.writeHead(404); res.end(); return; }
    res.writeHead(200, { 'Content-Type': 'text/html' });
    res.end(readFileSync(new URL(`./fixtures/${file}`, import.meta.url)));
  });
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  const base = `http://127.0.0.1:${server.address().port}`;
  const guard = () => createGuard({ allow: ['127.0.0.1'] });
  try {
    for (const device of ['desktop', 'mobile']) {
      const broken = await scanPage(`${base}/broken`, device, { guard: guard() });
      assert.deepEqual(broken.results.violations.map((v) => v.id).sort(),
        ['button-name', 'color-contrast', 'document-title', 'html-has-lang', 'image-alt', 'label', 'link-name'], device);
      const ok = await scanPage(`${base}/ok`, device, { guard: guard() });
      assert.deepEqual(ok.results.violations.map((v) => v.id), [], device);
      const rows = toA11yRows({ ...job, url: `${base}/broken` }, broken.results);
      assert.ok(rows.instances.every((i) => i.fingerprint && i.criteria.length), 'every element has a fingerprint and a criterion');
    }
  } finally {
    server.close();
  }
});
