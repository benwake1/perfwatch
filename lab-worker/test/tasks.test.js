import { test } from 'node:test';
import assert from 'node:assert/strict';
import { planFlow, renderPdf, rewriteHtml, rewrittenHeaders, samePage } from '../tasks.js';

test('rewriteHtml replaces every match and adds to the head', () => {
  const html = '<html><head lang="en"><title>x</title></head><body><script src="/a.js"></script><script src="/a.js"></script></body></html>';
  const out = rewriteHtml(html, { head: '<link rel="preload" href="/h.jpg">', replace: [{ find: '<script src="/a.js"></script>', replace: '' }, { find: '', replace: 'ignored' }] });
  assert.equal(out, '<html><head lang="en"><link rel="preload" href="/h.jpg"><title>x</title></head><body></body></html>');
  assert.equal(rewriteHtml('<p>no head</p>', { head: '<meta x>' }), '<meta x><p>no head</p>');
  assert.equal(rewriteHtml(html, {}), html);
});

test('samePage ignores fragments and trailing slashes, not queries or hosts', () => {
  assert.ok(samePage('https://a.example/shop/', 'https://a.example/shop#top'));
  assert.ok(!samePage('https://a.example/shop?x=1', 'https://a.example/shop'));
  assert.ok(!samePage('https://a.example/', 'https://b.example/'));
  assert.ok(!samePage('not a url', 'https://a.example/'));
});

test('rewrittenHeaders drops encoding and length', () => {
  const h = rewrittenHeaders([{ name: 'Content-Encoding', value: 'br' }, { name: 'content-length', value: '9' }, { name: 'Content-Type', value: 'text/html' }]);
  assert.deepEqual(h.map((x) => x.name), ['Content-Type']);
  assert.deepEqual(rewrittenHeaders(undefined), []);
});

test('planFlow groups steps between page loads into one timespan', () => {
  const plan = planFlow([
    { action: 'visit', url: 'https://a.example/' },
    { action: 'type', selector: '#q', text: 'shoes' },
    { action: 'wait', selector: '.suggest' },
    { action: 'click', selector: 'button', navigates: true, name: 'Search' },
    { action: 'click', selector: '.add' },
  ]);
  assert.deepEqual(plan.map((p) => [p.kind, p.steps.length]), [['navigation', 1], ['timespan', 2], ['navigation', 1], ['timespan', 1]]);
  assert.equal(plan[2].name, 'Search');
});

test('renderPdf only takes a relative path', async () => {
  for (const p of ['https://evil.example/x', '//evil.example/x', '', null]) {
    await assert.rejects(renderPdf(p), /bad report path/);
  }
});
