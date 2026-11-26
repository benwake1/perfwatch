// Input checks, batch 2: form errors after an empty submit (3.3.1, 3.3.3),
// gestures with no single-pointer way (2.5.1, 2.5.7), acting on pointer down
// (2.5.2), device motion (2.5.4), single-key shortcuts (2.1.4) and the
// contrast of form fields, icons and focus indicators (1.4.11). Focus order
// (2.4.3) is part of the keyboard walk in a11y-checks.js.
//
// Submitting forms and pressing keys run inside guarded(): every request is
// blocked, so nothing is sent. Only forms outside the deny-list are
// submitted, only empty, and the page is reloaded afterwards.
import { dedupe, guarded, installHelpers, listeners, place } from './a11y-checks.js';
import { inputWatch } from './a11y-behaviour.js';

const pause = (ms) => new Promise((r) => setTimeout(r, ms));

/* c8 ignore start */
// ---- In the page ----

/** Forms worth submitting empty: with required fields, all empty, a submit button, and nothing to do with money or accounts. */
function errorForms() {
  const pw = window.__pw;
  if (/checkout|payment|basket|\/cart\b|\/order|account/i.test(location.pathname)) return [];
  const deny = /cart|checkout|basket|order|payment|\bpay\b|account|logout|log-out|signout|login|signin|register|password|delete|remove|cancel|unsubscribe|transfer/i;
  const shown = (e) => e && e.getBoundingClientRect().width > 0 && e.checkVisibility?.({ opacityProperty: true, visibilityProperty: true });
  const out = [];
  for (const f of document.forms) {
    if (out.length >= 3) break;
    if (deny.test(`${f.getAttribute('action') ?? ''} ${f.id} ${f.className} ${f.getAttribute('name') ?? ''}`)) continue;
    if (f.closest('[aria-hidden="true"], [inert], [hidden], [role=dialog], [id*=cookie i], [class*=cookie i]')) continue;
    const required = [...f.querySelectorAll('[required], [aria-required="true"]')].filter(shown);
    if (!required.length) continue;
    // Empty only: never submit anything a person (or the page) has filled in.
    const typed = [...f.querySelectorAll('input, textarea')].some((e) => !['hidden', 'checkbox', 'radio', 'submit', 'button', 'image', 'reset', 'range', 'color'].includes(e.type) && e.value);
    if (typed) continue;
    const btn = f.querySelector('button[type=submit], button:not([type]), input[type=submit], input[type=image]');
    if (!shown(btn) || btn.disabled) continue;
    out.push({ form: pw.cssPath(f), button: pw.cssPath(btn), native: !f.noValidate && !btn.formNoValidate && !f.checkValidity() });
  }
  return out;
}

/** Each element's own text, to see what appears after a submit. */
function markText() {
  const own = (el) => [...el.childNodes].filter((n) => n.nodeType === 3).map((n) => n.textContent).join('').trim();
  const pw = window.__pw;
  pw.textBefore = new WeakMap();
  for (const el of document.body.querySelectorAll('*')) {
    const r = el.getBoundingClientRect();
    pw.textBefore.set(el, r.width > 0 && r.height > 0 ? own(el) : '');
  }
  return null;
}

/** Error messages that appeared since markText, and whether each is tied to its field. */
function newErrors(formPath) {
  const pw = window.__pw;
  const form = document.querySelector(formPath);
  const own = (el) => [...el.childNodes].filter((n) => n.nodeType === 3).map((n) => n.textContent).join('').trim();
  const LIVE = '[aria-live]:not([aria-live="off"]), [role=status], [role=alert], [role=log]';
  const looks = (el, text) => /error|invalid|warning|validation|required/i.test(`${el.id} ${typeof el.className === 'string' ? el.className : ''} ${el.getAttribute('role') ?? ''}`)
    || /required|invalid|error|please|enter|must|missing|valid|incorrect|problem/i.test(text);
  const described = new Set();
  for (const f of document.querySelectorAll('[aria-describedby], [aria-errormessage]')) {
    for (const id of `${f.getAttribute('aria-describedby') ?? ''} ${f.getAttribute('aria-errormessage') ?? ''}`.split(/\s+/)) if (id) described.add(id);
  }
  const found = [];
  for (const el of document.body.querySelectorAll('*')) {
    if (found.length >= 10) break;
    const text = own(el);
    if (!text || text.length > 200 || pw.textBefore?.get(el) === text) continue;
    const r = el.getBoundingClientRect();
    if (!r.width || !r.height || !el.checkVisibility?.({ opacityProperty: true, visibilityProperty: true })) continue;
    if (!looks(el, text)) continue;
    let linked = false;
    for (let e = el, i = 0; e && i < 3; e = e.parentElement, i++) if (e.id && described.has(e.id)) linked = true;
    const live = !!el.closest(LIVE);
    // The field it's about: the nearest field in the same few levels.
    let field = null;
    for (let e = el.parentElement, i = 0; e && i < 3 && !field; e = e.parentElement, i++) {
      field = e.querySelector('[required], [aria-required="true"]') ?? e.querySelector('input:not([type=hidden]), select, textarea');
      if (e === form) break;
    }
    const invalid = field?.getAttribute('aria-invalid') === 'true';
    const generic = text.split(/\s+/).length <= 2 || !/enter|use|like|e\.g\.|example|must|should|at least|between|format|choose|select|include|add|type|fill|provide|check|need/i.test(text);
    found.push({ node: pw.describe(el), text: text.slice(0, 120), tied: linked || live || invalid, generic });
  }
  return found;
}

/** Carousels and galleries, sliders that aren't native, and drag and drop, each with whether there's a button way. */
function gestureCandidates(listenerPaths) {
  const pw = window.__pw;
  const shown = (e) => e && e.getBoundingClientRect().width > 0 && e.checkVisibility?.({ opacityProperty: true, visibilityProperty: true });
  const BIG = /^(MAIN|BODY|HTML|HEADER|FOOTER|NAV|ASIDE|ARTICLE|FORM)$/;
  // Buttons inside the element, or next to it in a small wrapper.
  const near = (el, sel, levels) => {
    if ([...el.querySelectorAll(sel)].some(shown)) return true;
    for (let p = el.parentElement, i = 0; p && i < levels && !BIG.test(p.tagName) && p.children.length <= 6; p = p.parentElement, i++) {
      if ([...p.querySelectorAll(sel)].some((b) => shown(b) && !el.contains(b))) return true;
    }
    return false;
  };
  const out = [];
  const used = new Set();
  const carousels = new Set(document.querySelectorAll('.swiper, .swiper-container, .slick-slider, .splide, .glide, .flickity-enabled, .owl-carousel, .keen-slider, [aria-roledescription=carousel]'));
  for (const p of listenerPaths) {
    const el = document.querySelector(p);
    if (el) carousels.add(el);
  }
  const buttons = 'button, [role=button], a[href], [role=tab], [class*=prev i], [class*=next i], [class*=arrow i], [class*=dot i], [class*=bullet i], [class*=pagination i], [class*=thumb i]';
  for (const el of carousels) {
    if (out.length >= 8 || !shown(el) || [...used].some((u) => u.contains(el))) continue;
    used.add(el);
    if (!near(el, buttons, 2)) out.push(pw.describe(el, 'This carousel or gallery seems to move only by swiping or dragging: no previous and next buttons, dots or thumbnails were found. Add buttons so it works with single clicks and taps (2.5.1, 2.5.7).'));
  }
  const sliders = 'input[type=number], input[type=text], input:not([type]), select, button';
  for (const el of document.querySelectorAll('[role=slider], .noUi-target, .rc-slider, .ui-slider, .irs')) {
    if (out.length >= 12 || !shown(el) || el.matches('input') || [...used].some((u) => u.contains(el))) continue;
    const box = el.closest('.noUi-target, .rc-slider, .ui-slider, .irs') ?? el;
    used.add(box);
    if (!near(box, sliders, 3)) out.push(pw.describe(box, 'This slider is set by dragging, with no number field or buttons next to it. Check it can be set with single clicks or taps too, such as by clicking the track (2.5.7); a price filter usually needs min and max fields.'));
  }
  const drags = new Set();
  for (const el of document.querySelectorAll('[draggable="true"], .ui-sortable > *, .sortable > *, [data-sortable] > *, .gu-container > *')) {
    if (!shown(el) || el.matches('img, a')) continue;
    const list = el.parentElement;
    if (!list || drags.has(list)) continue;
    drags.add(list);
    if (out.length < 15 && !near(list, 'button, [role=button], select', 0)) out.push(pw.describe(list, 'These items are reordered by dragging, with no buttons (move up, move down) to do it another way (2.5.7).'));
  }
  return out;
}

/** Elements that overflow sideways and hide it: possible swipe galleries, marked so their listeners can be asked for. */
function markSwipeAreas(on) {
  for (const el of document.querySelectorAll('[data-pw-swipe]')) el.removeAttribute('data-pw-swipe');
  if (!on) return 0;
  let n = 0;
  for (const el of document.body.querySelectorAll('div, ul, ol, section')) {
    if (n >= 40) break;
    if (el.scrollWidth <= el.clientWidth + 40 || el.clientWidth < 100) continue;
    const ox = getComputedStyle(el).overflowX;
    if (ox !== 'hidden' && ox !== 'clip') continue;
    el.setAttribute('data-pw-swipe', '');
    n++;
  }
  return n;
}

function describePaths(paths, why) {
  return paths.map((p) => document.querySelector(p)).filter(Boolean).map((el) => window.__pw.describe(el, why));
}

/** What a key press might have done: focus, scroll, dialogs and expanded panels. */
function keyState() {
  const pw = window.__pw;
  const a = pw.deepActive();
  const open = [...document.querySelectorAll('[role=dialog], dialog[open], [aria-modal="true"], [aria-expanded="true"]')]
    .filter((e) => e.getBoundingClientRect().width > 0 && e.checkVisibility?.({ visibilityProperty: true })).length;
  return { active: a && a !== document.body && a !== document.documentElement ? pw.cssPath(a) : '', x: scrollX, y: scrollY, open };
}

function keyReset(y) {
  document.activeElement?.blur?.();
  window.scrollTo({ top: y, left: 0, behavior: 'instant' });
  return null;
}

/** Form fields and icon-only controls whose edges or icons are under 3:1 against what's around them. */
function nonTextContrast() {
  const pw = window.__pw;
  /** The best edge contrast of a box hugging this field (up to two levels up, within 12px of it on every side), or 0. */
  const wrapperEdge = (el) => {
    const r = el.getBoundingClientRect();
    let best = 0;
    for (let w = el.parentElement, d = 0; w && d < 2 && w !== document.body; w = w.parentElement, d++) {
      const b = w.getBoundingClientRect();
      if (r.left - b.left > 12 || b.right - r.right > 12 || r.top - b.top > 12 || b.bottom - r.bottom > 12) break;
      const outside = pw.bgOf(w.parentElement);
      if (!outside) break;
      const s = getComputedStyle(w);
      for (const side of ['Top', 'Right', 'Bottom', 'Left']) {
        if (parseFloat(s[`border${side}Width`]) < 1 || ['none', 'hidden'].includes(s[`border${side}Style`])) continue;
        best = Math.max(best, pw.contrast(pw.rgba(s[`border${side}Color`]), outside) ?? 0);
      }
      for (const c of pw.shadowColours(s.boxShadow)) best = Math.max(best, pw.contrast(c, outside) ?? 0);
      const own = pw.rgba(s.backgroundColor);
      if (own[3] > 0 && s.backgroundImage === 'none') best = Math.max(best, pw.contrast(own, outside) ?? 0);
    }
    return best;
  };
  const shown = (e) => e.getBoundingClientRect().width > 4 && e.checkVisibility?.({ opacityProperty: true, visibilityProperty: true }) && !e.closest('[aria-hidden="true"], [inert]');
  const fields = 'input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=range]):not([type=color]):not([type=file]):not([type=submit]):not([type=button]):not([type=reset]):not([type=image]), select, textarea, [role=textbox], [role=combobox]:not(input), [role=checkbox], [role=radio], [role=switch], input[type=checkbox], input[type=radio]';
  const fail = [];
  let tested = 0;
  for (const el of document.querySelectorAll(fields)) {
    if (tested >= 60) break;
    if (el.disabled || el.getAttribute('aria-disabled') === 'true' || !shown(el)) continue;
    const s = getComputedStyle(el);
    if (el.matches('input[type=checkbox], input[type=radio]') && s.appearance !== 'none') continue; // drawn by the browser
    const outside = pw.bgOf(el.parentElement);
    if (!outside) continue; // over an image: can't tell
    tested++;
    const own = pw.rgba(s.backgroundColor);
    // A fill or edge the same colour as what's around it isn't one: the field's outline is its wrapper's, or it has none (a person checks).
    const seen = (ratio) => (ratio ?? 0) >= 1.1 ? ratio : 0;
    const fill = own[3] > 0 && s.backgroundImage === 'none' ? seen(pw.contrast(own, outside)) : 0;
    let edge = 0;
    for (const side of ['Top', 'Right', 'Bottom', 'Left']) {
      if (parseFloat(s[`border${side}Width`]) < 1 || ['none', 'hidden'].includes(s[`border${side}Style`])) continue;
      edge = Math.max(edge, seen(pw.contrast(pw.rgba(s[`border${side}Color`]), outside)));
    }
    for (const c of pw.shadowColours(s.boxShadow)) edge = Math.max(edge, seen(pw.contrast(c, outside)));
    if (!edge && !fill) continue; // no visible edge of its own: the wrapper's, or none (a person checks)
    if (Math.max(edge, fill) >= 3) continue;
    if (wrapperEdge(el) >= 3) continue; // a faint edge inside a wrapper that draws the outline
    fail.push(pw.describe(el, `The edge of this field has a contrast of ${Math.round(Math.max(edge, fill) * 100) / 100}:1 with the background around it; people need 3:1 to see where to type or click.`));
  }
  // Icon-only buttons and links: an SVG or icon font and no text.
  const review = [];
  for (const el of document.querySelectorAll('button, a[href], [role=button]')) {
    if (review.length >= 15) break;
    if ((el.innerText ?? '').trim() || !shown(el)) continue;
    const bg = pw.bgOf(el);
    if (!bg) continue;
    let colour = null;
    const shape = el.querySelector('svg path, svg circle, svg rect, svg polygon, svg line, svg polyline, svg use');
    if (shape) {
      const s = getComputedStyle(shape);
      colour = s.fill && s.fill !== 'none' && !s.fill.startsWith('url') ? s.fill : s.stroke !== 'none' ? s.stroke : null;
    } else {
      for (const e of [el, ...el.querySelectorAll('i, span')]) {
        const b = getComputedStyle(e, '::before');
        if (b.content && b.content !== 'none' && b.content !== 'normal' && b.content !== '""') { colour = b.color; break; }
      }
    }
    if (!colour) continue;
    tested++;
    const ratio = pw.contrast(pw.rgba(colour), bg);
    if (ratio !== null && ratio < 3) review.push(pw.describe(el, `This icon has a contrast of ${Math.round(ratio * 100) / 100}:1 with its background; icons people need to understand need 3:1.`));
  }
  return { fail, review, tested };
}
/* c8 ignore stop */

// ---- From Node ----

/**
 * Form errors (3.3.1, 3.3.3), desktop, when the site allows interaction:
 * each safe form with required fields is submitted empty by its own button,
 * with every request blocked and submits stopped. Error text that appears
 * must be tied to its field (aria-invalid, aria-describedby or
 * aria-errormessage, or a live region); browser validation counts as fine.
 * Short or general errors are a hint for 3.3.3. Error summaries outside a
 * live region are noted by the status message recorder (4.1.3).
 */
export async function formErrors(page, results, ctx = {}) {
  await page.evaluate(installHelpers);
  const forms = await page.evaluate(errorForms);
  if (!forms.length) {
    place(results, 'pw-form-errors', { tested: false });
    place(results, 'pw-error-suggestion', {});
    return;
  }
  const fail = [];
  const review = [];
  let judged = 0;
  const { watch } = await guarded(page, async () => {
    await page.evaluate(inputWatch, true);
    try {
      for (const f of forms) {
        await page.evaluate(markText);
        try {
          await page.click(f.button);
        } catch {
          continue;
        }
        await pause(1000);
        const errs = await page.evaluate(newErrors, f.form);
        if (errs.length || f.native) judged++;
        for (const e of errs) {
          if (!e.tied) fail.push({ ...e.node, why: `"${e.text}" appeared after submitting the form empty, but nothing ties it to its field: no aria-invalid on the field, no aria-describedby or aria-errormessage pointing at it, and it isn’t in a live region.` });
          if (e.generic) review.push({ ...e.node, why: `"${e.text}" says something is wrong but not how to put it right. Check the message says what to enter (3.3.3).` });
        }
      }
    } finally {
      await page.evaluate(inputWatch, false).catch(() => {});
    }
  });
  results.signals = { ...results.signals, formsBlocked: watch.tried.length };
  ctx.reload = true;
  place(results, 'pw-form-errors', { fail: dedupe(fail), pass: judged > 0 });
  place(results, 'pw-error-suggestion', { review: dedupe(review) });
}

/** Gestures (2.5.1, 2.5.7): carousels, sliders and drag and drop with no single-pointer way. */
export async function gestures(page, results) {
  await page.evaluate(installHelpers);
  let swipe = [];
  if (await page.evaluate(markSwipeAreas, true)) {
    const ls = await listeners(page, '[data-pw-swipe]', { max: 40 });
    swipe = ls.filter((l) => l.types.some((t) => /^(touchstart|pointerdown|mousedown)$/.test(t)) && l.types.some((t) => /^(touchmove|pointermove|mousemove)$/.test(t))).map((l) => l.path);
    await page.evaluate(markSwipeAreas, false);
  }
  place(results, 'pw-gestures', { review: await page.evaluate(gestureCandidates, swipe) });
}

/**
 * Pointer down (2.5.2) and device motion (2.5.4), from the page's event
 * listeners: links and buttons that listen for a press but not a click,
 * and motion or orientation listeners on the window.
 */
export async function pointerAndMotion(page, results) {
  const els = await listeners(page, 'a[href], button, [role=button], [role=link], [role=tab], [role=menuitem]', { max: 300 });
  const down = els.filter((l) => l.types.some((t) => /^(mousedown|pointerdown|touchstart)$/.test(t)) && !l.types.includes('click')).map((l) => l.path);
  place(results, 'pw-pointer-down', { review: await page.evaluate(describePaths, down.slice(0, 15), 'This control listens for the pointer being pressed (mousedown, pointerdown or touchstart) and not for a click. Check it acts on release, or can be cancelled by sliding off, or that the press can be undone.') });
  const win = (await listeners(page))[0]?.types ?? [];
  const motion = win.filter((t) => /^(devicemotion|deviceorientation|deviceorientationabsolute)$/.test(t));
  place(results, 'pw-motion', { review: motion.length ? [{ target: ['html'], html: '<html>', structure: 'window|motion', why: `The page listens for ${motion.join(' and ')}: something happens when the device is shaken or tilted. Check there's a button that does the same, and a way to turn the motion off.` }] : [] });
}

const SHORTCUT_KEYS = [...'abcdefghijklmnopqrstuvwxyz0123456789', '/', '?', '.', ','];

/**
 * Single-key shortcuts (2.1.4), desktop: with focus on the page itself,
 * press each letter, number and a few punctuation keys, and note any that
 * moved focus, scrolled, or opened a dialog or panel. Also keydown
 * listeners on the document or window that compare the key to one character.
 */
export async function keyShortcuts(page, results) {
  await page.evaluate(installHelpers);
  const did = [];
  await guarded(page, async () => {
    await page.evaluate(keyReset, 0);
    await pause(100);
    const start = await page.evaluate(keyState);
    let base = start;
    for (const k of SHORTCUT_KEYS) {
      await page.keyboard.press(k);
      await pause(15);
      const now = await page.evaluate(keyState);
      const what = now.active ? `moved focus to ${now.active}` : now.open > base.open ? 'opened a dialog or panel' : now.y !== base.y || now.x !== base.x ? 'scrolled the page' : null;
      if (!what) continue;
      did.push({ key: k, what, path: now.active });
      await page.keyboard.press('Escape');
      await page.evaluate(keyReset, 0);
      await pause(40);
      base = await page.evaluate(keyState);
      if (did.length >= 6 || base.open > start.open) break; // can't put it back: stop
    }
  });
  const nodes = [];
  for (const d of did) {
    const why = `Pressing "${d.key}" on its own ${d.what}. Check this shortcut can be turned off or changed, or only works when its control has focus.`;
    const [n] = d.path ? await page.evaluate(describePaths, [d.path], why) : [];
    nodes.push(n ?? { target: ['html'], html: '<html>', structure: `key|${d.key}`, why });
  }
  // Listeners that check for one character, which a key press may not show (they act on a page that's been used).
  const cdp = await page.createCDPSession();
  const keys = new Set();
  try {
    for (const expression of ['document', 'window']) {
      const { result } = await cdp.send('Runtime.evaluate', { expression });
      const { listeners: ls } = await cdp.send('DOMDebugger.getEventListeners', { objectId: result.objectId, depth: 0 });
      for (const l of ls) {
        if (!/^key(down|press|up)$/.test(l.type)) continue;
        const src = l.handler?.description ?? '';
        for (const m of src.matchAll(/\.key\s*={2,3}\s*(['"`])([^'"`\\])\1|(['"`])([^'"`\\])\3\s*={2,3}\s*\w+\.key\b/g)) keys.add(m[2] ?? m[4]);
      }
    }
  } catch {
    // no listeners to read
  } finally {
    await cdp.detach().catch(() => {});
  }
  const pressed = new Set(did.map((d) => d.key));
  const quiet = [...keys].filter((k) => !pressed.has(k.toLowerCase()) && !pressed.has(k));
  if (quiet.length) nodes.push({ target: ['html'], html: '<html>', structure: 'keydown|document', why: `A key listener on the page checks for ${quiet.map((k) => `"${k}"`).join(', ')} on its own. Check any shortcut can be turned off or changed, or only works when its control has focus.` });
  place(results, 'pw-key-shortcuts', { review: nodes });
}

/**
 * Non-text contrast (1.4.11): form field edges against the page (a failure
 * under 3:1, as fields are reliable to measure), icon-only buttons and the
 * focus indicators the keyboard walk saw (hints: antialiasing and shapes
 * make those less certain).
 */
export async function nonText(page, results, ctx = {}) {
  await page.evaluate(installHelpers);
  const r = await page.evaluate(nonTextContrast);
  const review = dedupe([...r.review, ...(ctx.weakFocus ?? [])]);
  place(results, 'pw-non-text-contrast', { fail: r.fail, review, tested: r.tested > 0 || review.length > 0 });
}
