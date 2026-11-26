// Checks axe can't do, run in the same page after axe: a keyboard walk with
// Tab (focus visible, focus hidden behind sticky bars, keyboard traps), reflow
// at 320 CSS pixels, and text spacing. Plus page states (a menu opened, the
// cookie banner answered) and cropped screenshots of failing elements.
//
// Each check returns results shaped like axe's (rules with nodes), so the
// rows, fingerprints, grading and coverage treat them like any other rule.
// They are heuristics: each says so in its help text, and when unsure the
// result is "needs a check" (incomplete), never a failure.

export const HELP_URL = 'https://www.w3.org/WAI/WCAG22/Understanding/';

/**
 * Our rules. `kind` is how much a rule can say:
 *  - judge: can fail, and passes when it finds nothing (reliable on its own);
 *  - hint: only ever "needs a check", pointing at elements. Finding nothing records
 *    no outcome (listed as "looked"), never a pass, so its criterion still needs a person;
 *  - presence: decides whether criteria apply at all: not applicable when the thing
 *    isn't on the page, needs a check when it is.
 */
export const CUSTOM_RULES = {
  'pw-focus-visible': { kind: 'judge', tags: ['wcag2aa', 'wcag247'], impact: 'serious', help: 'Keyboard focus must be visible (PerfWatch check: nothing changed when the element got focus)', url: 'focus-visible' },
  'pw-focus-obscured': { kind: 'judge', tags: ['wcag22aa', 'wcag2411'], impact: 'moderate', help: 'Focused elements must not be hidden behind sticky headers, footers or banners (PerfWatch check)', url: 'focus-not-obscured-minimum' },
  'pw-keyboard-trap': { kind: 'judge', tags: ['wcag2a', 'wcag212'], impact: 'critical', help: 'Keyboard focus must be able to move away from every element (PerfWatch check: Tab stayed put)', url: 'no-keyboard-trap' },
  'pw-reflow': { kind: 'judge', tags: ['wcag21aa', 'wcag1410'], impact: 'serious', help: 'Content must fit 320 CSS pixels wide without scrolling sideways (PerfWatch check)', url: 'reflow' },
  'pw-text-spacing': { kind: 'judge', tags: ['wcag21aa', 'wcag1412'], impact: 'moderate', help: 'Text must not be cut off when people increase line, letter and word spacing (PerfWatch check)', url: 'text-spacing' },
  'pw-status-messages': { kind: 'hint', tags: ['wcag21aa', 'wcag413'], impact: 'moderate', help: 'Status messages must be announced without moving focus (PerfWatch check: messages, basket counts and text that appeared outside a live region)', url: 'status-messages' },
  'pw-hover-content': { kind: 'judge', tags: ['wcag21aa', 'wcag1413'], impact: 'serious', help: 'Content shown on hover or focus must close with Escape, stay while the pointer is over it, and not vanish by itself (PerfWatch check)', url: 'content-on-hover-or-focus' },
  'pw-on-focus': { kind: 'judge', tags: ['wcag2a', 'wcag321'], impact: 'serious', help: 'Moving keyboard focus to an element must not load a page, open a window or move focus somewhere else (PerfWatch check)', url: 'on-focus' },
  'pw-on-input': { kind: 'judge', tags: ['wcag2a', 'wcag322'], impact: 'serious', help: 'Changing a select, checkbox or radio button must not load a page or submit a form by itself (PerfWatch check: requests blocked, nothing sent)', url: 'on-input' },
  'pw-orientation': { kind: 'judge', tags: ['wcag21aa', 'wcag134'], impact: 'serious', help: 'Content must work in both portrait and landscape (PerfWatch check: the phone screen turned sideways and back)', url: 'orientation' },
  'pw-target-size-enhanced': { kind: 'judge', tags: ['wcag21aaa', 'wcag255'], impact: 'minor', help: 'Controls should be at least 44 by 44 CSS pixels (PerfWatch check; links in a sentence and controls the browser draws are exempt)', url: 'target-size-enhanced' },
  'pw-focus-obscured-enhanced': { kind: 'judge', tags: ['wcag22aaa', 'wcag2412'], impact: 'minor', help: 'Focused elements should not be even partly hidden behind sticky headers, footers or banners (PerfWatch check)', url: 'focus-not-obscured-enhanced' },
  'pw-reduced-motion': { kind: 'judge', tags: ['wcag21aaa', 'wcag233'], impact: 'moderate', help: 'Motion started by scrolling must stop when people ask for reduced motion (PerfWatch check: the page scrolled with and without the setting)', url: 'animation-from-interactions' },
  'pw-auth': { kind: 'judge', tags: ['wcag22aa', 'wcag338', 'wcag22aaa', 'wcag339'], impact: 'serious', help: 'Signing in must not depend on remembering or retyping: allow pasting and password managers, and offer a way past puzzles (PerfWatch check)', url: 'accessible-authentication-minimum' },
  'pw-media': { kind: 'presence', tags: ['wcag2a', 'wcag121', 'wcag122', 'wcag123', 'wcag2aa', 'wcag124', 'wcag125', 'wcag2aaa', 'wcag126', 'wcag127', 'wcag128', 'wcag129', 'wcag142', 'wcag147'], impact: 'moderate', help: 'Video and audio need captions, transcripts or audio description, and sound that plays by itself needs a way to stop it (PerfWatch check: lists each player for a person to check)', url: 'captions-prerecorded' },
};

export const MAX_TABS = 60;
export const MAX_SHOTS = 10;
const MAX_NODES = 25;

/** An axe-shaped rule from our check. kind: violations | incomplete | passes | inapplicable. */
export function rule(id, nodes = [], summary = '') {
  const r = CUSTOM_RULES[id];
  return {
    id, impact: r.impact, tags: r.tags, help: r.help, helpUrl: HELP_URL + r.url,
    nodes: nodes.slice(0, MAX_NODES).map((n) => ({ impact: r.impact, failureSummary: n.why ?? summary, ...n })),
  };
}

/**
 * Sort our findings into axe's lists: failures, needs a check, passed, or not
 * applicable, by the rule's kind. With nothing found: a judge rule passes (or
 * is not applicable when there was nothing to test); a hint rule records no
 * outcome, only that it looked; a presence rule is not applicable. `pass:
 * false` stops a judge rule passing when it found nothing to test against.
 */
export function place(results, id, { fail = [], review = [], tested = true, pass = true }) {
  const { kind = 'judge', tags } = CUSTOM_RULES[id];
  if (fail.length) results.violations.push(rule(id, fail));
  if (review.length) results.incomplete.push(rule(id, review));
  if (fail.length || review.length) return;
  if (kind === 'hint' || (kind === 'judge' && tested && !pass)) (results.looked ??= []).push({ id, tags, impact: null });
  else if (kind === 'presence' || !tested) results.inapplicable.push({ id, tags, impact: null });
  else results.passes.push({ id, tags, impact: null });
}

/**
 * Nodes found in a page state (menu open, cookie banner answered) that the
 * page as loaded didn't have, marked with the state, merged into results.
 */
export function mergeState(results, stateResults, state) {
  const seen = new Set();
  for (const list of [results.violations, results.incomplete]) {
    for (const r of list) for (const n of r.nodes) seen.add(`${r.id}|${JSON.stringify(n.target)}`);
  }
  let added = 0;
  for (const key of ['violations', 'incomplete']) {
    for (const r of stateResults[key] ?? []) {
      const fresh = r.nodes.filter((n) => !seen.has(`${r.id}|${JSON.stringify(n.target)}`)).map((n) => ({ ...n, state }));
      if (!fresh.length) continue;
      added += fresh.length;
      const existing = results[key].find((x) => x.id === r.id);
      if (existing) existing.nodes.push(...fresh);
      else results[key].push({ ...r, nodes: fresh });
    }
  }
  // A rule that only failed in the state is a failure, not a pass.
  const failing = new Set(results.violations.map((r) => r.id));
  results.passes = results.passes.filter((r) => !failing.has(r.id));
  return added;
}

/* c8 ignore start */
// ---- In the page. Each function is sent to the browser on its own, so helpers live inside. ----

/** Installs window.__pw: describing elements, a CSS path, and the focus state. */
export function installHelpers() {
  if (window.__pw) return;
  const cssPath = (el) => {
    if (!(el instanceof Element)) return '';
    if (el.id && !/\d/.test(el.id) && document.querySelectorAll(`#${CSS.escape(el.id)}`).length === 1) return `#${CSS.escape(el.id)}`;
    const parts = [];
    for (let e = el; e && e.nodeType === 1 && e !== document.documentElement && parts.length < 5; e = e.parentElement) {
      let p = e.tagName.toLowerCase();
      if (e.id && !/\d/.test(e.id)) { parts.unshift(`#${CSS.escape(e.id)}`); break; }
      const cls = [...e.classList].filter((c) => !/\d{3,}|__|^css-|^sc-/.test(c)).slice(0, 2);
      if (cls.length) p += cls.map((c) => `.${CSS.escape(c)}`).join('');
      const sib = e.parentElement ? [...e.parentElement.children].filter((s) => s.tagName === e.tagName) : [];
      if (sib.length > 1) p += `:nth-of-type(${sib.indexOf(e) + 1})`;
      parts.unshift(p);
    }
    return parts.join(' > ');
  };
  const structure = (el) => {
    if (!el) return '';
    const up = [];
    for (let p = el.parentElement; p && up.length < 3; p = p.parentElement) up.push(p.tagName.toLowerCase());
    const attrs = [...el.attributes].map((a) => a.name).filter((n) => n !== 'style').sort();
    return [el.tagName.toLowerCase(), el.getAttribute('role') ?? '', up.join('<'), attrs.join(',')].join('|');
  };
  const describe = (el, why) => ({ target: [cssPath(el)], html: el.outerHTML.slice(0, 400), structure: structure(el), why });
  const look = (el, pseudo) => {
    const s = getComputedStyle(el, pseudo);
    return [s.outlineStyle === 'none' || parseFloat(s.outlineWidth) === 0 ? '' : `${s.outlineStyle} ${s.outlineWidth} ${s.outlineColor}`,
      s.boxShadow, `${s.borderTopColor} ${s.borderBottomColor} ${s.borderTopWidth} ${s.borderBottomWidth}`, s.backgroundColor, s.color,
      s.textDecorationLine, s.opacity, s.transform, pseudo ? s.content : ''].join('|');
  };
  const lookAll = (el) => [el, el.parentElement, el.firstElementChild].filter(Boolean)
    .map((e) => look(e) + look(e, '::before') + look(e, '::after')).join('#');
  const deepActive = () => {
    let a = document.activeElement;
    while (a?.shadowRoot?.activeElement) a = a.shadowRoot.activeElement;
    return a;
  };
  window.__pw = { cssPath, structure, describe, lookAll, deepActive, before: new WeakMap() };
}

/** The styles of every focusable element before anything is focused. */
function snapshotFocusables() {
  const sel = 'a[href], button, input:not([type=hidden]), select, textarea, summary, [tabindex]:not([tabindex="-1"]), [contenteditable="true"], iframe';
  document.activeElement?.blur?.();
  let n = 0;
  for (const el of document.querySelectorAll(sel)) {
    window.__pw.before.set(el, window.__pw.lookAll(el));
    n++;
  }
  window.scrollTo(0, 0);
  return n;
}

/** After a Tab press: what has focus, whether it looks any different, and whether it's covered. */
function focusState() {
  const pw = window.__pw;
  const el = pw.deepActive();
  if (!el || el === document.body || el === document.documentElement) return { end: true };
  const r = el.getBoundingClientRect();
  const visible = r.width > 0 && r.height > 0 && r.bottom > 0 && r.right > 0 && r.top < innerHeight && r.left < innerWidth;
  const before = pw.before.get(el);
  const changed = before === undefined ? true : before !== pw.lookAll(el);
  // Covered: every sample point inside the element hits something else that's fixed or sticky.
  // Partly covered (2.4.12): any sample point does.
  let covered = false;
  let partly = false;
  if (visible) {
    const pts = [[0.5, 0.5], [0.15, 0.15], [0.85, 0.15], [0.15, 0.85], [0.85, 0.85], [0.5, 0.1], [0.5, 0.9], [0.1, 0.5], [0.9, 0.5]].map(([x, y]) => [r.left + r.width * x, r.top + r.height * y]);
    const hits = pts.map(([x, y]) => {
      if (x < 0 || y < 0 || x >= innerWidth || y >= innerHeight) return false;
      const hit = document.elementFromPoint(x, y);
      if (!hit || hit === el || el.contains(hit) || hit.contains(el)) return false;
      for (let p = hit; p; p = p.parentElement) {
        const pos = getComputedStyle(p).position;
        if (pos === 'fixed' || pos === 'sticky') return true;
      }
      return false;
    });
    covered = hits.slice(0, 5).every(Boolean);
    partly = hits.some(Boolean);
  }
  return { end: false, opened: window.__pwOpened?.length ?? 0, key: pw.cssPath(el) + '|' + el.outerHTML.length, iframe: el.tagName === 'IFRAME', node: pw.describe(el), changed, visible, covered, partly };
}

/** Records focus moving in the page, so a Tab press that ends up somewhere else (or nowhere) shows. */
function focusLog(on) {
  const pw = window.__pw;
  if (!on) { pw.focusOff?.(); return null; }
  pw.focusEvents = [];
  const rec = (type) => (e) => pw.focusEvents.push({ type, path: e.target instanceof Element ? pw.cssPath(e.target) : '', to: e.relatedTarget instanceof Element ? pw.cssPath(e.relatedTarget) : '' });
  const fin = rec('in');
  const fout = rec('out');
  document.addEventListener('focusin', fin, true);
  document.addEventListener('focusout', fout, true);
  pw.focusOff = () => { document.removeEventListener('focusin', fin, true); document.removeEventListener('focusout', fout, true); };
  return null;
}

/** The focus events since the last call, and whether `a` contains `b` (both CSS paths). */
function takeFocusEvents() {
  const pw = window.__pw;
  const ev = pw.focusEvents ?? [];
  pw.focusEvents = [];
  const ins = ev.filter((e) => e.type === 'in');
  // Focus moved by itself: a second element got focus after the one Tab moved to, and isn't inside it (a widget passing focus to its active child is fine).
  let moved = null;
  if (ins.length >= 2) {
    const first = document.querySelector(ins[0].path);
    const last = document.querySelector(ins.at(-1).path);
    if (first && last && first !== last && !first.contains(last)) moved = { from: ins[0].path, to: ins.at(-1).path };
  }
  // Blurred itself: focus went in, then out to nothing, with no Tab in between.
  const lastIn = ins.at(-1);
  const blurred = lastIn && ev.at(-1)?.type === 'out' && ev.at(-1).path === lastIn.path && !ev.at(-1).to ? lastIn.path : null;
  return { moved, blurred };
}

function describePath(path, why) {
  const el = path ? document.querySelector(path) : null;
  return el ? window.__pw.describe(el, why) : null;
}

/** Text that is cut off now but wasn't when `mark` was true: an overflow:hidden box too small for its text. */
function clippedText(mark) {
  const out = [];
  const boxes = new Set();
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, { acceptNode: (t) => (t.nodeValue.trim().length > 2 ? 1 : 3) });
  for (let t = walker.nextNode(), i = 0; t && i < 4000; t = walker.nextNode(), i++) {
    let e = t.parentElement;
    for (let d = 0; e && d < 5 && e !== document.body; d++, e = e.parentElement) {
      const s = getComputedStyle(e);
      if ((s.overflowX === 'hidden' || s.overflowX === 'clip' || s.overflowY === 'hidden' || s.overflowY === 'clip') && s.display !== 'none') {
        boxes.add(e);
        break;
      }
    }
  }
  for (const b of boxes) {
    const r = b.getBoundingClientRect();
    if (r.width === 0 || r.height === 0 || r.height > innerHeight * 3) continue;
    const s = getComputedStyle(b);
    const cut = ((s.overflowY === 'hidden' || s.overflowY === 'clip') && b.scrollHeight > b.clientHeight + 2)
      || ((s.overflowX === 'hidden' || s.overflowX === 'clip') && b.scrollWidth > b.clientWidth + 2 && s.whiteSpace !== 'normal');
    if (mark) { if (cut) b.dataset.pwClipped = '1'; continue; }
    if (cut && !b.dataset.pwClipped) out.push(window.__pw.describe(b, 'With more line, letter and word spacing, this box cuts off its text.'));
  }
  if (!mark) for (const e of document.querySelectorAll('[data-pw-clipped]')) delete e.dataset.pwClipped;
  return out;
}

function spacingOn(on) {
  let st = document.getElementById('__pw_spacing');
  if (!on) { st?.remove(); return; }
  st = document.createElement('style');
  st.id = '__pw_spacing';
  st.textContent = '* { line-height: 1.5 !important; letter-spacing: 0.12em !important; word-spacing: 0.16em !important; } p { margin-bottom: 2em !important; }';
  document.head.appendChild(st);
}

/** At 320 px: does the page scroll sideways, and which elements stick out (not counting ones inside a scrolling box). */
function reflowState() {
  const vw = document.documentElement.clientWidth;
  const scrolls = document.documentElement.scrollWidth > vw + 2;
  const out = [];
  const review = [];
  const all = document.body.querySelectorAll('*');
  for (let i = 0; i < all.length && out.length + review.length < 40; i++) {
    const el = all[i];
    const r = el.getBoundingClientRect();
    if (r.width === 0 || r.height === 0 || r.right <= vw + 2 || r.left >= vw) continue;
    const s = getComputedStyle(el);
    if (s.visibility === 'hidden' || s.position === 'fixed' || el.closest('[aria-hidden="true"]')) continue;
    // Only the outermost element that sticks out; its children follow it.
    let parentOut = false;
    let inScroller = false;
    for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) {
      const ps = getComputedStyle(p);
      if (ps.overflowX === 'auto' || ps.overflowX === 'scroll') { inScroller = true; break; }
      if (p.getBoundingClientRect().right > vw + 2) { parentOut = true; break; }
    }
    if (parentOut || inScroller) continue;
    // Tables, maps, diagrams, code and media may need two-dimensional scrolling: a person decides.
    const exempt = el.matches('table, pre, code, canvas, svg, video, iframe, img, map, [role=grid], [role=img]');
    (exempt || !scrolls ? review : out).push(window.__pw.describe(el, `This sticks out ${Math.round(r.right - vw)}px past a 320px-wide screen${scrolls ? ', so the page scrolls sideways' : ''}.`));
  }
  return { scrolls, fail: out, review };
}

/** Menu toggles in the header or navigation that are closed: safe to open (no forms, no links). */
function menuToggles() {
  const pw = window.__pw;
  const found = [];
  for (const b of document.querySelectorAll('header button[aria-expanded="false"], nav button[aria-expanded="false"], [role=banner] button[aria-expanded="false"], [role=navigation] button[aria-expanded="false"], button[aria-controls][aria-expanded="false"][aria-haspopup]')) {
    const r = b.getBoundingClientRect();
    if (r.width === 0 || r.height === 0 || b.closest('form') || b.disabled) continue;
    found.push(pw.cssPath(b));
    if (found.length >= 2) break;
  }
  return found;
}

/** Click a toggle by path; whether it opened. */
function clickToggle(path) {
  const b = document.querySelector(path);
  if (!b) return false;
  b.click();
  return true;
}

/** The cookie banner's most private answer (reject or necessary only), clicked if found. */
function answerCookieBanner() {
  const known = ['#onetrust-reject-all-handler', '#CybotCookiebotDialogBodyButtonDecline', '.cky-btn-reject', '#truste-consent-required',
    'button[data-cookiefirst-action="reject"]', '.cc-deny', '#didomi-notice-disagree-button', '.qc-cmp2-summary-buttons button[mode="secondary"]'];
  for (const s of known) {
    const b = document.querySelector(s);
    if (b && b.getBoundingClientRect().width > 0) { b.click(); return s; }
  }
  for (const b of document.querySelectorAll('[id*=cookie i] button, [class*=cookie i] button, [id*=consent i] button, [class*=consent i] button, [id*=gdpr i] button')) {
    if (/^(reject( all)?|decline( all)?|(only |use )?(strictly )?necessary( cookies)?( only)?|essential( cookies)? only|deny)$/i.test(b.textContent.trim()) && b.getBoundingClientRect().width > 0) {
      b.click();
      return 'text';
    }
  }
  return null;
}

/** Where an element is, scrolled into view and outlined for a screenshot. */
function framed(target, on) {
  let root = document;
  let el = null;
  for (const part of target ?? []) {
    if (Array.isArray(part)) return null;
    el = root.querySelector(part);
    if (!el) return null;
    if (el.tagName === 'IFRAME') return null; // inside a frame: no reliable picture
    root = el.shadowRoot ?? el;
  }
  if (!el) return null;
  if (!on) { el.style.removeProperty('outline'); el.style.removeProperty('outline-offset'); return null; }
  el.scrollIntoView({ block: 'center', inline: 'center' });
  el.style.setProperty('outline', '3px solid #e11d48', 'important');
  el.style.setProperty('outline-offset', '2px', 'important');
  const r = el.getBoundingClientRect();
  return r.width && r.height ? { x: r.left, y: r.top, width: r.width, height: r.height, vw: innerWidth, vh: innerHeight } : null;
}
/* c8 ignore stop */

// ---- From Node, driving the page ----

const pause = (ms) => new Promise((r) => setTimeout(r, ms));

/**
 * Tab through the page: focus visible (2.4.7), not hidden (2.4.11) or partly
 * hidden (2.4.12), no trap (2.1.2), and nothing happening on focus alone
 * (3.2.1). Runs inside guarded(), so a focus that would load a page is
 * stopped and noted instead.
 */
export async function keyboardWalk(page, results) {
  await page.evaluate(installHelpers);
  const count = await page.evaluate(snapshotFocusables);
  const ids = ['pw-focus-visible', 'pw-focus-obscured', 'pw-focus-obscured-enhanced', 'pw-keyboard-trap', 'pw-on-focus'];
  if (!count) {
    for (const id of ids) place(results, id, { tested: false });
    return;
  }
  const invisible = [];
  const covered = [];
  const partly = [];
  const trapped = [];
  const onFocus = [];
  const seen = new Set();
  const { watch } = await guarded(page, async (w) => {
    await page.evaluate(focusLog, true);
    let last = null;
    let same = 0;
    let tried = 0;
    let opened = 0;
    let windows = 0;
    for (let i = 0; i < Math.min(MAX_TABS, count + 2); i++) {
      await page.keyboard.press('Tab');
      const s = await page.evaluate(focusState);
      const f = await page.evaluate(takeFocusEvents);
      // Something tried to load a page or open a window as focus arrived.
      const nav = w.tried.slice(tried).find((t) => t.type === 'Document');
      tried = w.tried.length;
      const win = w.opened.length > opened || (s.opened ?? 0) > windows;
      opened = w.opened.length;
      windows = s.opened ?? windows;
      if (!s.end && (nav || win)) onFocus.push({ ...s.node, why: nav ? `Focusing this element tried to load ${nav.url.slice(0, 120)} (stopped by the scan).` : 'Focusing this element opened a new window or tab.' });
      if (f.moved && !s.end) {
        const n = await page.evaluate(describePath, f.moved.from, 'When this element got focus, focus moved somewhere else by itself.');
        if (n) onFocus.push(n);
      }
      if (s.end) {
        if (f.blurred) {
          const n = await page.evaluate(describePath, f.blurred, 'This element took focus away from itself as soon as it got it, so keyboard users can\u2019t reach it.');
          if (n) onFocus.push(n);
        }
        break;
      }
      if (s.key === last && !s.iframe) {
        if (++same >= 2) { trapped.push(s.node); break; }
        continue;
      }
      same = 0;
      last = s.key;
      if (seen.has(s.key)) break; // back to the start: walked the whole page
      seen.add(s.key);
      if (!s.visible) continue; // skip links and the like are off screen until focused; covered elsewhere
      if (!s.changed) invisible.push({ ...s.node, why: 'Nothing about this element (or its parent) looked different with keyboard focus on it.' });
      if (s.covered) covered.push({ ...s.node, why: 'With focus on it, this element was completely behind a fixed or sticky element.' });
      else if (s.partly) partly.push({ ...s.node, why: 'With focus on it, part of this element was behind a fixed or sticky element.' });
    }
    await page.evaluate(focusLog, false);
  });
  const tested = seen.size > 0;
  place(results, 'pw-focus-visible', { fail: invisible, tested });
  place(results, 'pw-focus-obscured', { fail: covered, tested });
  // Fully hidden is partly hidden too.
  place(results, 'pw-focus-obscured-enhanced', { fail: [...covered, ...partly], tested });
  place(results, 'pw-keyboard-trap', { fail: trapped, tested });
  place(results, 'pw-on-focus', { fail: dedupe(onFocus), tested: tested || onFocus.length > 0 });
  results.signals = { ...results.signals, focusBlocked: watch.tried.length };
  await page.evaluate(() => document.activeElement?.blur?.());
}

/** One node per element. */
export function dedupe(nodes) {
  const seen = new Set();
  return nodes.filter((n) => {
    const k = JSON.stringify(n.target);
    if (seen.has(k)) return false;
    seen.add(k);
    return true;
  });
}

/** Stop anything opening a new window: window.open, and links or forms with a target. */
function windowTrap(on) {
  const t = window.__pwTrap;
  if (!on) {
    if (t) {
      window.open = t.open;
      document.removeEventListener('click', t.click, true);
      document.removeEventListener('submit', t.submit, true);
      window.__pwTrap = null;
    }
    return null;
  }
  if (t) return null;
  const opened = (window.__pwOpened = []);
  const away = (target) => target && !['_self', '_parent', '_top', ''].includes(target.toLowerCase());
  const trap = { open: window.open };
  window.open = function open(url) { opened.push(String(url ?? '')); return null; };
  trap.click = (e) => {
    const a = e.target instanceof Element ? e.target.closest('a[href], area[href]') : null;
    if (a && away(a.getAttribute('target'))) { opened.push(a.href); e.preventDefault(); }
  };
  trap.submit = (e) => {
    if (away(e.target?.getAttribute?.('target'))) { opened.push(e.target.action); e.preventDefault(); }
  };
  document.addEventListener('click', trap.click, true);
  document.addEventListener('submit', trap.submit, true);
  window.__pwTrap = trap;
  return null;
}

/** Static files a page may fetch while we act on it: stylesheets, scripts, fonts, images, media. */
const STATIC = new Set(['Stylesheet', 'Script', 'Font', 'Image', 'Media', 'Manifest', 'TextTrack']);

/**
 * Run `fn` with every request it starts blocked, except GETs for static
 * files, so nothing we do to a page (changing a select, pressing Tab) can
 * send anything to the site or load another page. Navigations are aborted
 * (the page stays put); new windows are closed. `fn` gets a live `watch`
 * ({ tried, opened }) to see what was stopped as it goes.
 */
export async function guarded(page, fn) {
  const cdp = await page.createCDPSession();
  const watch = { tried: [], opened: [] };
  cdp.on('Fetch.requestPaused', (e) => {
    const { method, url } = e.request;
    if (method === 'GET' && STATIC.has(e.resourceType)) {
      cdp.send('Fetch.continueRequest', { requestId: e.requestId }).catch(() => {});
      return;
    }
    watch.tried.push({ method, type: e.resourceType, url });
    cdp.send('Fetch.failRequest', { requestId: e.requestId, errorReason: e.resourceType === 'Document' ? 'Aborted' : 'BlockedByClient' }).catch(() => {});
  });
  const self = page.target();
  const onTarget = async (t) => {
    if (t.opener() !== self) return;
    watch.opened.push(t.url());
    try { await (await t.page())?.close(); } catch {}
  };
  const browser = page.browser();
  browser.on('targetcreated', onTarget);
  const before = page.url();
  let result;
  try {
    await cdp.send('Fetch.enable', { patterns: [{ urlPattern: '*', requestStage: 'Request' }] });
    // A new tab or window is its own page, out of reach of this one's blocking: stop links and
    // forms that open one, and window.open, in the page itself (closing it afterwards is too late).
    await page.evaluate(windowTrap, true).catch(() => {});
    result = await fn(watch);
  } finally {
    watch.opened.push(...(await page.evaluate(() => window.__pwOpened ?? []).catch(() => [])));
    await page.evaluate(windowTrap, false).catch(() => {});
    browser.off('targetcreated', onTarget);
    await cdp.send('Fetch.disable').catch(() => {});
    await cdp.detach().catch(() => {});
  }
  return {
    result, watch,
    navigated: watch.tried.some((t) => t.type === 'Document') || page.url() !== before,
    posted: watch.tried.some((t) => t.method !== 'GET'),
  };
}

/**
 * Event listeners on the window (no selector) or on the elements a selector
 * matches (at most `max`, since asking is slow), over the DevTools protocol:
 * [{ path, types }] with each element's CSS path and the event types it
 * listens for. Listeners added to a parent (delegated) aren't the element's.
 */
export async function listeners(page, selector = null, { max = 300 } = {}) {
  await page.evaluate(installHelpers);
  const cdp = await page.createCDPSession();
  try {
    const types = async (objectId) => [...new Set((await cdp.send('DOMDebugger.getEventListeners', { objectId, depth: 0 })).listeners.map((l) => l.type))].sort();
    if (!selector) {
      const { result } = await cdp.send('Runtime.evaluate', { expression: 'window' });
      return [{ path: 'window', types: await types(result.objectId) }];
    }
    const { result } = await cdp.send('Runtime.evaluate', { expression: `Array.from(document.querySelectorAll(${JSON.stringify(selector)})).slice(0, ${Number(max)})` });
    const { result: props } = await cdp.send('Runtime.getProperties', { objectId: result.objectId, ownProperties: true });
    const out = [];
    for (const p of props) {
      if (!/^\d+$/.test(p.name) || !p.value?.objectId) continue;
      const t = await types(p.value.objectId);
      if (!t.length) continue;
      const { result: path } = await cdp.send('Runtime.callFunctionOn', { objectId: p.value.objectId, functionDeclaration: 'function () { return window.__pw.cssPath(this); }', returnByValue: true });
      out.push({ path: path.value, types: t });
    }
    return out;
  } finally {
    await cdp.detach().catch(() => {});
  }
}

/** Text spacing (1.4.12): set WCAG's spacing and look for text that's newly cut off. */
export async function textSpacing(page, results) {
  await page.evaluate(installHelpers);
  await page.evaluate(clippedText, true);
  await page.evaluate(spacingOn, true);
  await pause(300);
  const cut = await page.evaluate(clippedText, false);
  await page.evaluate(spacingOn, false);
  place(results, 'pw-text-spacing', { fail: cut });
}

/** Reflow (1.4.10) at 320 CSS pixels wide. Changes the viewport, so it runs last. */
export async function reflow(page, results) {
  await page.setViewport({ width: 320, height: 640, deviceScaleFactor: 2, isMobile: true, hasTouch: true });
  await pause(600);
  await page.evaluate(installHelpers);
  const r = await page.evaluate(reflowState);
  place(results, 'pw-reflow', { fail: r.fail, review: r.review });
}

/**
 * Page states: each closed menu toggle in the header opened, then the cookie
 * banner answered (rejecting, the private choice), with axe run again in each.
 * Stops if a click navigates away.
 */
export async function pageStates(page, results, runAxe) {
  await page.evaluate(installHelpers);
  const url = page.url();
  const states = [];
  for (const path of await page.evaluate(menuToggles)) {
    if (!(await page.evaluate(clickToggle, path))) continue;
    await pause(700);
    if (page.url() !== url) return states;
    const n = mergeState(results, await runAxe(), 'menu open');
    states.push({ state: 'menu open', added: n });
    await page.evaluate(clickToggle, path).catch(() => {});
    await pause(300);
  }
  const banner = await page.evaluate(answerCookieBanner);
  if (banner) {
    await pause(900);
    if (page.url() !== url) return states;
    states.push({ state: 'cookie banner answered', added: mergeState(results, await runAxe(), 'cookie banner answered') });
  }
  return states;
}

/** Cropped pictures of the worst failing elements, outlined, as JPEG data URIs. */
export async function screenshots(page, results) {
  const order = { critical: 4, serious: 3, moderate: 2, minor: 1 };
  const picks = [];
  const keys = new Set();
  for (const r of [...results.violations].sort((a, b) => (order[b.impact] ?? 0) - (order[a.impact] ?? 0))) {
    for (const n of r.nodes) {
      const k = `${r.id}|${JSON.stringify(n.target)}`;
      if (keys.has(k) || n.state) continue;
      keys.add(k);
      picks.push({ rule: r.id, node: n });
      if (picks.length >= MAX_SHOTS) break;
    }
    if (picks.length >= MAX_SHOTS) break;
  }
  for (const p of picks) {
    try {
      const box = await page.evaluate(framed, p.node.target, true);
      if (!box) continue;
      const pad = 12;
      const x = Math.max(0, box.x - pad);
      const y = Math.max(0, box.y - pad);
      const clip = { x, y, width: Math.min(box.vw - x, box.width + pad * 2, 900), height: Math.min(box.vh - y, box.height + pad * 2, 500) };
      if (clip.width < 4 || clip.height < 4) continue;
      const data = await page.screenshot({ type: 'jpeg', quality: 60, clip, encoding: 'base64' });
      p.node.shot = `data:image/jpeg;base64,${data}`;
    } catch {
      // A picture is a nice-to-have; the result stands without it.
    } finally {
      await page.evaluate(framed, p.node.target, false).catch(() => {});
    }
  }
}
