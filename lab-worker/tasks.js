// One-off lab tasks: staging checks, experiments and user flows. They run in
// the same Chrome and Lighthouse setup as scheduled tests, but through a
// Puppeteer page, so the worker can answer HTTP auth on staging, rewrite the
// page's HTML for an experiment, or click through a journey.
import puppeteer from 'puppeteer-core';
import { lookup } from 'node:dns/promises';
import lighthouse, { startFlow } from 'lighthouse';
import * as chromeLauncher from 'chrome-launcher';

export const STEP_TIMEOUT = 15000;

/** Insert into <head> and find/replace in a page's HTML, for an experiment. */
export function rewriteHtml(html, spec) {
  let out = html;
  for (const r of spec?.replace ?? []) {
    if (r?.find) out = out.split(r.find).join(r.replace ?? '');
  }
  if (spec?.head) {
    const m = out.match(/<head(\s[^>]*)?>/i);
    out = m ? out.slice(0, m.index + m[0].length) + spec.head + out.slice(m.index + m[0].length) : spec.head + out;
  }
  return out;
}

/** The same page, ignoring the fragment and a trailing slash. */
export function samePage(a, b) {
  try {
    const x = new URL(a);
    const y = new URL(b);
    return x.origin === y.origin && x.pathname.replace(/\/$/, '') === y.pathname.replace(/\/$/, '') && x.search === y.search;
  } catch {
    return false;
  }
}

/** Response headers for a rewritten body: the body is decoded, so its encoding and length no longer apply. */
export function rewrittenHeaders(headers) {
  return (headers ?? []).filter((h) => !['content-encoding', 'content-length'].includes(h.name.toLowerCase()));
}

/**
 * Answer HTTP auth only for the staging hosts it was given (never for a third
 * party that happens to ask), and rewrite the tested page's HTML if asked.
 */
async function intercept(page, { auth, html, url }) {
  if (!auth && !html) return;
  const cdp = await page.createCDPSession();
  const patterns = [];
  if (auth) patterns.push({ urlPattern: '*', requestStage: 'Request' });
  if (html) patterns.push({ resourceType: 'Document', requestStage: 'Response' });
  await cdp.send('Fetch.enable', { patterns, handleAuthRequests: !!auth });

  cdp.on('Fetch.authRequired', (e) => {
    let host = '';
    try { host = new URL(e.request.url).hostname; } catch {}
    const ok = auth && e.authChallenge?.source === 'Server' && (auth.hosts ?? []).includes(host);
    cdp.send('Fetch.continueWithAuth', {
      requestId: e.requestId,
      authChallengeResponse: ok ? { response: 'ProvideCredentials', username: auth.username, password: auth.password } : { response: 'CancelAuth' },
    }).catch(() => {});
  });

  cdp.on('Fetch.requestPaused', async (e) => {
    try {
      const atResponse = e.responseStatusCode != null || e.responseErrorReason != null;
      if (html && atResponse && e.resourceType === 'Document' && samePage(e.request.url, url) && e.responseStatusCode >= 200 && e.responseStatusCode < 300) {
        const { body, base64Encoded } = await cdp.send('Fetch.getResponseBody', { requestId: e.requestId });
        const text = base64Encoded ? Buffer.from(body, 'base64').toString('utf8') : body;
        await cdp.send('Fetch.fulfillRequest', {
          requestId: e.requestId,
          responseCode: e.responseStatusCode,
          responseHeaders: rewrittenHeaders(e.responseHeaders),
          body: Buffer.from(rewriteHtml(text, html)).toString('base64'),
        });
        return;
      }
      await cdp.send('Fetch.continueRequest', { requestId: e.requestId });
    } catch {
      cdp.send('Fetch.continueRequest', { requestId: e.requestId }).catch(() => {});
    }
  });
}

async function withPage(fn) {
  const chrome = await chromeLauncher.launch({
    chromePath: process.env.CHROME_PATH || undefined,
    chromeFlags: ['--headless=new', '--no-sandbox', '--disable-dev-shm-usage', '--disable-gpu'],
  });
  let browser;
  try {
    browser = await puppeteer.connect({ browserURL: `http://127.0.0.1:${chrome.port}`, defaultViewport: null });
    const page = (await browser.pages())[0] ?? (await browser.newPage());
    return await fn(page);
  } finally {
    await browser?.disconnect().catch(() => {});
    await chrome.kill();
  }
}

/**
 * Print a page from the app (the client report) to an A4 PDF. Only ever given
 * a relative, signed path; the base is the app's address inside Docker.
 */
export async function renderPdf(path, base = process.env.APP_INTERNAL_URL || 'http://app:8080') {
  if (typeof path !== 'string' || !path.startsWith('/') || path.startsWith('//')) throw new Error('bad report path');
  // Chrome forces https for the bare hostname "app" (.app is on its HSTS
  // preload list), so go by the container's IP address instead.
  const u = new URL(base);
  if (!/^[\d.]+$/.test(u.hostname)) u.hostname = (await lookup(u.hostname, { family: 4 })).address;
  const origin = u.origin;
  return withPage(async (page) => {
    await page.setViewport({ width: 1240, height: 1754 });
    const res = await page.goto(origin + path, { waitUntil: 'networkidle0', timeout: 60000 });
    if (!res || !res.ok()) throw new Error(`report page answered ${res ? res.status() : 'nothing'}`);
    await page.evaluate(() => document.fonts.ready);
    await page.emulateMediaType('print');
    return Buffer.from(await page.pdf({ format: 'A4', printBackground: true, preferCSSPageSize: true, timeout: 60000 }));
  });
}

/** One Lighthouse run of a URL through a Puppeteer page. */
export async function runOnPage(url, config, flags, { auth, html } = {}) {
  return withPage(async (page) => {
    await intercept(page, { auth, html, url });
    const result = await lighthouse(url, flags, config, page);
    result.lhr.__console = result.artifacts?.ConsoleMessages ?? [];
    return result.lhr;
  });
}

/**
 * Group a journey's steps the way Lighthouse measures them: a visit, or a
 * click that loads a new page, is a page load; clicks, typing and waits in
 * between are one interaction span, named after its first step.
 */
export function planFlow(steps) {
  const plan = [];
  let span = null;
  for (const s of steps ?? []) {
    if (s.action === 'visit' || (s.action === 'click' && s.navigates)) {
      span = null;
      plan.push({ kind: 'navigation', name: s.name || (s.action === 'visit' ? `Open ${s.url}` : `Click ${s.selector}`), steps: [s] });
    } else {
      if (!span) {
        span = { kind: 'timespan', name: s.name || describe(s), steps: [] };
        plan.push(span);
      }
      span.steps.push(s);
    }
  }
  return plan;
}

function describe(s) {
  return { click: `Click ${s.selector}`, type: `Type into ${s.selector}`, wait: `Wait for ${s.selector}` }[s.action] ?? s.action;
}

async function act(page, s) {
  if (s.action === 'click') {
    await page.waitForSelector(s.selector, { visible: true, timeout: STEP_TIMEOUT });
    await page.click(s.selector);
  } else if (s.action === 'type') {
    await page.waitForSelector(s.selector, { visible: true, timeout: STEP_TIMEOUT });
    await page.type(s.selector, String(s.text ?? ''));
  } else if (s.action === 'wait') {
    await page.waitForSelector(s.selector, { visible: true, timeout: STEP_TIMEOUT });
  }
}

/**
 * Run a user flow. Returns each measured step's report, plus the error that
 * stopped it early, if any (with the steps measured before it).
 */
export async function runFlow(steps, config, { auth } = {}) {
  return withPage(async (page) => {
    await intercept(page, { auth, url: '' });
    const flow = await startFlow(page, { config });
    let error = '';
    let failedStep = '';
    for (const p of planFlow(steps)) {
      try {
        if (p.kind === 'navigation') {
          const s = p.steps[0];
          if (s.action === 'visit') {
            await flow.navigate(s.url, { name: p.name });
          } else {
            await page.waitForSelector(s.selector, { visible: true, timeout: STEP_TIMEOUT });
            await flow.navigate(async () => { await page.click(s.selector); }, { name: p.name });
          }
        } else {
          await flow.startTimespan({ name: p.name });
          try {
            for (const s of p.steps) await act(page, s);
            // Let the page finish reacting before the span closes.
            await new Promise((r) => setTimeout(r, 1500));
          } finally {
            await flow.endTimespan();
          }
        }
      } catch (e) {
        error = e.message;
        failedStep = p.name;
        break;
      }
    }
    const result = await flow.createFlowResult();
    return { steps: result.steps.map((s) => ({ name: s.name, lhr: s.lhr })), error: error ? `${failedStep}: ${error}` : '' };
  });
}
