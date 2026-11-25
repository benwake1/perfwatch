import { test } from 'node:test';
import assert from 'node:assert/strict';
import { CUSTOM_RULES, mergeState, place, rule } from '../a11y-checks.js';
import { component, criteriaOf, fingerprint, ruleOutcomes, toA11yRows } from '../a11y.js';

const empty = () => ({ violations: [], incomplete: [], passes: [], inapplicable: [] });

test('our checks map to the WCAG criteria they test', () => {
  const want = { 'pw-focus-visible': ['2.4.7'], 'pw-focus-obscured': ['2.4.11'], 'pw-keyboard-trap': ['2.1.2'], 'pw-reflow': ['1.4.10'], 'pw-text-spacing': ['1.4.12'] };
  for (const [id, c] of Object.entries(want)) assert.deepEqual(criteriaOf(CUSTOM_RULES[id].tags), c, id);
});

test('place sorts findings into failures, needs a check, passes and not applicable', () => {
  const r = empty();
  place(r, 'pw-reflow', { fail: [{ target: ['div.wide'], html: '<div>', why: 'sticks out' }], review: [{ target: ['table'], html: '<table>' }] });
  place(r, 'pw-focus-visible', {});
  place(r, 'pw-keyboard-trap', { tested: false });
  const out = Object.fromEntries(ruleOutcomes(r).map((x) => [x.id, x.outcome]));
  assert.deepEqual(out, { 'pw-reflow': 'fail', 'pw-focus-visible': 'pass', 'pw-keyboard-trap': 'na' });
  assert.equal(r.violations[0].nodes[0].failureSummary, 'sticks out');
  assert.match(r.violations[0].helpUrl, /^https:\/\/www\.w3\.org\/WAI\/WCAG22\/Understanding\/reflow$/);
});

test('rule caps the elements it reports', () => {
  assert.equal(rule('pw-focus-visible', Array.from({ length: 80 }, (_, i) => ({ target: [`a${i}`] }))).nodes.length, 25);
});

test('mergeState adds only what the page state newly shows, marked with the state', () => {
  const base = empty();
  base.violations.push({ id: 'link-name', tags: ['wcag244'], nodes: [{ target: ['a.logo'] }] });
  base.passes.push({ id: 'button-name', tags: ['wcag412'] });
  const menu = empty();
  menu.violations.push({ id: 'link-name', tags: ['wcag244'], nodes: [{ target: ['a.logo'] }, { target: ['nav a.icon'] }] });
  menu.violations.push({ id: 'button-name', tags: ['wcag412'], nodes: [{ target: ['nav button.close'] }] });
  assert.equal(mergeState(base, menu, 'menu open'), 2);
  assert.deepEqual(base.violations.find((r) => r.id === 'link-name').nodes.map((n) => n.state ?? ''), ['', 'menu open']);
  assert.equal(base.violations.find((r) => r.id === 'button-name').nodes[0].state, 'menu open');
  assert.equal(base.passes.length, 0, 'a rule that fails in a state no longer counts as passed');
});

test('component ids ignore the page type, fingerprints keep it', () => {
  const a = { rule: 'link-name', selector: 'footer a.social', structure: 'a||footer<body<html|class,href' };
  assert.equal(component(a), component({ ...a }));
  assert.notEqual(fingerprint({ ...a, pageType: 'Home' }), fingerprint({ ...a, pageType: 'Product page' }));
  assert.match(component(a), /^[0-9a-f]{20}$/);
});

test('toA11yRows carries the component, page state and pictures of failing elements', () => {
  const results = {
    testEngine: { version: '4.14.0' }, passes: [], inapplicable: [],
    violations: [{ id: 'image-alt', impact: 'critical', tags: ['wcag111'], nodes: [
      { target: ['img.hero'], html: '<img>', structure: 'img||div|src', shot: 'data:image/jpeg;base64,AAAA' },
      { target: ['nav img'], html: '<img>', structure: 'img||nav|src', state: 'menu open' },
    ] }],
    incomplete: [],
  };
  const { instances, shots } = toA11yRows({ site_id: 1, task_id: 't', url: 'https://a.example/', device: 'desktop', page_type: 'Home' }, results);
  assert.equal(instances[0].component, component({ rule: 'image-alt', selector: 'img.hero', structure: 'img||div|src' }));
  assert.deepEqual(instances.map((i) => i.state), ['', 'menu open']);
  assert.equal(shots.length, 1);
  assert.equal(shots[0].fingerprint, instances[0].fingerprint);
  assert.equal(shots[0].image, 'data:image/jpeg;base64,AAAA');
  assert.equal('shot' in instances[0], false);
});
