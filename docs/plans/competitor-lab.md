# Competitor lab tests

## What it does
A per-site setting, **Also lab-test the competitors** (Site settings, under the competitor list; off by default). When on, the homepages of the first 5 competitors in the site's competitor list are Lighthouse-tested once a day at 03:17 UTC, mobile only, or mobile and desktop with **Test desktop as well**. The Lab page shows a **Competitors** section: the site's homepage against each competitor (score, LCP, TBT, CLS, page weight, time tested) per device, and a 30-day score trend.

## How it works
- `perf:lab-competitors` (scheduled daily 03:17, `routes/console.php`) calls `App\Support\LabCompetitors::queue()`. Nothing is queued unless `sites.lab_competitors` is true. Jobs go on the normal lab queue (so they share the worker's capacity) with `source: 'competitor'`, 3 runs, and the current throttling method.
- Competitors are the existing `sites.competitors` list (also used for CrUX). Only the origin is used and the test is of `origin/`. At most `LabCompetitors::MAX` (5) are tested, so a daily cost is at most 5 x devices x 3 Lighthouse runs.
- The worker (`lab-worker/worker.js` `toRow`) writes `source = 'competitor'` for such jobs (else `local`). No new ClickHouse column, so no ClickHouse migration or `init.sql` change: `source` is already a `LowCardinality(String)`. The competitor's URL is in `url`.
- Postgres migration `2026_11_29_000008_add_site_lab_competitors` adds `lab_competitors` and `lab_competitors_desktop` to `sites`.
- The comparison only uses runs with the current throttling method, for the site and the competitors alike, so it stays like for like.

## What keeps competitor rows out of the site's results
`lab_runs` queries that already filtered `source = 'local'` are unaffected (LabBudgets, PageWeight, Report, labHistory, labWeights, staging-check baselines, SystemStatus). Queries with no source filter got `source != 'competitor'`: `LabRegressions::assess` (alerts, digest, notices), `Metrics::labVsField` (overview, Lab page, MCP, SiteData), `Metrics::labScores`, `Metrics::labRunsWithTimeline`, and the CSV export. `Backup` still copies the whole table, which is right. A new query on `lab_runs` for the site's own results must filter on source.

## Notes and limits
- Competitor runs write a `lab_debug` timeline like other runs, so they are viewable by run id only; they appear in no list.
- The worker change is one line. The lab-ssrf session is changing the same worker, so it should merge cleanly, but check `toRow`.
- Competitor sites are fetched by the lab worker, so the private-address block from lab-ssrf applies to them too.
- Turning the setting off stops new tests. Old rows stay for the 30-day trend and disappear from the page when the setting is off and no competitor results remain in 30 days.

## Suggested README / Help wording
**Settings (Site settings, Lab):** "Also lab-test the competitors: once a day, at a quiet time, PerfWatch runs the same lab test on the homepage of each competitor listed above (the first 5), mobile only unless you tick desktop. The Lab page then compares your homepage with theirs: score, LCP, TBT, CLS, page weight and a 30-day score trend. Their results are kept apart and never affect your scores, alerts, budgets or reports. Each competitor adds three Lighthouse runs per device per day."

**Help, Lab tests:** "Competitors: with lab tests of competitors on, the bottom of the Lab page compares your homepage against each competitor's, tested the same way (same throttling) once a day."
