// cd lab-worker && npm test
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { debugData, slimReport, weightByType } from '../extract.js';

// A real Lighthouse 13 result for https://www.example.com/ (images shortened),
// plus a font, a render-blocking stylesheet, a layout shift and console output.
function fixture() {
  const lhr = JSON.parse(readFileSync(new URL('./example-lhr.json', import.meta.url)));
  const reqs = lhr.audits['network-requests'].details.items;
  reqs.push(
    { url: 'https://www.example.com/site.css?v=9', resourceType: 'Stylesheet', networkRequestTime: 170, networkEndTime: 260, transferSize: 4000, statusCode: 200, priority: 'VeryHigh' },
    { url: 'https://fonts.cdn.example/brand.woff2?x=1', resourceType: 'Font', networkRequestTime: 280, networkEndTime: 900, transferSize: 30000, statusCode: 200, isLinkPreload: true },
    { url: 'data:image/png;base64,AAAA', resourceType: 'Image', networkRequestTime: 10, networkEndTime: 11 },
    { url: 'https://www.example.com/missing.png', resourceType: 'Image', networkRequestTime: 300, networkEndTime: 320, statusCode: 404 },
  );
  lhr.audits['render-blocking-insight'].details.items.push({ url: 'https://www.example.com/site.css?v=9', wastedMs: 120 });
  lhr.audits['font-display-insight'].details.items.push({ url: 'https://fonts.cdn.example/brand.woff2', wastedMs: 400 });
  lhr.audits['layout-shifts'].details.items.push({ node: { selector: 'div.promo', nodeLabel: 'Free delivery', boundingRect: { top: 0, left: 0, width: 412, height: 40 } }, score: 0.12 });
  lhr.audits['errors-in-console'].details.items.push({ source: 'exception', description: 'TypeError: x is undefined', sourceLocation: { url: 'https://www.example.com/s.js?v=1', line: 3 } });
  return lhr;
}

test('builds the timeline from a Lighthouse result', () => {
  const lhr = fixture();
  const consoleArtifacts = [
    { level: 'warning', source: 'console.warn', text: 'Slow image', stackTrace: { callFrames: [{ url: 'https://www.example.com/s.js', lineNumber: 7 }] } },
    { level: 'info', source: 'console.log', text: 'ignored' },
    { level: 'error', source: 'exception', text: 'TypeError: x is undefined', url: 'https://www.example.com/s.js' },
  ];
  const d = debugData(lhr, { ConsoleMessages: consoleArtifacts });

  assert.equal(d.viewport.width, 412);
  assert.equal(d.timings.lcp, 219);
  assert.equal(d.timings.fcp, 189);

  // Eight frames, two distinct images; the final screenshot reuses one of them.
  assert.equal(d.frames.length, 8);
  assert.equal(d.images.length, 2);
  assert.equal(d.final, 1);

  assert.equal(d.lcp.selector, 'body > p');
  assert.equal(d.lcp.rect.width, 348);
  assert.deepEqual(d.lcp.phases.map((p) => p.part), ['timeToFirstByte', 'elementRenderDelay']);

  // data: URLs dropped, query strings removed, sorted by start time.
  assert.ok(!d.requests.some((r) => r.url.startsWith('data:')));
  assert.ok(d.requests.every((r) => !r.url.includes('?')));
  assert.deepEqual(d.requests.map((r) => r.start), [...d.requests.map((r) => r.start)].sort((a, b) => a - b));
  const css = d.requests.find((r) => r.url.endsWith('site.css'));
  assert.equal(css.blocking, true);
  assert.equal(css.firstParty, true);
  assert.equal(d.requests.find((r) => r.url.endsWith('missing.png')).status, 404);

  assert.equal(d.fonts.length, 1);
  assert.equal(d.fonts[0].preload, true);
  assert.equal(d.fonts[0].firstParty, false);
  assert.equal(d.fonts[0].displaySavings, 400);

  assert.equal(d.shifts[0].selector, 'div.promo');

  // Warnings and errors only, each once.
  assert.deepEqual(d.console.map((c) => c.level), ['warning', 'error']);
  assert.equal(d.console[0].line, 7);
});

test('the kept report leaves the images out', () => {
  const lhr = fixture();
  lhr.fullPageScreenshot = { screenshot: { data: 'data:image/jpeg;base64,BIG' } };
  const slim = slimReport(lhr);
  assert.equal(slim.fullPageScreenshot, undefined);
  assert.ok(slim.audits['screenshot-thumbnails'].details.items.every((f) => f.data === ''));
  assert.equal(slim.audits['final-screenshot'].details.data, '');
  // The original is untouched.
  assert.ok(lhr.audits['final-screenshot'].details.data.startsWith('data:'));
});

test('weightByType groups transferred bytes by resource type', () => {
  const lhr = { audits: { 'network-requests': { details: { items: [
    { resourceType: 'Document', transferSize: 1000 },
    { resourceType: 'Script', transferSize: 2500.4 },
    { resourceType: 'Script', transferSize: 500 },
    { resourceType: 'Image', transferSize: 4000 },
    { resourceType: 'Fetch', transferSize: 300 },
    { resourceType: 'Font' },
  ] } } } };
  assert.deepEqual(weightByType(lhr), { html: 1000, js: 3000, css: 0, img: 4000, font: 0, media: 0, other: 300 });
  assert.deepEqual(weightByType(null), { html: 0, js: 0, css: 0, img: 0, font: 0, media: 0, other: 0 });
});
