// PerfWatch lab worker.
// Takes test jobs from a Redis list, runs Lighthouse N times in headless
// Chrome, keeps the median run and writes it to ClickHouse.
import lighthouse, { desktopConfig } from 'lighthouse';
import * as constants from 'lighthouse/core/config/constants.js';
import * as chromeLauncher from 'chrome-launcher';
import { createClient } from 'redis';
import { randomUUID } from 'node:crypto';
import { debugData, slimReport, weightByType } from './extract.js';

const env = (k, d) => process.env[k] ?? d;
const QUEUE = env('LAB_QUEUE', 'perf:lab_jobs');
const CH_URL = env('CLICKHOUSE_URL', 'http://clickhouse:8123');
const CH_DB = env('CLICKHOUSE_DB', 'perf');
const CH_USER = env('CLICKHOUSE_USER', 'perf');
const CH_PASS = env('CLICKHOUSE_PASSWORD', '');
const THROTTLING = env('LAB_THROTTLING', 'simulate'); // simulate | devtools
const MAX_RUNS = Number(env('LAB_MAX_RUNS', '5'));

const log = (...a) => console.log(new Date().toISOString(), ...a);

// Filmstrip: the page loads unthrottled, so it often finishes well inside
// Lighthouse's default 3 s span and 8 frames miss it. 20 frames over at least
// 1 s puts a frame every ~50 ms on a fast page; repeated frames are stored once.
export const FILMSTRIP = { numberOfThumbnails: 20, minimumTimelineDuration: 1000 };

// Lighthouse's user agent looks like an ordinary Chrome, so the site's own rum.js
// would count lab runs as real visitors. The marker lets the beacon endpoint drop them.
export const LAB_UA_MARKER = 'PerfWatch-Lab';

// CPU calibration. Lighthouse's default 4x CPU slowdown assumes a fast desktop
// (BenchmarkIndex 1500-2000) and turns it into a mid-tier phone, about 450. A
// small server is often near phone speed already, and slowing it 4x more makes
// TBT read like a budget phone. So mobile tests slow the CPU by host / 450,
// never below 1x. LAB_CPU_MULTIPLIER fixes it instead.
export const TARGET_BENCHMARK = Number(env('LAB_TARGET_BENCHMARK', '450'));
const FIXED_MULTIPLIER = Number(env('LAB_CPU_MULTIPLIER', '')) || null;
const BENCHMARKS = 'perf:lab:benchmarks';
export const CALIBRATION = 'perf:lab:calibration';

/** The mobile CPU slowdown for a host this fast; Lighthouse's own 4x until the host has been measured. */
export function cpuMultiplier(hostIndex, fixed = FIXED_MULTIPLIER) {
  if (fixed) return fixed;
  if (!hostIndex) return 4;
  return Math.min(10, Math.max(1, Math.round((hostIndex / TARGET_BENCHMARK) * 10) / 10));
}

export function median(xs) {
  const s = xs.filter((x) => Number.isFinite(x) && x > 0).sort((a, b) => a - b);
  if (!s.length) return null;
  const m = Math.floor(s.length / 2);
  return s.length % 2 ? s[m] : (s[m - 1] + s[m]) / 2;
}

export function labConfig(device, multiplier = 4) {
  const base = device === 'desktop' ? desktopConfig : { extends: 'lighthouse:default' };
  const ua = `${constants.userAgents[device === 'desktop' ? 'desktop' : 'mobile']} ${LAB_UA_MARKER}`;
  // Desktop already runs unslowed (1x); a slower host can't be sped up.
  const throttling = device === 'desktop' ? {} : { throttling: { ...constants.throttling.mobileSlow4G, cpuSlowdownMultiplier: multiplier } };
  return {
    ...base,
    settings: { ...(base.settings ?? {}), emulatedUserAgent: ua, ...throttling },
    audits: [...(base.audits ?? []), { path: 'screenshot-thumbnails', options: FILMSTRIP }],
  };
}

export async function runOnce(url, device, multiplier = 4) {
  const chrome = await chromeLauncher.launch({
    chromePath: process.env.CHROME_PATH || undefined,
    chromeFlags: ['--headless=new', '--no-sandbox', '--disable-dev-shm-usage', '--disable-gpu'],
  });
  try {
    // Best practices brings the console, deprecation and browser-issue audits.
    const flags = { port: chrome.port, output: 'json', logLevel: 'error', onlyCategories: ['performance', 'accessibility', 'best-practices'], throttlingMethod: THROTTLING };
    const config = labConfig(device, multiplier);
    const result = await lighthouse(url, flags, config);
    // Console messages of every level live in the artifacts, not the report.
    result.lhr.__console = result.artifacts?.ConsoleMessages ?? [];
    return result.lhr;
  } finally {
    await chrome.kill();
  }
}

/** Pick the run with the median performance score (ties broken by LCP). */
export function medianRun(lhrs) {
  const ok = lhrs.filter((l) => l && !l.runtimeError && l.categories?.performance?.score != null);
  if (!ok.length) return lhrs[lhrs.length - 1];
  const sorted = [...ok].sort((a, b) =>
    a.categories.performance.score - b.categories.performance.score
    || (a.audits['largest-contentful-paint']?.numericValue ?? 0) - (b.audits['largest-contentful-paint']?.numericValue ?? 0));
  return sorted[Math.floor((sorted.length - 1) / 2)];
}

/** Performance audits and insights that failed, with the time they could save. */
export function opportunities(lhr) {
  const refs = lhr.categories?.performance?.auditRefs ?? [];
  const out = [];
  for (const ref of refs) {
    const a = lhr.audits[ref.id];
    if (!a || a.score == null || a.score >= 0.9 || a.scoreDisplayMode === 'informative' || a.scoreDisplayMode === 'manual') continue;
    if (['metrics', 'diagnostics'].includes(ref.group) || ref.weight > 0) continue; // skip the metric audits themselves
    const ms = a.details?.overallSavingsMs
      ?? Math.max(0, ...Object.entries(a.metricSavings ?? {}).filter(([k]) => k !== 'CLS').map(([, v]) => v ?? 0));
    out.push({ id: a.id, title: a.title, ms: Math.round(ms || 0) });
  }
  return out.sort((x, y) => y.ms - x.ms).slice(0, 8);
}

/** Accessibility checks that failed, with how many elements each affects. */
export function a11yIssues(lhr) {
  const refs = lhr.categories?.accessibility?.auditRefs ?? [];
  const out = [];
  for (const ref of refs) {
    const a = lhr.audits[ref.id];
    if (!a || a.score !== 0 || !ref.weight) continue; // binary checks: 0 = failed; skip unweighted (manual/informative)
    out.push({ id: a.id, title: a.title, count: a.details?.items?.length ?? 0, weight: ref.weight });
  }
  return out.sort((x, y) => y.weight - x.weight || y.count - x.count).slice(0, 12).map(({ weight, ...rest }) => rest);
}

export function toRow(job, lhr, runs, error = '', runId = '') {
  const a = lhr?.audits ?? {};
  const num = (id) => (typeof a[id]?.numericValue === 'number' ? a[id].numericValue : null);
  const items = a['network-requests']?.details?.items ?? [];
  const lcpEl = a['largest-contentful-paint-element']?.details?.items?.[0]?.items?.[0]?.node?.selector
    ?? a['lcp-breakdown-insight']?.details?.items?.find?.((i) => i.type === 'node')?.selector
    ?? '';
  const u = new URL(job.url);
  return {
    site_id: job.site_id,
    run_at: new Date().toISOString().slice(0, 19).replace('T', ' '),
    url: job.url,
    path: u.pathname || '/',
    device: job.device,
    runs,
    score: lhr?.categories?.performance?.score != null ? Math.round(lhr.categories.performance.score * 100) : null,
    a11y_score: lhr?.categories?.accessibility?.score != null ? Math.round(lhr.categories.accessibility.score * 100) : null,
    fcp: num('first-contentful-paint'),
    lcp: num('largest-contentful-paint'),
    cls: num('cumulative-layout-shift'),
    tbt: num('total-blocking-time'),
    ttfb: num('server-response-time'),
    speed_index: num('speed-index'),
    page_bytes: num('total-byte-weight') != null ? Math.round(num('total-byte-weight')) : null,
    requests: items.length || null,
    weight_by_type: lhr && !lhr.runtimeError ? JSON.stringify(weightByType(lhr)) : '',
    lcp_element: String(lcpEl).slice(0, 300),
    opportunities: JSON.stringify(lhr ? opportunities(lhr) : []),
    a11y_issues: JSON.stringify(lhr ? a11yIssues(lhr) : []),
    error: String(error || lhr?.runtimeError?.message || '').slice(0, 1000),
    source: 'local',
    run_id: runId,
  };
}

/** The timeline behind a run, for the lab debug page; null when the run failed. */
export function toDebugRow(job, lhr, runId, runAt) {
  if (!lhr || lhr.runtimeError) return null;
  const consoleMessages = lhr.__console;
  delete lhr.__console;
  return {
    site_id: job.site_id,
    run_id: runId,
    run_at: runAt,
    data: JSON.stringify(debugData(lhr, { ConsoleMessages: consoleMessages })),
    report: JSON.stringify(slimReport(lhr)),
  };
}

async function insert(row, table = 'lab_runs') {
  // Skipping unknown fields lets a newer worker write to a table whose new column isn't added yet.
  const qs = new URLSearchParams({ query: `INSERT INTO ${table} FORMAT JSONEachRow`, database: CH_DB, input_format_skip_unknown_fields: '1' });
  const res = await fetch(`${CH_URL}/?${qs}`, {
    method: 'POST',
    headers: { 'X-ClickHouse-User': CH_USER, 'X-ClickHouse-Key': CH_PASS, 'Content-Type': 'application/x-ndjson' },
    body: JSON.stringify(row),
  });
  if (!res.ok) throw new Error(`ClickHouse insert failed: ${res.status} ${await res.text()}`);
}

export async function handle(job, multiplier = 4) {
  const runs = Math.max(1, Math.min(MAX_RUNS, Number(job.runs) || 3));
  const lhrs = [];
  let lastError = '';
  for (let i = 0; i < runs; i++) {
    try {
      lhrs.push(await runOnce(job.url, job.device, multiplier));
    } catch (e) {
      lastError = e.message;
      log('run failed', job.url, e.message);
    }
  }
  const lhr = lhrs.length ? medianRun(lhrs) : null;
  const runId = lhr && !lhr.runtimeError ? randomUUID() : '';
  const row = toRow(job, lhr, lhrs.length, lhr ? '' : lastError || 'All runs failed', runId);
  const debug = runId ? toDebugRow(job, lhr, runId, row.run_at) : null;
  const benchmarks = lhrs.map((l) => l?.environment?.benchmarkIndex).filter((b) => b > 0);
  return { row, debug, benchmarks };
}

/** The host speed from recent runs (it varies run to run on shared CPUs), and the slowdown that follows. */
async function calibration(redis) {
  const recent = (await redis.lRange(BENCHMARKS, 0, 29).catch(() => [])).map(Number);
  const index = median(recent);
  return { index, multiplier: cpuMultiplier(index), fixed: !!FIXED_MULTIPLIER };
}

async function recordBenchmarks(redis, values, multiplier) {
  if (!values.length) return;
  await redis.lPush(BENCHMARKS, values.map((v) => String(Math.round(v))));
  await redis.lTrim(BENCHMARKS, 0, 29);
  const c = await calibration(redis);
  // Shown on the status page, so people can see why mobile TBT reads as it does.
  await redis.set(CALIBRATION, JSON.stringify({ ...c, target: TARGET_BENCHMARK, lastMultiplier: multiplier, at: Math.floor(Date.now() / 1000) }));
}

async function main() {
  const redis = createClient({ url: env('REDIS_URL', 'redis://redis:6379') });
  redis.on('error', (e) => log('redis error', e.message));
  await redis.connect();
  log(`lab worker ready; waiting on ${QUEUE} (throttling: ${THROTTLING})`);

  let stopping = false;
  for (const sig of ['SIGINT', 'SIGTERM']) process.on(sig, () => { stopping = true; log('stopping after current job'); });

  // The status page reads this to tell a worker that's waiting from one that's gone.
  const beat = () => redis.set('perf:heartbeat:lab-worker', String(Math.floor(Date.now() / 1000))).catch(() => {});
  while (!stopping) {
    await beat();
    const item = await redis.blPop(QUEUE, 5);
    if (!item) continue;
    let job;
    try { job = JSON.parse(item.element); } catch { log('bad job', item.element); continue; }
    const t0 = Date.now();
    log('testing', job.device, job.url);
    const { multiplier } = job.device === 'desktop' ? { multiplier: 1 } : await calibration(redis);
    const { row, debug, benchmarks } = await handle(job, multiplier);
    await recordBenchmarks(redis, benchmarks, multiplier).catch((e) => log('calibration not saved', e.message));
    try {
      // The timeline first, so a run never links to one that isn't there.
      if (debug) {
        try { await insert(debug, 'lab_debug'); } catch (e) { log('timeline not saved', e.message); row.run_id = ''; }
      }
      await insert(row);
      log('done', job.url, `cpu=${multiplier}x score=${row.score} lcp=${Math.round(row.lcp ?? 0)}ms in ${Math.round((Date.now() - t0) / 1000)}s`, row.error);
    } catch (e) {
      log(e.message);
    }
  }
  await redis.quit();
}

if (import.meta.url === `file://${process.argv[1]}`) {
  main().catch((e) => { console.error(e); process.exit(1); });
}
