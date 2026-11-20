<?php

namespace App\Support;

use App\Models\Site;

/** Every ClickHouse query behind the dashboard. All field queries honour the filter bar. */
class Metrics
{
    public const METRICS = ['lcp', 'inp', 'cls', 'fcp', 'ttfb'];

    public const CORE = ['lcp', 'inp', 'cls'];

    /** Histogram bucket width and cap per metric. */
    private const BUCKETS = [
        'lcp' => [250, 8000], 'fcp' => [250, 6000], 'ttfb' => [100, 3000],
        'inp' => [25, 1000], 'cls' => [0.025, 0.5],
    ];

    private array $p;

    public function __construct(private ClickHouse $ch, private Site $site, private Filters $f)
    {
        $this->p = $f->params($site->id);
    }

    private static function check(string $metric): string
    {
        if (! in_array($metric, self::METRICS, true)) {
            throw new \InvalidArgumentException("Unknown metric $metric");
        }

        return $metric;
    }

    /** p75 plus good / needs improvement / poor counts for each metric. */
    private function ratingColumns(array $metrics = self::METRICS): string
    {
        $cols = [];
        foreach ($metrics as $m) {
            [$good, $poor] = config("perf.thresholds.$m");
            $cols[] = "quantileTDigest(0.75)($m) AS $m";
            $cols[] = "countIf($m IS NOT NULL) AS {$m}_n";
            $cols[] = "countIf($m <= $good) AS {$m}_good";
            $cols[] = "countIf($m > $poor) AS {$m}_poor";
        }

        return implode(",\n", $cols);
    }

    // ----- Overview -----------------------------------------------------

    public function summary(): array
    {
        return $this->ch->select("
            SELECT count() AS views, round(sum(1 / greatest(sample_rate, 0.001))) AS est_views, uniqExact(path) AS pages, {$this->ratingColumns()}
            FROM pageviews FINAL WHERE {$this->f->where()}
        ", $this->p)[0] ?? ['views' => 0];
    }

    public function previousSummary(): array
    {
        return $this->ch->select("
            SELECT count() AS views, {$this->ratingColumns()}
            FROM pageviews FINAL WHERE {$this->f->previousWhere()}
        ", $this->p)[0] ?? ['views' => 0];
    }

    /** p75 and rating split for every metric per bucket (5 minutes to a day, by range). */
    public function trend(): array
    {
        $bucket = $this->f->bucketSql();

        $rows = $this->ch->select("
            SELECT $bucket AS t, count() AS views, {$this->ratingColumns()}
            FROM pageviews FINAL WHERE {$this->f->where()}
            GROUP BY t ORDER BY t
        ", $this->p);

        return $rows ? $this->fill($rows) : [];
    }

    /**
     * The same slots for the period just before, shifted forward so slot i of
     * both lines up. Each row's 'pt' is the real time of that earlier slot.
     */
    public function previousTrend(): array
    {
        $shift = $this->f->end() - $this->f->start();
        $bucket = $this->f->bucketSql("(started_at + INTERVAL $shift SECOND)");

        $rows = $this->ch->select("
            SELECT $bucket AS t, count() AS views, {$this->ratingColumns()}
            FROM pageviews FINAL WHERE {$this->f->previousWhere()}
            GROUP BY t ORDER BY t
        ", $this->p);
        if (! $rows) {
            return [];
        }

        $filled = $this->fill($rows);
        foreach ($filled as &$r) {
            $len = strlen($r['t']) > 10 ? 16 : 10;
            $r['pt'] = substr(gmdate('Y-m-d H:i', strtotime($r['t'].' UTC') - $shift), 0, $len);
        }

        return $filled;
    }

    /**
     * One row per slot across the whole range, empty ones included, so the
     * x-axis is a real timeline and release markers sit at their real time.
     */
    private function fill(array $rows, array $empty = ['views' => 0]): array
    {
        $byLabel = [];
        foreach ($rows as $r) {
            $byLabel[substr((string) $r['t'], 0, 16)] = $r;
        }
        $filled = [];
        foreach ($this->f->bucketLabels() as $label) {
            $filled[] = $byLabel[$label] ?? ['t' => $label] + $empty;
        }

        return $filled;
    }

    /** Average LCP parts per slot, for the parts-over-time chart. */
    public function lcpPartsTrend(): array
    {
        $rows = $this->ch->select("
            SELECT {$this->f->bucketSql()} AS t, count() AS n,
                round(avg(lcp_ttfb)) AS ttfb, round(avg(lcp_load_delay)) AS load_delay,
                round(avg(lcp_load_time)) AS load_time, round(avg(lcp_render_delay)) AS render_delay
            FROM pageviews FINAL
            WHERE {$this->f->where()} AND lcp IS NOT NULL AND lcp_ttfb IS NOT NULL
            GROUP BY t ORDER BY t
        ", $this->p);

        return $rows ? $this->fill($rows, ['n' => 0]) : [];
    }

    /** Average INP phases per slot. */
    public function inpPhasesTrend(): array
    {
        $rows = $this->ch->select("
            SELECT {$this->f->bucketSql()} AS t, count() AS n,
                round(avg(inp_input_delay)) AS input_delay, round(avg(inp_processing)) AS processing, round(avg(inp_presentation)) AS presentation
            FROM pageviews FINAL
            WHERE {$this->f->where()} AND inp IS NOT NULL
            GROUP BY t ORDER BY t
        ", $this->p);

        return $rows ? $this->fill($rows, ['n' => 0]) : [];
    }

    // ----- Breakdowns ---------------------------------------------------

    /** One metric split by a column: views, p75, good and poor share. */
    public function byColumn(string $metric, string $column, int $limit = 12): array
    {
        $metric = self::check($metric);
        $allowed = ['template', 'device', 'browser', 'country', 'connection', 'nav_type', 'path', 'release', 'inp_type', 'inp_load_state', 'cacheable'];
        if (! in_array($column, $allowed, true)) {
            throw new \InvalidArgumentException("Unknown column $column");
        }

        return $this->ch->select("
            SELECT if($column = '', '(not set)', $column) AS value, count() AS views, round(sum(1 / greatest(sample_rate, 0.001))) AS est_views, {$this->ratingColumns([$metric])}
            FROM pageviews FINAL
            WHERE {$this->f->where()} AND $metric IS NOT NULL
            GROUP BY value ORDER BY views DESC LIMIT $limit
        ", $this->p);
    }

    /**
     * p75 per slot for each value of a breakdown, for the sparklines next to
     * each row. Returns value => list of p75s (null where there were no views).
     */
    public function byColumnTrend(string $metric, string $column, array $values): array
    {
        $metric = self::check($metric);
        $values = array_values(array_filter($values, fn ($v) => $v !== '(not set)'));
        if (! $values || ! in_array($column, ['template', 'device', 'browser', 'country', 'connection', 'nav_type', 'path', 'release', 'inp_type', 'inp_load_state', 'cacheable'], true)) {
            return [];
        }

        $rows = $this->ch->select("
            SELECT $column AS value, {$this->f->bucketSql()} AS t, quantileTDigest(0.75)($metric) AS p75
            FROM pageviews FINAL
            WHERE {$this->f->where()} AND $metric IS NOT NULL AND $column IN {spark_values:Array(String)}
            GROUP BY value, t
        ", $this->p + ['spark_values' => $values]);

        $byValue = [];
        foreach ($rows as $r) {
            $byValue[$r['value']][substr((string) $r['t'], 0, 16)] = $r['p75'];
        }
        $labels = $this->f->bucketLabels();
        $out = [];
        foreach ($byValue as $value => $points) {
            $out[$value] = array_map(fn ($l) => $points[$l] ?? null, $labels);
        }

        return $out;
    }

    /** Core Web Vitals for each page type on each device, for the overview heatmap. */
    public function heatmap(int $types = 10): array
    {
        return $this->ch->select("
            SELECT template AS type, device, count() AS views, {$this->ratingColumns(self::CORE)}
            FROM pageviews FINAL
            WHERE {$this->f->where()} AND template IN (
                SELECT template FROM pageviews FINAL WHERE {$this->f->where()} GROUP BY template ORDER BY count() DESC LIMIT $types
            )
            GROUP BY type, device
        ", $this->p);
    }

    /** Core Web Vitals per page type, for the overview. */
    public function pageTypes(int $limit = 12): array
    {
        return $this->ch->select("
            SELECT template AS value, count() AS views, round(sum(1 / greatest(sample_rate, 0.001))) AS est_views, {$this->ratingColumns(self::CORE)}
            FROM pageviews FINAL WHERE {$this->f->where()}
            GROUP BY value ORDER BY views DESC LIMIT $limit
        ", $this->p);
    }

    public function histogram(string $metric): array
    {
        $metric = self::check($metric);
        [$width, $cap] = self::BUCKETS[$metric];

        return $this->ch->select("
            SELECT least(floor($metric / $width) * $width, $cap) AS bucket, count() AS n
            FROM pageviews FINAL
            WHERE {$this->f->where()} AND $metric IS NOT NULL
            GROUP BY bucket ORDER BY bucket
        ", $this->p);
    }

    /** All URLs, busiest first. */
    public function pages(int $limit = 200): array
    {
        return $this->ch->select("
            SELECT path, anyHeavy(template) AS template, count() AS views, round(sum(1 / greatest(sample_rate, 0.001))) AS est_views, {$this->ratingColumns(['lcp', 'inp', 'cls', 'ttfb'])}
            FROM pageviews FINAL WHERE {$this->f->where()}
            GROUP BY path ORDER BY views DESC LIMIT $limit
        ", $this->p);
    }

    /**
     * TTFB and LCP for pages that can and can't use the full-page cache, from
     * the page-cacheable meta tag. Empty when the site doesn't send it.
     */
    public function cacheSplit(): array
    {
        return $this->ch->select("
            SELECT cacheable AS value, count() AS views, {$this->ratingColumns(['ttfb', 'lcp'])}
            FROM pageviews FINAL
            WHERE {$this->f->where()} AND cacheable != ''
            GROUP BY value
        ", $this->p);
    }

    // ----- Cache --------------------------------------------------------

    /** Served from a cache layer: a hit, or a stale copy served while it refreshes. */
    private const CACHED = "(cdn_cache IN ('hit', 'stale') OR server_cache IN ('hit', 'stale'))";

    private const REPORTED = "(cdn_cache != '' OR server_cache != '')";

    /** Hit rates per layer, plus the browser's own back/forward cache and prerendering. */
    public function cacheSummary(): array
    {
        $c = self::CACHED;
        $r = self::REPORTED;

        return $this->ch->select("
            SELECT count() AS views, countIf($r) AS reported, countIf($c) AS cached,
                countIf(cdn_cache != '') AS cdn_n, countIf(cdn_cache IN ('hit', 'stale')) AS cdn_hit,
                countIf(cdn_cache = 'miss') AS cdn_miss, countIf(cdn_cache = 'bypass') AS cdn_bypass, countIf(cdn_cache = 'stale') AS cdn_stale,
                countIf(server_cache != '') AS server_n, countIf(server_cache IN ('hit', 'stale')) AS server_hit,
                countIf(server_cache = 'miss') AS server_miss, countIf(server_cache = 'bypass') AS server_bypass, countIf(server_cache = 'stale') AS server_stale,
                countIf(nav_type = 'back-forward-cache') AS bfcache, countIf(nav_type IN ('prerender', 'restore')) AS prerender,
                countIf(cacheable = 'cacheable') AS cacheable_n, countIf(cacheable = 'cacheable' AND $r AND NOT $c) AS cacheable_missed,
                quantileTDigestIf(0.75)(ttfb, $c) AS ttfb_hit, quantileTDigestIf(0.75)(ttfb, $r AND NOT $c) AS ttfb_miss,
                quantileTDigestIf(0.75)(lcp, $c) AS lcp_hit, quantileTDigestIf(0.75)(lcp, $r AND NOT $c) AS lcp_miss
            FROM pageviews FINAL WHERE {$this->f->where()}
        ", $this->p)[0] ?? ['views' => 0];
    }

    /** Hit rate per slot for each layer, over page views that reported one. */
    public function cacheTrend(): array
    {
        $rows = $this->ch->select("
            SELECT {$this->f->bucketSql()} AS t, countIf(".self::REPORTED.") AS reported,
                round(100 * countIf(".self::CACHED.') / nullIf(countIf('.self::REPORTED."), 0), 1) AS any,
                round(100 * countIf(cdn_cache IN ('hit', 'stale')) / nullIf(countIf(cdn_cache != ''), 0), 1) AS cdn,
                round(100 * countIf(server_cache IN ('hit', 'stale')) / nullIf(countIf(server_cache != ''), 0), 1) AS server
            FROM pageviews FINAL WHERE {$this->f->where()}
            GROUP BY t ORDER BY t
        ", $this->p);

        return $rows ? $this->fill($rows, ['reported' => 0, 'any' => null, 'cdn' => null, 'server' => null]) : [];
    }

    /** Per page type: how often it's served from cache, and TTFB / LCP p75 for hits and misses. */
    public function cacheByType(int $limit = 30): array
    {
        $c = self::CACHED;
        $r = self::REPORTED;

        return $this->ch->select("
            SELECT template AS type, count() AS views, countIf($r) AS reported, countIf($c) AS cached,
                countIf(cacheable = 'cacheable') AS cacheable_n,
                quantileTDigestIf(0.75)(ttfb, $c) AS ttfb_hit, quantileTDigestIf(0.75)(ttfb, $r AND NOT $c) AS ttfb_miss,
                quantileTDigestIf(0.75)(lcp, $c) AS lcp_hit, quantileTDigestIf(0.75)(lcp, $r AND NOT $c) AS lcp_miss
            FROM pageviews FINAL WHERE {$this->f->where()}
            GROUP BY type HAVING reported > 0 ORDER BY views DESC LIMIT $limit
        ", $this->p);
    }

    /**
     * Pages that went to the server most often. Pages that say they can be
     * cached come first: those misses are the ones worth chasing.
     */
    public function cacheMisses(int $limit = 25): array
    {
        $c = self::CACHED;
        $r = self::REPORTED;

        return $this->ch->select("
            SELECT path, any(template) AS type, countIf($r) AS reported, countIf($r AND NOT $c) AS misses,
                max(cacheable = 'cacheable') AS should_cache, quantileTDigestIf(0.75)(ttfb, $r AND NOT $c) AS ttfb_miss
            FROM pageviews FINAL WHERE {$this->f->where()}
            GROUP BY path HAVING misses > 0
            ORDER BY should_cache DESC, misses DESC LIMIT $limit
        ", $this->p);
    }

    // ----- Conversions --------------------------------------------------

    /** Bucket edges for the conversion-rate charts, per metric. */
    public const CONVERSION_BUCKETS = [
        'lcp' => [1000, 1500, 2000, 2500, 3000, 4000, 6000],
        'inp' => [100, 150, 200, 300, 500, 800],
        'cls' => [0.025, 0.05, 0.1, 0.15, 0.25, 0.5],
        'ttfb' => [200, 400, 600, 800, 1200, 1800],
    ];

    /**
     * One row per visit (tab session) that started in range: its landing page's
     * metrics, and whether and how much it converted. The filter bar applies to
     * the landing page, so "mobile" means visits that started on mobile.
     */
    private function sessionsSql(): string
    {
        return "
            SELECT l.*, c.converted AS converted, c.value AS value, c.value_currency AS value_currency
            FROM (
                SELECT session_id, template, device, lcp, inp, cls, ttfb
                FROM pageviews FINAL
                WHERE {$this->f->where()} AND session_id != '' AND landing = 1
            ) AS l
            LEFT JOIN (
                SELECT session_id, max(conversion != '') AS converted, sumIf(conversion_value, conversion != '') AS value,
                    anyIf(conversion_currency, conversion != '' AND conversion_value IS NOT NULL) AS value_currency
                FROM pageviews FINAL
                WHERE {$this->f->periodWhere()} AND session_id != ''
                GROUP BY session_id
            ) AS c USING (session_id)
        ";
    }

    public function conversionSummary(): array
    {
        $row = $this->ch->select("
            SELECT count() AS sessions, countIf(converted = 1) AS conversions
            FROM ({$this->sessionsSql()})
        ", $this->p)[0] ?? [];
        // Values are only ever added up within one currency. '' is a value sent without a currency.
        $values = $this->ch->select("
            SELECT value_currency AS currency, sum(value) AS total, count() AS conversions
            FROM ({$this->sessionsSql()}) WHERE converted = 1 AND value != 0
            GROUP BY currency ORDER BY total DESC LIMIT 10
        ", $this->p);
        $names = $this->ch->select("
            SELECT conversion AS name, count() AS n
            FROM pageviews FINAL WHERE {$this->f->periodWhere()} AND conversion != ''
            GROUP BY name ORDER BY n DESC LIMIT 10
        ", $this->p);

        return ['sessions' => (int) ($row['sessions'] ?? 0), 'conversions' => (int) ($row['conversions'] ?? 0),
            'values' => array_map(fn ($v) => ['currency' => $v['currency'], 'value' => (float) $v['total'], 'conversions' => (int) $v['conversions']], $values),
            'names' => $names];
    }

    /** Conversion rate by the landing page's rating (good / needs improvement / poor) for each metric. */
    public function conversionByRating(): array
    {
        $cols = [];
        foreach (['lcp', 'inp', 'cls', 'ttfb'] as $m) {
            [$good, $poor] = config("perf.thresholds.$m");
            foreach (['good' => "$m <= $good", 'ni' => "$m > $good AND $m <= $poor", 'poor' => "$m > $poor"] as $r => $cond) {
                $cols[] = "countIf($cond) AS {$m}_{$r}_n, countIf($cond AND converted = 1) AS {$m}_{$r}_c";
            }
        }

        return $this->ch->select('SELECT '.implode(', ', $cols)." FROM ({$this->sessionsSql()})", $this->p)[0] ?? [];
    }

    /** Conversion rate per landing-metric bucket, e.g. LCP 1-1.5 s, 1.5-2 s... */
    public function conversionBuckets(string $metric): array
    {
        $edges = self::CONVERSION_BUCKETS[self::check($metric)];
        $conds = [];
        foreach ($edges as $i => $e) {
            $conds[] = "$metric <= $e, $i";
        }
        $rows = $this->ch->select("
            SELECT multiIf(".implode(', ', $conds).', '.count($edges).") AS b, count() AS sessions, countIf(converted = 1) AS conversions
            FROM ({$this->sessionsSql()}) WHERE $metric IS NOT NULL
            GROUP BY b ORDER BY b
        ", $this->p);
        $byB = array_column($rows, null, 'b');
        $out = [];
        foreach (range(0, count($edges)) as $i) {
            $out[] = ['from' => $i === 0 ? 0 : $edges[$i - 1], 'to' => $edges[$i] ?? null,
                'sessions' => (int) ($byB[$i]['sessions'] ?? 0), 'conversions' => (int) ($byB[$i]['conversions'] ?? 0)];
        }

        return $out;
    }

    /** Per landing page type: visits, conversion rate, and the landing LCP / INP p75 for converted and other visits. */
    public function conversionByType(int $limit = 20): array
    {
        return $this->ch->select("
            SELECT template AS type, count() AS sessions, countIf(converted = 1) AS conversions,
                quantileTDigestIf(0.75)(lcp, converted = 1) AS lcp_conv, quantileTDigestIf(0.75)(lcp, converted = 0) AS lcp_other,
                quantileTDigestIf(0.75)(inp, converted = 1) AS inp_conv, quantileTDigestIf(0.75)(inp, converted = 0) AS inp_other
            FROM ({$this->sessionsSql()})
            GROUP BY type ORDER BY sessions DESC LIMIT $limit
        ", $this->p);
    }

    /** Values seen per filter dimension, for the filter dropdowns. */
    public function filterOptions(): array
    {
        $row = $this->ch->select("
            SELECT topK(25)(device) AS device, topK(40)(template) AS type, topK(15)(browser) AS browser,
                   topK(40)(country) AS country, topK(10)(connection) AS conn, topK(10)(nav_type) AS nav,
                   topK(20)(release) AS release, topK(3)(cacheable) AS cache,
                   topK(5)(cdn_cache) AS cdn, topK(5)(server_cache) AS origin,
                   topK(20)(currency) AS currency
            FROM pageviews FINAL
            WHERE {$this->f->periodWhere()}
        ", $this->p)[0] ?? [];

        return array_map(fn ($values) => array_values(array_filter((array) $values, fn ($v) => $v !== '')), $row);
    }

    // ----- LCP ----------------------------------------------------------

    /** Average time in each LCP phase, overall and for slow page views. */
    public function lcpParts(): array
    {
        [$good] = config('perf.thresholds.lcp');

        return $this->ch->select("
            SELECT
                count() AS n,
                round(avg(lcp_ttfb)) AS ttfb, round(avg(lcp_load_delay)) AS load_delay,
                round(avg(lcp_load_time)) AS load_time, round(avg(lcp_render_delay)) AS render_delay,
                round(avgIf(lcp_ttfb, lcp > $good)) AS slow_ttfb, round(avgIf(lcp_load_delay, lcp > $good)) AS slow_load_delay,
                round(avgIf(lcp_load_time, lcp > $good)) AS slow_load_time, round(avgIf(lcp_render_delay, lcp > $good)) AS slow_render_delay
            FROM pageviews FINAL
            WHERE {$this->f->where()} AND lcp IS NOT NULL AND lcp_ttfb IS NOT NULL
        ", $this->p)[0] ?? [];
    }

    /** Which elements are the LCP element, and how fast they paint. */
    public function lcpElements(): array
    {
        return $this->ch->select("
            SELECT if(lcp_element = '', '(unknown)', lcp_element) AS element, count() AS n,
                quantileTDigest(0.75)(lcp) AS p75,
                anyHeavy(lcp_resource) AS resource, anyHeavy(template) AS template,
                round(avg(lcp_render_delay)) AS render_delay, round(avg(lcp_load_delay)) AS load_delay
            FROM pageviews FINAL
            WHERE {$this->f->where()} AND lcp IS NOT NULL
            GROUP BY element ORDER BY n DESC LIMIT 20
        ", $this->p);
    }

    /** LCP image or font resources, slowest share first. */
    public function lcpResources(): array
    {
        return $this->ch->select("
            SELECT lcp_resource AS resource, count() AS n, quantileTDigest(0.75)(lcp) AS p75,
                round(avg(lcp_load_time)) AS load_time, round(avg(lcp_load_delay)) AS load_delay
            FROM pageviews FINAL
            WHERE {$this->f->where()} AND lcp IS NOT NULL AND lcp_resource != ''
            GROUP BY resource ORDER BY n DESC LIMIT 20
        ", $this->p);
    }

    // ----- INP ----------------------------------------------------------

    public function inpPhases(): array
    {
        [$good] = config('perf.thresholds.inp');

        return $this->ch->select("
            SELECT count() AS n,
                round(avg(inp_input_delay)) AS input_delay, round(avg(inp_processing)) AS processing, round(avg(inp_presentation)) AS presentation,
                round(avgIf(inp_input_delay, inp > $good)) AS slow_input_delay, round(avgIf(inp_processing, inp > $good)) AS slow_processing,
                round(avgIf(inp_presentation, inp > $good)) AS slow_presentation
            FROM pageviews FINAL
            WHERE {$this->f->where()} AND inp IS NOT NULL
        ", $this->p)[0] ?? [];
    }

    /** Elements people interacted with, slowest interactions first. */
    public function inpElements(): array
    {
        [$good] = config('perf.thresholds.inp');

        return $this->ch->select("
            SELECT if(inp_element = '', '(unknown element)', inp_element) AS element,
                anyHeavy(inp_type) AS type, count() AS n, countIf(inp > $good) AS slow,
                quantileTDigest(0.75)(inp) AS p75,
                round(avg(inp_input_delay)) AS input_delay, round(avg(inp_processing)) AS processing, round(avg(inp_presentation)) AS presentation,
                anyHeavy(inp_script_url) AS script, max(inp_third_party) AS third_party, anyHeavy(template) AS template
            FROM pageviews FINAL
            WHERE {$this->f->where()} AND inp IS NOT NULL
            GROUP BY element ORDER BY slow DESC, n DESC LIMIT 20
        ", $this->p);
    }

    /** Script hosts that ran the longest script during INP interactions. */
    public function scriptHosts(int $limit = 25): array
    {
        [$good] = config('perf.thresholds.inp');

        return $this->ch->select("
            SELECT inp_script_host AS host, max(inp_third_party) AS third_party,
                count() AS interactions, countIf(inp > $good) AS slow,
                round(sum(inp_script_dur)) AS script_ms, round(avg(inp_script_dur)) AS avg_ms,
                quantileTDigest(0.75)(inp) AS inp_p75,
                anyHeavy(inp_script_url) AS example_url, anyHeavy(inp_script_invoker) AS invoker,
                uniqExact(path) AS pages
            FROM pageviews FINAL
            WHERE {$this->f->where()} AND inp_script_host != ''
            GROUP BY host ORDER BY script_ms DESC LIMIT $limit
        ", $this->p);
    }

    // ----- CLS ----------------------------------------------------------

    public function clsElements(): array
    {
        [$good, $poor] = config('perf.thresholds.cls');

        return $this->ch->select("
            SELECT if(cls_element = '', '(unknown)', cls_element) AS element, count() AS n,
                countIf(cls > $good) AS shifted, countIf(cls > $poor) AS poor,
                quantileTDigest(0.75)(cls) AS p75, anyHeavy(template) AS template
            FROM pageviews FINAL
            WHERE {$this->f->where()} AND cls > 0
            GROUP BY element ORDER BY shifted DESC, n DESC LIMIT 20
        ", $this->p);
    }

    // ----- Install status -------------------------------------------------

    public function installStatus(): array
    {
        return $this->ch->select("
            SELECT count() AS views_24h, max(received_at) AS last_seen, uniqExact(path) AS pages_24h,
                uniqExact(template) AS types_24h, anyLast(release) AS release
            FROM pageviews
            WHERE site_id = {site:UInt32} AND received_at >= now() - INTERVAL 1 DAY
        ", $this->p)[0] ?? ['views_24h' => 0];
    }

    // ----- Releases, notes and targets ----------------------------------

    /**
     * Field data just before and just after a marker, honouring the dimension
     * filters but not the date range. Each side is up to $hours long and stops
     * at the neighbouring markers, so one release's effect isn't mixed with the
     * next. With $byType, one row per side and page type.
     *
     * @return array{before: array, after: array, window: array, types?: array}
     */
    public function markerCompare(int $at, ?int $prevAt, ?int $nextAt, int $hours = 24, bool $byType = false): array
    {
        $span = $hours * 3600;
        $start = max($at - $span, $prevAt ?? 0);
        $end = min($at + $span, $nextAt ?? PHP_INT_MAX, time());
        $params = $this->p + ['m_start' => gmdate('Y-m-d H:i:s', $start), 'm_at' => gmdate('Y-m-d H:i:s', $at), 'm_end' => gmdate('Y-m-d H:i:s', max($end, $at))];
        $where = "site_id = {site:UInt32} AND started_at >= {m_start:DateTime} AND started_at < {m_end:DateTime}".$this->f->dimensionSql();
        $group = $byType ? 'side, template' : 'side';

        $rows = $this->ch->select("
            SELECT if(started_at >= {m_at:DateTime}, 'after', 'before') AS side, ".($byType ? 'template AS type, ' : '')."
                count() AS views, {$this->ratingColumns()}
            FROM pageviews FINAL WHERE $where
            GROUP BY $group
        ", $params);

        $out = ['before' => ['views' => 0], 'after' => ['views' => 0],
            'window' => ['start' => $start, 'at' => $at, 'end' => $end, 'before_h' => round(($at - $start) / 3600, 1), 'after_h' => round(max(0, $end - $at) / 3600, 1)]];
        if ($byType) {
            $types = [];
            foreach ($rows as $r) {
                $types[$r['type']][$r['side']] = $r;
            }
            uasort($types, fn ($a, $b) => (($b['after']['views'] ?? 0) + ($b['before']['views'] ?? 0)) <=> (($a['after']['views'] ?? 0) + ($a['before']['views'] ?? 0)));
            $out['types'] = $types;
        } else {
            foreach ($rows as $r) {
                $out[$r['side']] = $r;
            }
        }

        return $out;
    }

    /**
     * Each target with this period's p75 for its page type (or the whole site)
     * and whether it's met. Targets with no data yet have 'p75' => null.
     */
    public function targetStatus(array $targets): array
    {
        if (! $targets) {
            return [];
        }
        $metrics = array_values(array_intersect(self::METRICS, array_column($targets, 'metric')));
        $cols = implode(', ', array_map(fn ($m) => "quantileTDigest(0.75)($m) AS $m, countIf($m IS NOT NULL) AS {$m}_n", $metrics));
        $rows = $this->ch->select("
            SELECT if(grouping(template) = 1, '*', template) AS type, $cols
            FROM pageviews FINAL WHERE {$this->f->where()}
            GROUP BY ROLLUP(template)
        ", $this->p);
        $byType = array_column($rows, null, 'type');

        $out = [];
        foreach ($targets as $t) {
            $row = $byType[$t['type']] ?? null;
            $n = $row[$t['metric'].'_n'] ?? 0;
            $p75 = $n ? $row[$t['metric']] : null;
            $out[] = $t + ['p75' => $p75, 'n' => $n, 'met' => $p75 === null ? null : $p75 <= $t['value'],
                'over' => $p75 === null || ! $t['value'] ? null : ($p75 - $t['value']) / $t['value']];
        }

        return $out;
    }

    /** Page types seen in the last 28 days, for the targets form. */
    public function knownPageTypes(): array
    {
        return array_column($this->ch->select("
            SELECT template, count() AS n FROM pageviews
            WHERE site_id = {site:UInt32} AND started_at >= now() - INTERVAL 28 DAY AND template != ''
            GROUP BY template ORDER BY n DESC LIMIT 50
        ", $this->p), 'template');
    }

    // ----- Lab and CrUX -------------------------------------------------

    /**
     * Latest lab result per URL and device, with field p75 for the same path.
     * Rows come from PerfWatch's own lab worker; the latest Google PageSpeed
     * Insights result for the same URL and device, if any, sits under 'psi'.
     */
    public function labVsField(): array
    {
        $all = $this->ch->select("
            SELECT source, url, path, device,
                max(run_at) AS last_run, count() AS runs_total,
                argMax(score, run_at) AS score, argMax(a11y_score, run_at) AS a11y_score,
                argMax(lcp, run_at) AS lcp, argMax(cls, run_at) AS cls, argMax(tbt, run_at) AS tbt,
                argMax(fcp, run_at) AS fcp, argMax(ttfb, run_at) AS ttfb,
                argMax(page_bytes, run_at) AS page_bytes, argMax(requests, run_at) AS requests,
                argMax(lcp_element, run_at) AS lcp_element,
                argMax(opportunities, run_at) AS opportunities, argMax(a11y_issues, run_at) AS a11y_issues,
                argMax(error, run_at) AS error
            FROM lab_runs
            WHERE site_id = {site:UInt32}
            GROUP BY source, url, path, device ORDER BY url, device
        ", $this->p);

        if (! $all) {
            return [];
        }

        $lab = [];
        $psi = [];
        foreach ($all as $r) {
            $r['opportunities'] = json_decode($r['opportunities'] ?: '[]', true) ?: [];
            $r['a11y_issues'] = json_decode($r['a11y_issues'] ?: '[]', true) ?: [];
            if ($r['source'] === 'psi') {
                $psi[$r['url'].'|'.$r['device']] = $r;
            } else {
                $lab[$r['url'].'|'.$r['device']] = $r;
            }
        }
        // A URL PSI has tested but the lab worker hasn't yet still gets a section.
        foreach ($psi as $k => $p) {
            $lab[$k] ??= ['source' => 'local', 'url' => $p['url'], 'path' => $p['path'], 'device' => $p['device'],
                'last_run' => null, 'runs_total' => 0, 'score' => null, 'a11y_score' => null, 'a11y_issues' => [], 'lcp' => null, 'cls' => null, 'tbt' => null,
                'fcp' => null, 'ttfb' => null, 'page_bytes' => null, 'requests' => null, 'lcp_element' => '',
                'opportunities' => [], 'error' => ''];
        }
        ksort($lab);
        $lab = array_values($lab);

        $field = $this->ch->select("
            SELECT path, device, count() AS views,
                quantileTDigest(0.75)(lcp) AS lcp, quantileTDigest(0.75)(cls) AS cls,
                quantileTDigest(0.75)(inp) AS inp, quantileTDigest(0.75)(ttfb) AS ttfb
            FROM pageviews FINAL
            WHERE {$this->f->periodWhere()}
              AND path IN {paths:Array(String)}
            GROUP BY path, device
        ", $this->p + ['paths' => array_values(array_unique(array_column($lab, 'path')))]);

        $byKey = [];
        foreach ($field as $f) {
            $byKey[$f['path'].'|'.$f['device']] = $f;
        }
        foreach ($lab as &$row) {
            $row['field'] = $byKey[$row['path'].'|'.$row['device']] ?? null;
            $row['psi'] = $psi[$row['url'].'|'.$row['device']] ?? null;
        }
        unset($row);

        return $lab;
    }

    /** Lab score and LCP over time for one URL and device. */
    public function labHistory(string $url, string $device): array
    {
        return $this->ch->select("
            SELECT run_at, score, lcp, cls, tbt, fcp, ttfb, page_bytes, requests, error
            FROM lab_runs
            WHERE site_id = {site:UInt32} AND url = {url:String} AND device = {device:String} AND source = 'local'
            ORDER BY run_at DESC LIMIT 60
        ", $this->p + ['url' => $url, 'device' => $device]);
    }

    /**
     * Score per run for each lab URL and device, from both the lab worker and
     * Google PSI, for the history chart: "url|device" => [{t, lab, psi}].
     */
    public function labScores(int $days = 90): array
    {
        $rows = $this->ch->select("
            SELECT url, device, source, formatDateTime(run_at, '%Y-%m-%d %H:%i') AS t, score, a11y_score
            FROM lab_runs
            WHERE site_id = {site:UInt32} AND run_at >= now() - INTERVAL $days DAY AND error = '' AND score IS NOT NULL
            ORDER BY run_at
        ", $this->p);

        $out = [];
        foreach ($rows as $r) {
            $key = $r['url'].'|'.$r['device'];
            $col = $r['source'] === 'psi' ? 'psi' : 'lab';
            $out[$key][$r['t']] ??= ['t' => $r['t'], 'lab' => null, 'psi' => null, 'a11y' => null];
            $out[$key][$r['t']][$col] = round($r['score']);
            if ($col === 'lab' && $r['a11y_score'] !== null) {
                $out[$key][$r['t']]['a11y'] = round($r['a11y_score']);
            }
        }

        return array_map('array_values', $out);
    }

    /** Latest CrUX 28-day p75 for the origin, lab URLs and competitors. */
    public function cruxLatest(): array
    {
        $rows = $this->ch->select("
            SELECT target, is_competitor, form_factor, metric,
                argMax(p75, period_end) AS p75, argMax(good, period_end) AS good, max(period_end) AS period_end
            FROM crux FINAL
            WHERE site_id = {site:UInt32} AND p75 IS NOT NULL
            GROUP BY target, is_competitor, form_factor, metric
        ", $this->p);

        $out = [];
        foreach ($rows as $r) {
            $key = $r['target'].'|'.$r['form_factor'];
            $out[$key] ??= ['target' => $r['target'], 'competitor' => (bool) $r['is_competitor'], 'device' => $r['form_factor'], 'period_end' => $r['period_end']];
            $out[$key][$r['metric']] = $r['p75'];
            $out[$key][$r['metric'].'_good'] = $r['good'];
        }

        usort($out, fn ($a, $b) => [$a['competitor'], $a['target'] !== $this->site->origin, $a['target'], $a['device']]
            <=> [$b['competitor'], $b['target'] !== $this->site->origin, $b['target'], $b['device']]);

        return array_values($out);
    }

    /** Weekly CrUX p75 history for the site origin. */
    public function cruxHistory(string $device = 'mobile'): array
    {
        return $this->ch->select("
            SELECT period_end, metric, p75, good
            FROM crux FINAL
            WHERE site_id = {site:UInt32} AND target = {origin:String}
              AND form_factor = {ff:String} AND p75 IS NOT NULL
            ORDER BY period_end
        ", $this->p + ['origin' => $this->site->origin, 'ff' => $device === 'desktop' ? 'desktop' : 'mobile']);
    }
}
