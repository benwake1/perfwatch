// cd lab-worker && npm test
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { cpuMultiplier, labConfig, median, TARGET_BENCHMARK, throttlingOf, toRow } from '../worker.js';

test('a fast desktop host keeps about the usual 4x', () => {
  assert.equal(cpuMultiplier(1800, null), 4);
});

test('a host already at phone speed is not slowed further', () => {
  assert.equal(cpuMultiplier(300, null), 1);
  assert.equal(cpuMultiplier(TARGET_BENCHMARK, null), 1);
  assert.equal(cpuMultiplier(900, null), 2);
});

test('unmeasured hosts use Lighthouse’s default; a fixed setting wins', () => {
  assert.equal(cpuMultiplier(null, null), 4);
  assert.equal(cpuMultiplier(300, 2.5), 2.5);
});

test('median ignores junk', () => {
  assert.equal(median([400, 190, 0, NaN, 300]), 300);
  assert.equal(median([200, 400]), 300);
  assert.equal(median([]), null);
});

test('mobile config carries the multiplier; desktop stays as Lighthouse sets it', () => {
  const mobile = labConfig('mobile', 1.5);
  assert.equal(mobile.settings.throttling.cpuSlowdownMultiplier, 1.5);
  assert.equal(mobile.settings.throttling.rttMs, 150);
  assert.match(mobile.settings.emulatedUserAgent, /PerfWatch-Lab/);
  assert.equal(labConfig('desktop', 3).settings.throttling.cpuSlowdownMultiplier, 1);
});

test('each job runs with the throttling method it asks for, and records it', () => {
  assert.equal(throttlingOf({ throttling: 'devtools' }), 'devtools');
  assert.equal(throttlingOf({ throttling: 'bogus' }), 'simulate');
  assert.equal(throttlingOf({}), 'simulate');
  assert.equal(labConfig('mobile', 2, {}, 'devtools').settings.throttlingMethod, 'devtools');
  assert.equal(labConfig('desktop', 1).settings.throttlingMethod, 'simulate');
  const job = { site_id: 1, url: 'https://shop.example/', device: 'mobile', throttling: 'devtools' };
  assert.equal(toRow(job, null, 0, 'x').throttling, 'devtools');
});

test('a competitor job is marked in its row, anything else is a local run', () => {
  const job = { site_id: 1, url: 'https://rival.example/', device: 'mobile' };
  assert.equal(toRow({ ...job, source: 'competitor' }, null, 0, 'x').source, 'competitor');
  assert.equal(toRow(job, null, 0, 'x').source, 'local');
  assert.equal(toRow({ ...job, source: 'psi' }, null, 0, 'x').source, 'local');
});
