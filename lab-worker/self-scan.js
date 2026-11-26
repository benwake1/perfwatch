// Scan pages with the same checks as a site scan and print what fails, for
// checking PerfWatch's own pages (open them through a share link, so no
// sign-in is needed). Exits 1 on serious or critical failures. Rules that are
// only AAA are summed up on one line; --aaa lists them too.
//   node self-scan.js [--aaa] 'http://app:8080/share/<token>?to=/sites/1/accessibility' [more URLs]
import { lookup } from 'node:dns/promises';
import { ruleOutcomes, scanPage } from './a11y.js';
import { createGuard } from './ipguard.js';

const aaa = process.argv.includes('--aaa');
const urls = process.argv.slice(2).filter((a) => a !== '--aaa');
// Only at AAA: an AAA level tag and no A or AA one (a rule covering both counts as A or AA).
const aaaOnly = (r) => (r.tags ?? []).some((t) => /^wcag2(1|2)?aaa$/.test(t)) && !(r.tags ?? []).some((t) => /^wcag2(1|2)?a{1,2}$/.test(t));
if (!urls.length) {
  console.error('Usage: node self-scan.js [--aaa] <url> [url...]');
  process.exit(2);
}
let blocking = 0;
for (const given of urls) {
  // Chrome forces https for the bare hostname "app" (.app is on the HSTS preload list), so go by its IP address.
  const u = new URL(given);
  if (!/^[\d.]+$/.test(u.hostname) && !u.hostname.includes('.')) u.hostname = (await lookup(u.hostname, { family: 4 })).address;
  const url = u.toString();
  for (const device of ['desktop', 'mobile']) {
    try {
      const guard = createGuard({ allow: [u.hostname, ...(process.env.LAB_ALLOW_PRIVATE_HOSTS ?? '').split(',').filter(Boolean)] });
      const started = Date.now();
      const { results } = await scanPage(url, device, { guard, log: (...a) => console.error(...a) });
      const failing = results.violations;
      // Share tokens are masked, so the output can go in CI logs.
      console.log(`\n${device} ${given.replace(/\/share\/[A-Za-z0-9]{20,}/, '/share/TOKEN')}: ${failing.length} failing rules, ${results.incomplete.length} to check, ${ruleOutcomes(results).filter((r) => r.outcome === 'pass').length} passed`);
      const steps = Object.entries(results.signals?.steps ?? {}).map(([k, ms]) => `${k} ${ms}`).join(', ');
      console.log(`  ${Date.now() - started} ms${steps ? ` (steps, ms: ${steps})` : ''}`);
      const quiet = aaa ? [] : failing.filter(aaaOnly);
      if (quiet.length) console.log(`  · AAA only (not PerfWatch's target; --aaa lists them): ${quiet.map((r) => `${r.id} (${r.nodes.length})`).join(', ')}`);
      for (const r of failing.filter((x) => !quiet.includes(x))) {
        // Blocking: serious or critical, at WCAG A or AA (PerfWatch's own target). AAA and best practice are listed, not counted.
        const aa = (r.tags ?? []).some((t) => /^wcag2(1|2)?a{1,2}$/.test(t));
        const serious = aa && (r.impact === 'serious' || r.impact === 'critical');
        if (serious) blocking++;
        console.log(`  ${serious ? '✗' : '·'} ${r.impact ?? ''} ${r.id}: ${r.help} (${r.nodes.length})`);
        for (const n of r.nodes.slice(0, 3)) console.log(`      ${[].concat(...n.target).join(' >>> ')}`);
      }
    } catch (e) {
      console.log(`\n${device} ${given.replace(/\/share\/[A-Za-z0-9]{20,}/, '/share/TOKEN')}: scan failed: ${e.message.replace(/\/share\/[A-Za-z0-9]{20,}/g, '/share/TOKEN')}`);
      blocking++;
    }
  }
}
process.exit(blocking ? 1 : 0);
