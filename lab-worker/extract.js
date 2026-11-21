// Turns a Lighthouse result into the lab run's debug timeline: filmstrip,
// final screenshot, LCP element, every request, fonts, layout shifts, long
// tasks and console messages. No dependencies, so it can be tested on its own.
//
// Times are the page load as observed in the test browser (milliseconds from
// navigation start). With simulated throttling the scores come from a model
// of a slow phone, so the timeline runs faster than the scored LCP.

const MAX_REQUESTS = 200;
const MAX_CONSOLE = 50;
const FONT_RE = /\.(woff2?|ttf|otf|eot)(\?|#|$)/i;

const num = (v) => (typeof v === 'number' && isFinite(v) ? Math.round(v * 10) / 10 : null);
const str = (v, len = 300) => (v == null ? '' : String(v).slice(0, len));
const noQuery = (u) => str(u, 2000).split('#')[0].split('?')[0].slice(0, 500);
const items = (lhr, id) => lhr?.audits?.[id]?.details?.items ?? [];

/** Hosts Lighthouse counts as the site's own (first-party entity). */
function firstPartyCheck(lhr) {
  const own = new Set();
  for (const e of lhr.entities ?? []) {
    if (e.isFirstParty) for (const o of e.origins ?? []) own.add(o);
  }
  return (url) => {
    try { return own.has(new URL(url).origin); } catch { return false; }
  };
}

/** The LCP element: selector, label, position on the page and the time split. */
export function lcpInfo(lhr) {
  const list = items(lhr, 'lcp-breakdown-insight');
  const node = list.find((i) => i.type === 'node')
    ?? items(lhr, 'largest-contentful-paint-element')?.[0]?.items?.[0]?.node
    ?? null;
  const phases = (list.find((i) => i.type === 'table')?.items ?? [])
    .map((p) => ({ part: str(p.subpart, 40), label: str(p.label, 60), ms: num(p.duration) }));
  const req = items(lhr, 'lcp-discovery-insight').find((i) => i.type === 'node' || i.url);
  if (!node && !phases.length) return null;
  return {
    selector: str(node?.selector),
    label: str(node?.nodeLabel, 200),
    snippet: str(node?.snippet, 300),
    rect: node?.boundingRect ? {
      top: num(node.boundingRect.top), left: num(node.boundingRect.left),
      width: num(node.boundingRect.width), height: num(node.boundingRect.height),
    } : null,
    phases,
    url: req?.url ? noQuery(req.url) : '',
  };
}

/** Every network request in start order, with the flags a waterfall needs. */
export function requests(lhr) {
  const own = firstPartyCheck(lhr);
  const blocking = new Set(items(lhr, 'render-blocking-insight').map((i) => noQuery(i.url)));
  return items(lhr, 'network-requests')
    .filter((r) => r.url && !r.url.startsWith('data:'))
    .map((r) => ({
      url: noQuery(r.url),
      type: str(r.resourceType || 'Other', 20),
      mime: str(r.mimeType, 60),
      start: num(r.networkRequestTime ?? r.rendererStartTime ?? r.startTime),
      end: num(r.networkEndTime ?? r.endTime),
      bytes: Math.round(r.transferSize || 0),
      size: Math.round(r.resourceSize || 0),
      status: r.statusCode || 0,
      priority: str(r.priority, 12),
      protocol: str(r.protocol, 8),
      firstParty: own(r.url),
      blocking: blocking.has(noQuery(r.url)),
      preload: !!r.isLinkPreload,
    }))
    .sort((a, b) => (a.start ?? 0) - (b.start ?? 0))
    .slice(0, MAX_REQUESTS);
}

/** Web fonts: when each arrived, whether it was preloaded, and font-display savings. */
export function fonts(lhr, reqs) {
  const savings = new Map(items(lhr, 'font-display-insight').map((i) => [noQuery(i.url), num(i.wastedMs)]));
  return reqs
    .filter((r) => r.type === 'Font' || FONT_RE.test(r.url))
    .map((r) => ({ url: r.url, start: r.start, end: r.end, bytes: r.bytes, preload: r.preload, firstParty: r.firstParty,
      displaySavings: savings.get(r.url) ?? null }));
}

/** Layout shifts with the element that moved most. */
export function shifts(lhr) {
  return items(lhr, 'layout-shifts').slice(0, 10).map((i) => ({
    selector: str(i.node?.selector),
    label: str(i.node?.nodeLabel, 200),
    score: num(i.score),
    rect: i.node?.boundingRect ? { top: num(i.node.boundingRect.top), left: num(i.node.boundingRect.left),
      width: num(i.node.boundingRect.width), height: num(i.node.boundingRect.height) } : null,
  }));
}

/**
 * Console messages from the run. Lighthouse's ConsoleMessages artifact has
 * every level; the errors-in-console and deprecations audits are the fallback.
 */
export function consoleMessages(lhr, artifacts) {
  const out = [];
  const seen = new Set();
  const add = (level, source, text, loc) => {
    const m = { level, source: str(source, 30), text: str(text, 500), url: noQuery(loc?.url ?? ''), line: loc?.lineNumber ?? loc?.line ?? null };
    const key = `${m.level}|${m.text}|${m.url}`;
    if (!m.text || seen.has(key) || out.length >= MAX_CONSOLE) return;
    seen.add(key);
    out.push(m);
  };
  for (const c of artifacts?.ConsoleMessages ?? []) {
    if (c.level !== 'error' && c.level !== 'warning') continue;
    add(c.level, c.source, c.text, c.stackTrace?.callFrames?.[0] ?? { url: c.url, lineNumber: c.lineNumber });
  }
  for (const e of items(lhr, 'errors-in-console')) add('error', e.source, e.description, e.sourceLocation);
  for (const d of items(lhr, 'deprecations')) add('warning', 'deprecation', d.value, d.source);
  for (const i of items(lhr, 'inspector-issues')) {
    for (const s of i.subItems?.items ?? [{}]) add('warning', 'issue', i.issueType, s);
  }
  return out;
}

/** Filmstrip frames; repeated frames point at the same image so they're stored once. */
export function filmstrip(lhr) {
  const images = [];
  const index = new Map();
  const ref = (data) => {
    if (!data) return null;
    if (!index.has(data)) { index.set(data, images.length); images.push(data); }
    return index.get(data);
  };
  const frames = items(lhr, 'screenshot-thumbnails').map((f) => ({ t: num(f.timing), img: ref(f.data) }));
  const final = ref(lhr?.audits?.['final-screenshot']?.details?.data);
  return { frames, final, images };
}

export function debugData(lhr, artifacts = null) {
  const m = items(lhr, 'metrics')[0] ?? {};
  const em = lhr.configSettings?.screenEmulation ?? {};
  const reqs = requests(lhr);
  const film = filmstrip(lhr);
  return {
    v: 1,
    lighthouse: str(lhr.lighthouseVersion, 20),
    throttling: str(lhr.configSettings?.throttlingMethod, 20),
    viewport: { width: em.width ?? null, height: em.height ?? null },
    timings: {
      fcp: num(m.observedFirstContentfulPaint),
      lcp: num(m.observedLargestContentfulPaint),
      dcl: num(m.observedDomContentLoaded),
      load: num(m.observedLoad),
      end: num(m.observedTraceEnd),
      speedIndex: num(m.observedSpeedIndex),
    },
    frames: film.frames,
    final: film.final,
    images: film.images,
    lcp: lcpInfo(lhr),
    requests: reqs,
    fonts: fonts(lhr, reqs),
    shifts: shifts(lhr),
    tasks: items(lhr, 'main-thread-tasks').filter((t) => t.duration >= 50).slice(0, 60)
      .map((t) => ({ start: num(t.startTime), ms: num(t.duration) })),
    console: consoleMessages(lhr, artifacts),
  };
}

/**
 * The Lighthouse report to keep for download: the images live in the debug
 * data already, so they're blanked here and put back when it's downloaded.
 */
export function slimReport(lhr) {
  const copy = JSON.parse(JSON.stringify(lhr));
  delete copy.fullPageScreenshot;
  for (const f of copy.audits?.['screenshot-thumbnails']?.details?.items ?? []) f.data = '';
  if (copy.audits?.['final-screenshot']?.details) copy.audits['final-screenshot'].details.data = '';
  return copy;
}

/** Lighthouse resource types to the groups the page weight chart shows. */
const WEIGHT_GROUP = { Document: 'html', Script: 'js', Stylesheet: 'css', Image: 'img', Font: 'font', Media: 'media' };

/** Transferred bytes per resource type, from the network requests: {html, js, css, img, font, media, other}. */
export function weightByType(lhr) {
  const out = { html: 0, js: 0, css: 0, img: 0, font: 0, media: 0, other: 0 };
  for (const r of lhr?.audits?.['network-requests']?.details?.items ?? []) {
    const bytes = typeof r.transferSize === 'number' ? r.transferSize : 0;
    out[WEIGHT_GROUP[r.resourceType] ?? 'other'] += bytes;
  }
  return Object.fromEntries(Object.entries(out).map(([k, v]) => [k, Math.round(v)]));
}
