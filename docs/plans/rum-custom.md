# Custom timings and dimensions (rum-custom)

Sites can send their own timings and labels with each RUM page view, see them on a new **Custom timings** page, and filter any dashboard by a label.

## What was built

- **rum.js** (`rum/src/index.js`; the build output is not committed, the Docker image builds it with `npm run build`)
  - `PerfWatch.timing(name, ms)` and `perfwatch.timing(...)`. `perfwatch` is an alias of `PerfWatch`.
  - `performance.measure('pw:name')` entries are collected automatically. The `pw:` prefix is stripped.
  - `PerfWatch.dimension(key, value)` and `<meta name="perfwatch:dim:key" content="value">`.
  - Beacon fields: `ct` (`{name: ms}`) and `cd` (`{key: value}`). Both are left out of the beacon when empty.
  - Limits: 10 timings and 5 dimensions per page view. Timing names are lower-cased to `[a-z0-9_.-]`, ≤40 chars. Dimension keys are `[a-z0-9_-]`, ≤32 chars. Values are 0–120000 ms for timings and ≤100 chars for dimensions.
  - If the beacon has already gone, the next hide/pagehide sends the same page view again with the update (the warehouse keeps the newest copy). Calls while the page is already hidden re-send straight away.
  - In a single-page app (`&spa=1`), dimensions carry over to later page views. Timings belong to the page view that was current when they were recorded (and `pw:` measures to the one they ended in).
  - Calls from a page view that was not sampled do nothing.
- **Server**
  - `BeaconRow::customTimings()` / `customDims()` / `customName()` re-validate everything. The row carries `custom_timings` and `custom_dims` only when non-empty. An empty PHP array would reach ClickHouse as `[]`, not `{}`.
  - Migration `2026_11_29_000005_add_custom_timings_and_dims.php` and `docker/clickhouse/init.sql`: `custom_timings Map(LowCardinality(String), UInt32)` and `custom_dims Map(LowCardinality(String), String)`.
  - `Filters`: `?dim.plan=pro`, up to 3 at once, key `[a-z0-9_-]{1,32}`, value ≤100.
    - PHP rewrites the dot in `$_GET`, so they are read from the raw query string.
    - SQL is `custom_dims[{fdk_0:String}] = {fdv_0:String}`. Key and value are both bound parameters, so nothing is interpolated.
    - They live in `Filters::$active` as `dim.plan`, so chips, "Clear all", shared links, the MCP scope and the release-review cache key all work unchanged.
  - `Metrics`: `customTimings()`, `customTimingTrend()`, `customTimingBy()`, `customDimensions()`, `byDimension()`. `filterOptions()` now also returns `dim.<key>` option lists (top 5 keys, 25 values each) for the filter bar.
- **UI**
  - New page `/sites/{site}/custom` ("Custom timings", Explore group). It shows a table of timings (views, p75, median, p95) and a p75/median trend for the selected timing. It also shows the selected timing split by a chosen dimension (click a value to filter by it) and a list of dimensions and values.
  - The filter bar shows a dropdown for each custom dimension seen in the range. The filter works on every dashboard page.
  - The Install page has a new section "4. Custom timings and dimensions".
- **MCP**: `metric-breakdown` accepts `by=custom_dimension` plus `dimension=<key>`.

## Using it

```html
<meta name="perfwatch:dim:experiment" content="new-header">
<script>
  performance.mark('search-start');
  // ... later
  performance.measure('pw:search', 'search-start');   // sent as "search"
  PerfWatch.timing('checkout.address', 412);          // ms
  PerfWatch.dimension('plan', 'pro');                 // label this page view
</script>
```

Then open `/sites/<id>/custom`, or filter any page with `?dim.plan=pro`.

## Deploy notes

Run `php artisan migrate`. This is the ClickHouse ALTER and adds two columns. rum.js needs rebuilding as normal. Old rum.js copies keep working, and a beacon without `ct`/`cd` is unchanged.

## Tests

`src/tests/Feature/CustomTimingsTest.php` (9 tests) covers parsing and caps, the filter SQL (bound parameters, hostile keys and values, the 3-filter limit), the Custom page with and without data, dashboard filtering and a real ClickHouse round trip. `McpTest::test_breakdown_by_a_custom_dimension` covers the MCP option. The repo has no rum.js test harness (rum has no test script and its dependencies are not installed here). The new client logic was exercised once with a stubbed-DOM script run under node. This was not committed.

## Suggested README / Help / glossary wording

- **README (features)**: "Custom timings and dimensions: send your own milliseconds with `PerfWatch.timing()` or `performance.measure('pw:…')`, label page views with `PerfWatch.dimension()` or a `perfwatch:dim:*` meta tag, and filter every dashboard by those labels."
- **Help, Custom timings page**: "Your own numbers. Timings are what your pages measure and send themselves (up to 10 per page view, 0–120 s). Dimensions are labels such as plan or experiment (up to 5 per page view). Click a timing to see its trend and compare its values across a dimension. Pick a dimension in the filter bar to see any page for just that group."
- **Glossary**: *Custom timing*: a duration your site measures and sends itself, shown as p75 and median. *Custom dimension*: a label your site puts on a page view, usable as a filter. Keep personal data (emails, ids) out of values.
