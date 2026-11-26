// What a page says and how it's laid out, read without touching anything:
//  - a small summary of the page for checks the app makes across pages
//    (navigation order, link names, where help is, search, breadcrumbs);
//  - text checks: instructions that rely on colour or position (English
//    only), headings and labels, long text with no headings, abbreviations,
//    reading level (English only), pictures of text, and paragraph layout.
//
// The text checks are hints unless noted: when they find nothing, the
// criterion still needs a person. A page that isn't in English records no
// outcome for the English-only ones, never a pass.

import { dedupe, installHelpers, place } from './a11y-checks.js';

/** Limits, so a page with thousands of links stays a small row. */
export const MAX_NAV = 100;
export const MAX_NAMES = 150;
export const MAX_HELP = 20;
const MAX_FOUND = 15;

/* c8 ignore start */
/** In the page: the summary the cross-page checks need. */
function pageSignals({ maxNav, maxNames, maxHelp }) {
  const pw = window.__pw;
  const vis = (el) => !!el && el.getClientRects().length > 0 && (el.checkVisibility?.({ visibilityProperty: true, opacityProperty: true }) ?? true);
  const clean = (s) => String(s ?? '').replace(/\s+/g, ' ').trim().slice(0, 80);
  const key = (href) => {
    try {
      const u = new URL(href, location.href);
      if (u.protocol === 'tel:' || u.protocol === 'mailto:') return `${u.protocol}${decodeURIComponent(u.pathname).replace(/[\s().-]/g, '').toLowerCase()}`;
      if (!/^https?:$/.test(u.protocol)) return null;
      const path = u.pathname.replace(/\/+$/, '') || '/';
      return u.origin === location.origin ? path + u.search : u.origin + path;
    } catch { return null; }
  };
  const nameOf = (el) => {
    const by = (el.getAttribute('aria-labelledby') ?? '').split(/\s+/).filter(Boolean).map((id) => document.getElementById(id)?.innerText ?? '').join(' ');
    return clean(el.getAttribute('aria-label') || by || el.innerText || el.getAttribute('title') || el.querySelector('img[alt]')?.alt || el.querySelector('svg title')?.textContent || '');
  };
  const iconOf = (el) => {
    const use = el.querySelector('use');
    const ref = use?.getAttribute('href') || use?.getAttribute('xlink:href');
    if (ref) return `icon:${ref.split('#').pop()}`;
    const i = el.querySelector('i[class], span[class*=icon], span[class*=fa-]');
    const cls = i ? [...i.classList].filter((c) => /icon|^fa-|material/.test(c) && !/^fa-(solid|regular|light|brands)$|^fa[srlb]?$/.test(c)).sort().join('.') : '';
    return cls ? `icon:${cls}` : null;
  };
  const REPEATED = 'header, [role=banner], nav, [role=navigation], footer, [role=contentinfo], aside, [role=complementary]';
  const inMain = (el) => !!el.closest('main, [role=main]');
  const breadcrumbSel = 'nav[aria-label*=breadcrumb i], [aria-label*=breadcrumb i], .breadcrumb, .breadcrumbs, [itemtype*=BreadcrumbList]';
  const region = (el) => {
    if (el.closest('header, [role=banner]')) return 'header';
    if (el.closest('footer, [role=contentinfo]')) return 'footer';
    if (el.closest('nav, [role=navigation]')) return 'nav';
    if (el.closest('aside, [role=complementary]')) return 'aside';
    if (inMain(el)) return 'main';
    return 'other';
  };

  // Navigation: links in header and nav landmarks outside the main content, in order, each destination once.
  const navBoxes = [...document.querySelectorAll('header, [role=banner], nav, [role=navigation]')]
    .filter((b) => !inMain(b) && !b.matches(breadcrumbSel) && !b.closest(breadcrumbSel) && vis(b));
  const outer = navBoxes.filter((b) => !navBoxes.some((o) => o !== b && o.contains(b)));
  const nav = [];
  const navSeen = new Set();
  for (const box of outer) {
    for (const a of box.querySelectorAll('a[href]')) {
      if (nav.length >= maxNav || a.closest(breadcrumbSel) || !vis(a)) continue;
      const k = key(a.href);
      if (!k || navSeen.has(k)) continue;
      navSeen.add(k);
      nav.push([k, nameOf(a)]);
    }
  }

  // Names of things repeated on every page: links in header, nav, footer and sidebars by destination; icon buttons by icon.
  const names = [];
  const nameSeen = new Set();
  for (const el of document.querySelectorAll('a[href], button, [role=button]')) {
    if (names.length >= maxNames || !vis(el)) continue;
    let k = null;
    if (el.matches('a[href]') && el.closest(REPEATED) && !inMain(el)) k = key(el.href);
    else if (!clean(el.innerText)) k = iconOf(el);
    const n = nameOf(el);
    if (!k || !n || nameSeen.has(`${k}|${n}`)) continue;
    nameSeen.add(`${k}|${n}`);
    names.push({ k, n, s: pw.cssPath(el), h: el.outerHTML.slice(0, 300) });
  }

  // Help: contact and help links, phone and email links, chat widgets, in reading order.
  const help = [];
  const helpSeen = new Set();
  const HELP = /\b(help|contact|support|faqs?|customer (service|care)|live chat|chat with us)\b/i;
  const CHAT = /intercom|zendesk|zopim|drift|livechat|tawk|crisp|hubspot|freshchat|gorgias|tidio|olark|gladly|kustomer/i;
  for (const el of document.querySelectorAll('a[href], iframe, [id], [class]')) {
    if (help.length >= maxHelp) break;
    let k = null;
    if (el.matches('a[href]')) {
      const kk = key(el.href);
      if (kk && (/^(tel|mailto):/.test(kk) || HELP.test(nameOf(el)) || HELP.test(kk))) k = kk;
    } else if ((el.matches('iframe') && CHAT.test(el.src || el.title || '')) || (!el.matches('a, iframe') && CHAT.test(`${el.id} ${el.getAttribute('class')}`) && el.matches('button, [role=button], div[id], iframe') && el.getBoundingClientRect().width < 500)) {
      k = 'chat';
    }
    if (!k || helpSeen.has(k) || !vis(el)) continue;
    helpSeen.add(k);
    help.push({ k, n: k === 'chat' ? 'Chat' : nameOf(el), r: region(el), s: pw.cssPath(el), h: el.outerHTML.slice(0, 300) });
  }

  const ld = [...document.querySelectorAll('script[type="application/ld+json"]')].some((s) => /BreadcrumbList/.test(s.textContent));
  const firstNav = outer[0];
  return {
    lang: (document.documentElement.lang || '').toLowerCase(),
    nav,
    navSel: firstNav ? pw.cssPath(firstNav) : '',
    navHtml: firstNav ? firstNav.outerHTML.slice(0, 300) : '',
    names,
    help,
    search: !!document.querySelector('[role=search], search, input[type=search], form[action*=search i], input[name=q], input[name=search]'),
    sitemap: [...document.querySelectorAll('a[href]')].some((a) => /site ?map/i.test(`${a.getAttribute('href')} ${a.innerText}`)),
    breadcrumb: ld || !!document.querySelector(breadcrumbSel),
    current: !!document.querySelector(`:is(${REPEATED}) [aria-current]:not([aria-current=false])`),
  };
}

/** In the page: the text checks. `english` turns on the ones that need English. */
function textState({ english, max }) {
  const pw = window.__pw;
  const vis = (el) => !!el && el.getClientRects().length > 0 && (el.checkVisibility?.({ visibilityProperty: true, opacityProperty: true }) ?? true);
  const clean = (s) => String(s ?? '').replace(/\s+/g, ' ').trim();
  const words = (s) => clean(s).split(' ').filter((w) => /[\p{L}\p{N}]/u.test(w));
  const root = document.querySelector('main, [role=main]') ?? document.body;
  const BLOCK = 'p, li, dd, dt, td, th, figcaption, blockquote, label, legend';
  const leaf = (el) => !el.querySelector('p, li, dd, blockquote, div, ul, ol, table');
  const out = { sensory: [], headings: [], sections: [], abbr: [], reading: null, images: [], fail: [], review: [] };
  const quote = (s) => `“${clean(s).slice(0, 80)}”`;

  // 1.3.3: instructions that point at colour, shape, position or sound. A short list, to keep the noise down.
  if (english) {
    const SENSORY = [
      /\b(red|green|blue|yellow|orange|purple|pink|grey|gray|round|square|circular|triangular)\s+(button|icon|link|box|arrow|circle|square|tab|bar)s?\b/i,
      /\b(click|tap|press|select|use|choose|find)\b[^.]{0,40}\b(on|in|at) the (left|right|top|bottom)( of the (page|screen))?\b/i,
      /\b(button|link|icon|menu|box|form|panel)s? (on|to) the (left|right)\b/i,
      /\b(the )?(button|link|icon|menu|box|form) (above|below)\b/i,
      /\bwhen you hear\b|\b(after|at) the (beep|tone)\b/i,
    ];
    const seen = new Set();
    for (const el of root.querySelectorAll(`${BLOCK}, h1, h2, h3, h4, h5, h6`)) {
      if (out.sensory.length >= max || !leaf(el) || !vis(el)) continue;
      const t = clean(el.innerText);
      if (t.length < 8 || seen.has(t)) continue;
      const m = SENSORY.map((re) => re.exec(t)).find(Boolean);
      if (!m) continue;
      seen.add(t);
      out.sensory.push(pw.describe(el, `${quote(m[0])} points at how something looks, where it is or how it sounds. Check people who can’t see or hear that can still follow it: name the thing too, such as “the Checkout button”.`));
    }
  }

  // 2.4.6: headings that say nothing, or the same thing twice in a row.
  const GENERIC = /^(heading|title|subtitle|header|label|field|section|text|untitled|new section|lorem ipsum.*|placeholder)\s*\d*$/i;
  const heads = [...document.querySelectorAll('h1, h2, h3, h4, h5, h6, [role=heading]')].filter(vis);
  let prev = null;
  for (const h of heads) {
    if (out.headings.length >= max) break;
    const t = clean(h.innerText || h.querySelector('img[alt]')?.alt || h.getAttribute('aria-label'));
    const level = h.getAttribute('aria-level') || h.tagName.replace(/\D/g, '') || '2';
    if (!t) out.headings.push(pw.describe(h, 'This heading is empty. Give it text that says what the section is about, or remove it.'));
    else if (GENERIC.test(t)) out.headings.push(pw.describe(h, `The heading ${quote(t)} doesn’t say what the section is about.`));
    else if (prev && prev.t.toLowerCase() === t.toLowerCase() && prev.level === level) out.headings.push(pw.describe(h, `This heading repeats the one before it (${quote(t)}). Check each heading tells its section apart.`));
    prev = { t, level };
  }
  // 2.4.6: labels that say nothing, and two fields in one form with the same label.
  const labelOf = (f) => clean(f.labels?.[0]?.innerText || f.getAttribute('aria-label') || (f.getAttribute('aria-labelledby') ?? '').split(/\s+/).map((id) => document.getElementById(id)?.innerText ?? '').join(' ') || f.placeholder || '');
  for (const form of document.querySelectorAll('form, [role=form], [role=search]')) {
    const byLabel = new Map();
    for (const f of form.querySelectorAll('input:not([type=hidden]):not([type=submit]):not([type=button]):not([type=reset]):not([type=image]):not([type=radio]):not([type=checkbox]), select, textarea')) {
      if (!vis(f)) continue;
      const t = labelOf(f);
      if (!t) continue; // axe's label rule covers missing labels
      if (GENERIC.test(t)) out.headings.push(pw.describe(f, `The label ${quote(t)} doesn’t say what to enter.`));
      const k = t.toLowerCase().replace(/[*:]+$/, '').trim();
      if (byLabel.has(k)) out.headings.push(pw.describe(f, `Another field in this form has the same label (${quote(t)}). Check each label says what that field is for.`));
      else byLabel.set(k, f);
    }
  }

  // 2.4.10: more than 400 words in a row with no heading.
  let run = 0;
  for (const el of root.querySelectorAll('h1, h2, h3, h4, h5, h6, [role=heading], p, li, dd, blockquote')) {
    if (out.sections.length >= max) break;
    if (el.matches('h1, h2, h3, h4, h5, h6, [role=heading]')) { run = 0; continue; }
    if (!leaf(el) || !vis(el)) continue;
    run += words(el.innerText).length;
    if (run > 400) {
      out.sections.push(pw.describe(el, 'More than 400 words come before this point with no heading in between. Check whether headings would help people find their way through the text.'));
      run = 0;
    }
  }

  // 3.1.4: short all-capital words with no <abbr title> and no expansion in brackets next to them.
  const expanded = new Set([...document.querySelectorAll('abbr[title]')].map((a) => clean(a.textContent)));
  const COMMON = /^([IVXLCDM]+|X{0,3}S|OK|ID|I|A)$/;
  const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
  const done = new Set();
  for (let n = walker.nextNode(); n && out.abbr.length < max; n = walker.nextNode()) {
    const el = n.parentElement;
    if (!el || el.closest('script, style, noscript, code, pre, kbd, samp, abbr[title], svg, [aria-hidden=true]')) continue;
    const t = n.textContent;
    const caps = t.match(/\b[A-Z]{2,6}\b/g);
    if (!caps) continue;
    const all = words(t);
    if (caps.length >= 3 && caps.length >= all.length / 2) continue; // shouting, not abbreviations
    const block = clean(el.closest(BLOCK)?.innerText ?? el.innerText);
    for (const a of caps) {
      if (done.has(a) || COMMON.test(a) || expanded.has(a)) continue;
      if (new RegExp(`\\(${a}\\)|\\b${a}\\s*\\(`).test(block)) { done.add(a); continue; }
      if (!vis(el)) continue;
      done.add(a);
      out.abbr.push(pw.describe(el, `“${a}” looks like an abbreviation with no expansion on the page. Spell it out the first time, such as “Value Added Tax (VAT)”, or mark it up with <abbr title="…">.`));
      if (out.abbr.length >= max) break;
    }
  }

  // 3.1.5: the Flesch–Kincaid grade of the main text (English).
  if (english) {
    const syllables = (w) => {
      w = w.toLowerCase().replace(/[^a-z]/g, '');
      if (!w) return 0;
      if (w.length <= 3) return 1;
      w = w.replace(/(?:[^laeiouy]es|ed|[^laeiouy]e)$/, '').replace(/^y/, '');
      return Math.max(1, (w.match(/[aeiouy]{1,2}/g) ?? []).length);
    };
    let ws = 0;
    let ss = 0;
    let sy = 0;
    for (const el of root.querySelectorAll('p, li, dd, blockquote')) {
      if (!leaf(el) || !vis(el)) continue;
      const t = clean(el.innerText);
      const w = words(t).filter((x) => /[a-z]/i.test(x));
      if (w.length < 6) continue;
      ws += w.length;
      ss += Math.max(1, (t.match(/[.!?]+(\s|$)/g) ?? []).length);
      sy += w.reduce((n, x) => n + syllables(x), 0);
    }
    if (ws >= 150) {
      const grade = 0.39 * (ws / ss) + 11.8 * (sy / ws) - 15.59;
      out.reading = { grade: Math.round(grade * 10) / 10, words: ws };
      if (grade > 9) out.reading.node = pw.describe(root, `The main text reads at about US school grade ${Math.round(grade)} (Flesch–Kincaid, over ${ws} words), above lower secondary level. Check whether a summary, a simpler version, or pictures and examples would help.`);
    }
  }

  // 1.4.5, 1.4.9: big images and banners whose text alternative reads like copy.
  const COPY = /[%£$€]|\b(sale|off|free|save|offer|discount|only|now|today|new in|shop now)\b/i;
  for (const img of document.querySelectorAll('img[alt], input[type=image][alt]')) {
    if (out.images.length >= max) break;
    const alt = clean(img.alt);
    if (words(alt).length <= 4 || !COPY.test(alt) || img.getBoundingClientRect().width < 300 || !vis(img)) continue;
    out.images.push(pw.describe(img, `This image’s text alternative reads like copy (${quote(alt)}), so the picture probably has text in it. Use real text over the image where you can.`));
  }
  for (const el of document.querySelectorAll('[aria-label], [role=img]')) {
    if (out.images.length >= max) break;
    const label = clean(el.getAttribute('aria-label'));
    if (words(label).length <= 4 || !COPY.test(label) || clean(el.innerText) || getComputedStyle(el).backgroundImage === 'none' || !vis(el)) continue;
    out.images.push(pw.describe(el, `This banner is a background picture with a label that reads like copy (${quote(label)}). Use real text over the picture where you can.`));
  }

  // 1.4.8: justified paragraphs and tight line spacing (failures), long lines (to check).
  for (const p of root.querySelectorAll('p')) {
    if (out.fail.length + out.review.length >= max * 2) break;
    const t = clean(p.innerText);
    if (words(t).length < 20 || !vis(p)) continue;
    const s = getComputedStyle(p);
    const size = parseFloat(s.fontSize) || 16;
    const lh = s.lineHeight === 'normal' ? size * 1.2 : parseFloat(s.lineHeight);
    const why = [];
    if (s.textAlign === 'justify') why.push('is justified, which leaves uneven gaps between words');
    if (lh / size < 1.49) why.push(`has line spacing of ${Math.round((lh / size) * 100) / 100} (at least 1.5 is needed)`);
    if (why.length) { out.fail.push(pw.describe(p, `This paragraph ${why.join(' and ')}.`)); continue; }
    const range = document.createRange();
    range.selectNodeContents(p);
    const lines = new Set([...range.getClientRects()].map((r) => Math.round(r.top))).size;
    if (lines >= 3 && t.length / lines > 80) out.review.push(pw.describe(p, `Lines here are about ${Math.round(t.length / lines)} characters long. Check people can make them 80 or fewer (CSS max-width around 70ch) without scrolling sideways.`));
  }
  return out;
}
/* c8 ignore stop */

/** The cross-page summary into `results.signals.page`. */
export async function pageSummary(page, results) {
  await page.evaluate(installHelpers);
  const s = await page.evaluate(pageSignals, { maxNav: MAX_NAV, maxNames: MAX_NAMES, maxHelp: MAX_HELP });
  results.signals = { ...results.signals, page: s };
}

/** English, by the page's lang (en, en-GB, en-US…). No lang: not English, so the English-only checks don't run. */
export const isEnglish = (lang) => /^en(-|$)/i.test(String(lang ?? '').trim());

/** The text checks. The English-only ones record no outcome on other pages, logged in signals. */
export async function textChecks(page, results) {
  await page.evaluate(installHelpers);
  const lang = results.signals?.page?.lang ?? await page.evaluate(() => (document.documentElement.lang || '').toLowerCase());
  const english = isEnglish(lang);
  const t = await page.evaluate(textState, { english, max: MAX_FOUND });
  if (english) {
    place(results, 'pw-sensory', { review: dedupe(t.sensory) });
    place(results, 'pw-reading', { review: t.reading?.node ? [t.reading.node] : [] });
    results.signals = { ...results.signals, reading: t.reading ? { grade: t.reading.grade, words: t.reading.words } : null };
  } else {
    results.signals = { ...results.signals, notChecked: { 'pw-sensory': 'page isn’t in English', 'pw-reading': 'page isn’t in English' } };
  }
  place(results, 'pw-headings', { review: dedupe(t.headings) });
  place(results, 'pw-section-headings', { review: dedupe(t.sections) });
  place(results, 'pw-abbreviations', { review: dedupe(t.abbr) });
  place(results, 'pw-images-of-text', { review: dedupe(t.images) });
  // Passing 1.4.8 needs more than this (colours people can choose, resizing without scrolling sideways): never a pass.
  place(results, 'pw-visual-presentation', { fail: dedupe(t.fail), review: dedupe(t.review), pass: false });
}
