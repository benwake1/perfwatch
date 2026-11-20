// PerfWatch RUM loader.
// Collects Core Web Vitals with attribution for one page view and sends a
// single beacon when the page is hidden. Usage (works in HTML, GTM, any CMS):
//   <script async src="https://perf.example.com/rum.js?key=SITE_KEY"></script>
// Options can go in the URL (&sample=0.25&release=v1.42.0), as data-*
// attributes (data-key, data-sample, data-release, data-page-type,
// data-endpoint), or in window.PERFWATCH = { key, sample, release, pageType }.
// Page type is also read from <meta name="page-type" content="...">,
// <html data-page-type="...">, or window.PERFWATCH_PAGE_TYPE; without one,
// the server groups URLs automatically (/products/* etc.).
// Whether the page can be served from a full-page cache comes from
// <meta name="page-cacheable" content="true|false"> (the PerfWatch Magento
// module adds it), data-cacheable or window.PERFWATCH = { cacheable }.
// Cache hits: add a Server-Timing header such as `cdn-cache;desc=HIT` or
// `varnish;desc=MISS` to the page response; its description is sent along.
// Conversions (when the site turns them on, the snippet carries &conv=1):
// mark the page that converts with <meta name="perfwatch-conversion"
// content="order" data-value="49.99" data-currency="GBP">, window.PERFWATCH =
// { conversion: 'order', conversionValue: 49.99, conversionCurrency: 'GBP' },
// or call PerfWatch.conversion('order', 49.99, 'GBP').
// Currency: <meta name="perfwatch-currency" content="EUR"> (or data-currency /
// window.PERFWATCH.currency) on every page says what the visitor is shopping
// in, for the Currency filter. A conversion without its own currency uses it.
// Page views in one browser tab are linked by a random id in sessionStorage.
import { onCLS, onFCP, onINP, onLCP, onTTFB } from 'web-vitals/attribution';

(function () {
  // Tag managers re-create script tags, so find ourselves by src as a fallback.
  const script = document.currentScript || document.querySelector('script[src*="/rum.js"]');
  const cfg = window.PERFWATCH || {};
  let src = null;
  try { src = script && script.src ? new URL(script.src, location.href) : null; } catch (e) { /* ignore */ }
  const opt = (name, param) =>
    (script && script.dataset[name]) || cfg[name] || (src && src.searchParams.get(param || name)) || '';

  const key = opt('key');
  if (!key || !navigator.sendBeacon) return;

  const sample = parseFloat(opt('sample') || '1');
  const conv = opt('conv') === '1';
  let data;
  // Callable before or after sampling; it only records anything on sampled page views.
  window.PerfWatch = window.PerfWatch || {};
  window.PerfWatch.conversion = (name, value, currency) => {
    if (!data) return;
    data.cv = String(name || 'conversion').slice(0, 60);
    data.cvv = typeof value === 'number' && isFinite(value) ? value : null;
    data.cvc = currency ? String(currency).slice(0, 3) : '';
    lastSent = '';
    maybeFlush();
  };

  // With conversions on, sampling is decided once per tab session, so a sampled
  // visit keeps all its page views and the conversion isn't lost.
  const session = conv ? sessionInfo() : null;
  if (!(session ? session.in : Math.random() < sample)) return;

  const endpoint = opt('endpoint') || (src ? new URL('/api/beacon', src).href : '');
  if (!endpoint) return;
  const round = (n, d = 0) => (typeof n === 'number' && isFinite(n) ? Number(n.toFixed(d)) : null);
  const conn = navigator.connection || {};

  data = {
    v: 1,
    key,
    pv: (crypto.randomUUID && crypto.randomUUID()) || String(Date.now()) + Math.random().toString(16).slice(2),
    started: Date.now(),
    url: location.href,
    ref: document.referrer || '',
    release: opt('release') || window.PERFWATCH_RELEASE || '',
    device: deviceType(),
    conn: conn.effectiveType || '',
    rtt: round(conn.rtt),
    mem: navigator.deviceMemory || null,
    cpu: navigator.hardwareConcurrency || null,
    sample,
    errors: 0,
  };
  if (session) {
    data.sid = session.id;
    data.land = session.landing ? 1 : 0;
  }

  function sessionInfo() {
    try {
      const ss = window.sessionStorage;
      let id = ss.getItem('perfwatch_sid');
      const landing = !id;
      if (!id) {
        id = (crypto.randomUUID && crypto.randomUUID()) || String(Date.now()) + Math.random().toString(16).slice(2);
        ss.setItem('perfwatch_sid', id);
        ss.setItem('perfwatch_in', Math.random() < sample ? '1' : '0');
      }
      return { id, landing, in: ss.getItem('perfwatch_in') === '1' };
    } catch (e) {
      return null; // storage blocked: fall back to per-page sampling, no session
    }
  }

  function deviceType() {
    if (navigator.userAgentData && typeof navigator.userAgentData.mobile === 'boolean') {
      if (navigator.userAgentData.mobile) return 'mobile';
    } else if (/Mobi|Android|iPhone|iPod/i.test(navigator.userAgent)) {
      return 'mobile';
    }
    if (/iPad|Tablet/i.test(navigator.userAgent)) return 'tablet';
    return 'desktop';
  }

  // Fallback selector when web-vitals can't name the INP element: remember
  // the targets of recent interactions and match by event timestamp.
  const recent = [];
  function selectorOf(el) {
    const parts = [];
    for (let n = el; n && n.nodeType === 1 && parts.length < 4; n = n.parentElement) {
      let s = n.tagName.toLowerCase();
      if (n.id) { parts.unshift(s + '#' + n.id); break; }
      if (n.classList && n.classList.length) s += '.' + [...n.classList].slice(0, 2).join('.');
      parts.unshift(s);
    }
    return parts.join('>');
  }
  ['pointerdown', 'click', 'keydown'].forEach((type) => addEventListener(type, (e) => {
    if (!(e.target instanceof Element)) return;
    recent.push({ t: e.timeStamp, sel: selectorOf(e.target) });
    if (recent.length > 30) recent.shift();
  }, { capture: true, passive: true }));
  function targetAt(time) {
    if (typeof time !== 'number') return '';
    let best = null;
    for (const r of recent) {
      const d = Math.abs(r.t - time);
      if (d < 100 && (!best || d < best.d)) best = { d, sel: r.sel };
    }
    return best ? best.sel : '';
  }

  addEventListener('error', () => { data.errors++; });
  addEventListener('unhandledrejection', () => { data.errors++; });

  // Keep the latest value of every metric; we only send when the page is hidden.
  const opts = { reportAllChanges: true };

  onTTFB((m) => {
    data.ttfb = round(m.value);
    data.nav = m.navigationType;
    const t = m.attribution.navigationEntry;
    if (t && t.serverTiming && t.serverTiming.length) {
      data.server_timing = t.serverTiming.slice(0, 10).map((s) => ({ n: s.name, d: round(s.duration, 1), s: (s.description || '').slice(0, 40) }));
    }
    maybeFlush();
  }, opts);

  onFCP((m) => { data.fcp = round(m.value); maybeFlush(); }, opts);

  onLCP((m) => {
    const a = m.attribution;
    data.lcp = round(m.value);
    data.lcp_el = (a.target || '').slice(0, 300);
    data.lcp_url = (a.url || '').slice(0, 500);
    data.lcp_ttfb = round(a.timeToFirstByte);
    data.lcp_load_delay = round(a.resourceLoadDelay);
    data.lcp_load_time = round(a.resourceLoadDuration);
    data.lcp_render_delay = round(a.elementRenderDelay);
    maybeFlush();
  }, opts);

  onCLS((m) => {
    data.cls = round(m.value, 4);
    data.cls_el = (m.attribution.largestShiftTarget || '').slice(0, 300);
    maybeFlush();
  }, opts);

  onINP((m) => {
    const a = m.attribution;
    data.inp = round(m.value);
    data.inp_el = (a.interactionTarget || targetAt(a.interactionTime) || '').slice(0, 300);
    data.inp_type = a.interactionType || '';
    data.inp_time = round(a.interactionTime);
    data.inp_load_state = a.loadState || '';
    data.inp_input_delay = round(a.inputDelay);
    data.inp_processing = round(a.processingDuration);
    data.inp_presentation = round(a.presentationDelay);
    data.inp_script_total = round(a.totalScriptDuration);
    const ls = a.longestScript;
    if (ls && ls.entry) {
      data.inp_script_url = (ls.entry.sourceURL || '').slice(0, 500);
      data.inp_script_fn = (ls.entry.sourceFunctionName || '').slice(0, 200);
      data.inp_script_invoker = (ls.entry.invoker || '').slice(0, 200);
      data.inp_script_dur = round(ls.entry.duration);
      data.inp_script_subpart = ls.subpart || '';
    }
    maybeFlush();
  }, opts);

  // Send when the page is hidden. Timers don't run while a page unloads, so
  // this is synchronous; any metric web-vitals reports after our send (its
  // own hidden listener may run after ours) triggers a re-send. Re-sends carry
  // the same pv id and the warehouse keeps the newest copy.
  let lastSent = '';
  function pageType() {
    const meta = document.querySelector('meta[name="page-type"]');
    return String(
      opt('pageType', 'page_type') || window.PERFWATCH_PAGE_TYPE || (meta && meta.content) ||
      document.documentElement.dataset.pageType || ''
    ).slice(0, 60);
  }

  // "1" / "0", or "" when the page doesn't say.
  function cacheable() {
    const meta = document.querySelector('meta[name="page-cacheable"]');
    const v = String(opt('cacheable') || (meta && meta.content) || '').trim().toLowerCase();
    return ['true', '1', 'yes'].includes(v) ? '1' : ['false', '0', 'no'].includes(v) ? '0' : '';
  }

  // The ISO code the visitor is shopping in, or "" when the page doesn't say.
  function currency() {
    const meta = document.querySelector('meta[name="perfwatch-currency"]');
    return String(opt('currency') || (meta && meta.content) || '').trim().slice(0, 3);
  }

  // A conversion declared on the page; one recorded with PerfWatch.conversion() wins.
  function conversion() {
    if (data.cv) return;
    const meta = document.querySelector('meta[name="perfwatch-conversion"]');
    const name = cfg.conversion || (meta && meta.content) || '';
    if (!name) return;
    const v = parseFloat(cfg.conversionValue != null ? cfg.conversionValue : meta && meta.dataset.value);
    data.cv = String(name).slice(0, 60);
    data.cvv = isFinite(v) ? v : null;
    data.cvc = String(cfg.conversionCurrency || (meta && meta.dataset.currency) || '').trim().slice(0, 3);
  }

  function flush() {
    data.pt = pageType();
    data.pc = cacheable();
    data.cur = currency();
    conversion();
    const body = JSON.stringify(data);
    if (body === lastSent) return;
    lastSent = body;
    // text/plain avoids a CORS preflight.
    navigator.sendBeacon(endpoint, new Blob([body], { type: 'text/plain' }));
  }
  function maybeFlush() {
    if (lastSent && document.visibilityState === 'hidden') flush();
  }

  addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') flush(); }, true);
  addEventListener('pagehide', flush, true);

  // A back/forward-cache restore is a new page view: web-vitals reports fresh
  // metrics for it, so start a new record instead of overwriting this one.
  const baseKeys = Object.keys(data);
  addEventListener('pageshow', (e) => {
    if (!e.persisted) return;
    for (const k of Object.keys(data)) if (!baseKeys.includes(k)) delete data[k];
    data.pv = (crypto.randomUUID && crypto.randomUUID()) || String(Date.now()) + Math.random().toString(16).slice(2);
    data.started = Date.now();
    data.url = location.href;
    data.errors = 0;
    data.nav = 'back-forward-cache';
    if (session) data.land = 0;
    lastSent = '';
  }, true);
})();
