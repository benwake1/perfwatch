import { test } from 'node:test';
import assert from 'node:assert/strict';
import { existsSync } from 'node:fs';
import { readerSource, screenReader, MAX_LINE_CHARS } from '../screen-reader.js';

test('the reader bundle unwraps into a plain script', async () => {
  const src = await readerSource();
  assert.ok(/window\.__pwReader = [\w$]+; \}\)\(\)$/.test(src), 'ends by setting window.__pwReader');
  assert.ok(!/(^|[;}\s])export\{/.test(src.slice(-5000)), 'no export statement left');
});

const chrome = process.env.CHROME_PATH && existsSync(process.env.CHROME_PATH);
test('reads a page in order, with roles, names and states', { skip: !chrome && 'no Chrome here (run in the lab-worker image)' }, async () => {
  const { default: puppeteer } = await import('puppeteer-core');
  const browser = await puppeteer.launch({ executablePath: process.env.CHROME_PATH, args: ['--no-sandbox'] });
  try {
    const page = await browser.newPage();
    // A strict CSP doesn't stop it: page.evaluate isn't subject to the page's script rules.
    await page.setContent(`<meta http-equiv="Content-Security-Policy" content="script-src 'none'">
      <nav aria-label="Main"><a href="/">Home</a></nav><main><h1>Shop</h1><img src="x.png"><label>Email <input required></label>
      <p>${'long '.repeat(100)}</p></main>`);
    const lines = await screenReader(page);
    for (const want of ['navigation, Main', 'link, Home', 'main', 'heading, Shop, level 1', 'image', 'textbox, Email, required', 'end of document']) {
      assert.ok(lines.includes(want), `${want} in ${lines.join(' | ')}`);
    }
    assert.ok(lines.indexOf('link, Home') < lines.indexOf('heading, Shop, level 1'), 'in reading order');
    assert.ok(lines.every((l) => l.length <= MAX_LINE_CHARS));
    assert.equal(await page.evaluate(() => typeof window.__pwReader), 'undefined', 'nothing left behind on the page');
    assert.ok((await screenReader(page, { max: 3 })).length <= 3);
  } finally {
    await browser.close();
  }
});
