// What a screen reader would say, reading the page top to bottom.
//
// Uses Guidepup's Virtual Screen Reader (@guidepup/virtual-screen-reader), which
// works from the browser's accessibility rules (roles, names, states) the way
// VoiceOver or NVDA would announce them. It is a close guide, not a recording of
// a real screen reader: real ones differ from each other in wording and in some
// edge cases. Its browser build is one ES module; we unwrap it into a plain
// script so it can be run with page.evaluate (which the page's CSP doesn't block).
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);

export const MAX_LINES = 1500;
export const MAX_LINE_CHARS = 200;
const TIME_LIMIT_MS = 20000;

let source = null;

/** The reader as a script that sets window.__pwReader. */
export async function readerSource() {
  if (source) return source;
  const code = await readFile(require.resolve('@guidepup/virtual-screen-reader/browser.js'), 'utf8');
  const m = [...code.matchAll(/export\{([^}]*)\};?/g)].pop();
  const local = m?.[1].split(',').map((s) => s.trim().split(/\s+as\s+/)).find(([, name]) => name === 'virtual')?.[0];
  if (!local) throw new Error('Unexpected screen reader bundle');
  const body = code.slice(0, m.index) + code.slice(m.index + m[0].length);
  source = `(() => { "use strict";\n${body}\n;window.__pwReader = ${local}; })()`;
  return source;
}

/**
 * Steps through the whole page in reading order and returns each announcement,
 * e.g. "navigation, Main", "link, Pricing", "heading, Plans, level 2".
 * Stops at the end of the page, after MAX_LINES lines or after 20 seconds.
 */
export async function screenReader(page, { max = MAX_LINES, ms = TIME_LIMIT_MS } = {}) {
  await page.evaluate(await readerSource());
  const lines = await page.evaluate(async (max, ms) => {
    const reader = window.__pwReader;
    delete window.__pwReader;
    await reader.start({ container: document.body, displayCursor: false });
    try {
      const until = Date.now() + ms;
      let count = 1;
      while (count < max && Date.now() < until) {
        await reader.next();
        const log = await reader.spokenPhraseLog();
        if (log.length === count) break; // nothing new: the end of the page
        count = log.length;
        if (/^end of document\b/.test(log[log.length - 1])) break;
      }
      return await reader.spokenPhraseLog();
    } finally {
      await reader.stop();
    }
  }, max, ms);
  return lines.slice(0, max).map((l) => String(l).slice(0, MAX_LINE_CHARS));
}
