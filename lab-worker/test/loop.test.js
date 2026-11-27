// The job loop: accessibility scans several at once, lab tests and PDFs alone.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { concurrencyOf, runLoop, runsAlone } from '../worker.js';

const queues = { pdf: 'pdf', lab: 'lab', a11y: 'a11y' };

/** Redis lists in memory, with the calls the loop makes. */
function fakeRedis(lists) {
  return {
    lists,
    async blPop(keys) {
      for (const k of keys) if (lists[k]?.length) return { key: k, element: lists[k].shift() };
      await new Promise((r) => setTimeout(r, 5));
      return null;
    },
    async lPop(k) { return lists[k]?.shift() ?? null; },
    async lLen(k) { return lists[k]?.length ?? 0; },
  };
}

/**
 * Runs the loop until every job is done. Each job takes `ms`; jobs can add
 * more to a queue as they start (`adds`). Returns what ran alongside what.
 */
async function run(lists, { concurrency, ms = 30, adds = {} } = {}) {
  const redis = fakeRedis(Object.fromEntries(Object.entries(lists).map(([k, jobs]) => [k, jobs.map((j) => JSON.stringify(j))])));
  const active = new Set();
  const events = [];
  let peak = 0;
  let done = 0;
  const total = () => Object.values(lists).flat().length + Object.values(adds).flat().length;
  await runLoop({
    redis, queues, concurrency, idleMs: 5, blockSec: 0,
    stopping: () => done === total(),
    handle: async (queue, job) => {
      events.push({ start: job.id, queue, alongside: [...active] });
      active.add(job.id);
      peak = Math.max(peak, [...active].length);
      for (const [q, more] of Object.entries(adds[job.id] ?? {})) redis.lists[q].push(...more.map((j) => JSON.stringify(j)));
      await new Promise((r) => setTimeout(r, job.ms ?? ms));
      active.delete(job.id);
      done++;
    },
  });
  return { events, peak, done, startOf: (id) => events.find((e) => e.start === id) };
}

const scans = (n, extra = {}) => Array.from({ length: n }, (_, i) => ({ id: `s${i + 1}`, ...extra }));

test('accessibility scans run up to the limit at once', async () => {
  const r = await run({ pdf: [], lab: [], a11y: scans(7) }, { concurrency: 3 });
  assert.equal(r.done, 7);
  assert.equal(r.peak, 3);
  const one = await run({ pdf: [], lab: [], a11y: scans(3) }, { concurrency: 1 });
  assert.equal(one.peak, 1, 'one at a time when the limit is 1');
});

test('a lab test or PDF never runs alongside a scan, and goes before the scans still queued', async () => {
  // s1 starts, then a lab test and a PDF arrive while it runs.
  const r = await run({ pdf: [], lab: [], a11y: scans(6) }, { concurrency: 3, adds: { s1: { lab: [{ id: 'lab1' }], pdf: [{ id: 'pdf1' }] } } });
  assert.equal(r.done, 8);
  for (const id of ['lab1', 'pdf1']) assert.deepEqual(r.startOf(id).alongside, [], `${id} runs alone`);
  for (const e of r.events.filter((x) => x.queue === 'a11y')) assert.ok(!e.alongside.some((id) => id.startsWith('lab') || id.startsWith('pdf')));
  const order = r.events.map((e) => e.start);
  assert.ok(order.indexOf('lab1') < order.indexOf('s6') && order.indexOf('pdf1') < order.indexOf('s6'), `waiting jobs go before later scans: ${order.join(' ')}`);
  assert.ok(order.indexOf('pdf1') < order.indexOf('lab1'), 'PDFs before lab tests, as before');
});

test('a scan that records flashes runs with no other', async () => {
  const flash = { id: 'flash', flashes: true, tier: 'full' };
  const r = await run({ pdf: [], lab: [], a11y: [...scans(2), flash, ...scans(2).map((s) => ({ ...s, id: `${s.id}b` }))] }, { concurrency: 3 });
  assert.equal(r.done, 5);
  assert.deepEqual(r.startOf('flash').alongside, []);
  assert.ok(r.events.every((e) => !e.alongside.includes('flash')), 'and nothing starts while it runs');
});

test('a failed scan does not stop the others', async () => {
  const redis = fakeRedis({ pdf: [], lab: [], a11y: ['{"id":"bad"}', 'not json', '{"id":"ok"}'] });
  const seen = [];
  const logged = [];
  let handled = 0;
  await runLoop({
    redis, queues, concurrency: 2, idleMs: 5, blockSec: 0, log: (...a) => logged.push(a.join(' ')),
    stopping: () => handled === 2 && !redis.lists.a11y.length,
    handle: async (q, job) => { seen.push(job.id); handled++; if (job.id === 'bad') throw new Error('boom'); },
  });
  assert.deepEqual(seen.sort(), ['bad', 'ok']);
  assert.ok(logged.some((l) => l.includes('boom')) && logged.some((l) => l.includes('bad job')));
});

test('runsAlone and concurrencyOf', () => {
  assert.equal(runsAlone({ flashes: true }), true);
  assert.equal(runsAlone({ flashes: true, tier: 'light' }), false, 'light pages record no flashes');
  assert.equal(runsAlone({ flashes: false, tier: 'full' }), false);
  assert.deepEqual(['2', '4', '0', '-1', 'x', '', '20', '3.7'].map(concurrencyOf), [2, 4, 1, 1, 1, 1, 8, 3]);
});
