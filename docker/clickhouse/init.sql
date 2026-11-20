-- PerfWatch event warehouse. Runs once, on the first start of an empty ClickHouse volume.
CREATE DATABASE IF NOT EXISTS perf;

-- One row per page view. A page view can be re-sent (the user hides and comes
-- back), so ReplacingMergeTree keeps the copy with the newest received_at.
CREATE TABLE IF NOT EXISTS perf.pageviews
(
    site_id           UInt32,
    pv_id             String,
    started_at        DateTime64(3),
    received_at       DateTime64(3),
    url               String,
    path              String,
    template          LowCardinality(String),
    referrer_host     String,
    release           LowCardinality(String),
    device            LowCardinality(String),
    connection        LowCardinality(String),
    rtt               Nullable(UInt16),
    device_memory     Nullable(Float32),
    cpu_cores         Nullable(UInt16),
    country           LowCardinality(String),
    currency          LowCardinality(String) DEFAULT '',  -- ISO code the visitor is shopping in, from the page
    browser           LowCardinality(String),
    nav_type          LowCardinality(String),
    cacheable         LowCardinality(String) DEFAULT '',  -- 'cacheable' / 'not cacheable' from <meta name="page-cacheable">, '' when not sent
    cdn_cache         LowCardinality(String) DEFAULT '',  -- hit / stale / miss / bypass from a CDN Server-Timing entry, '' when not sent
    server_cache      LowCardinality(String) DEFAULT '',  -- the same from Varnish or the app's full-page cache
    sample_rate       Float32,
    js_errors         UInt16,

    ttfb              Nullable(Float32),
    fcp               Nullable(Float32),
    lcp               Nullable(Float32),
    cls               Nullable(Float32),
    inp               Nullable(Float32),

    lcp_element       String,
    lcp_resource      String,
    lcp_ttfb          Nullable(Float32),
    lcp_load_delay    Nullable(Float32),
    lcp_load_time     Nullable(Float32),
    lcp_render_delay  Nullable(Float32),

    cls_element       String,

    inp_element       String,
    inp_type          LowCardinality(String),
    inp_time          Nullable(Float32),
    inp_load_state    LowCardinality(String),
    inp_input_delay   Nullable(Float32),
    inp_processing    Nullable(Float32),
    inp_presentation  Nullable(Float32),
    inp_script_total  Nullable(Float32),
    inp_script_url    String,
    inp_script_host   String,
    inp_script_fn     String,
    inp_script_invoker String,
    inp_script_dur    Nullable(Float32),
    inp_script_subpart LowCardinality(String),
    inp_third_party   UInt8,

    server_timing     String,

    session_id        String DEFAULT '',                  -- random per browser tab, only when the site tracks conversions
    landing           UInt8 DEFAULT 0,                    -- first page view of that session
    conversion        LowCardinality(String) DEFAULT '',  -- 'order', 'signup'... when this page view converted
    conversion_value  Nullable(Float64),
    conversion_currency LowCardinality(String) DEFAULT ''  -- ISO code of conversion_value
)
ENGINE = ReplacingMergeTree(received_at)
PARTITION BY toYYYYMM(started_at)
ORDER BY (site_id, toDate(started_at), pv_id)
TTL toDateTime(started_at) + INTERVAL 13 MONTH;

-- One row per lab test (median of N Lighthouse runs).
CREATE TABLE IF NOT EXISTS perf.lab_runs
(
    site_id       UInt32,
    run_at        DateTime,
    url           String,
    path          String,
    device        LowCardinality(String),
    runs          UInt8,
    score         Nullable(Float32),
    a11y_score    Nullable(Float32),  -- Lighthouse accessibility score, 0-100
    fcp           Nullable(Float32),
    lcp           Nullable(Float32),
    cls           Nullable(Float32),
    tbt           Nullable(Float32),
    ttfb          Nullable(Float32),
    speed_index   Nullable(Float32),
    page_bytes    Nullable(UInt64),
    requests      Nullable(UInt32),
    lcp_element   String,
    opportunities String,
    a11y_issues   String DEFAULT '',  -- JSON: failing accessibility checks [{id, title, count}]
    error         String,
    source        LowCardinality(String) DEFAULT 'local'  -- 'local' (lab worker) or 'psi' (PageSpeed Insights)
)
ENGINE = MergeTree
PARTITION BY toYYYYMM(run_at)
ORDER BY (site_id, url, device, run_at);

-- CrUX history: one row per site, target (your origin or a competitor), form
-- factor, metric and 28-day collection window. Re-pulling the same window
-- replaces the row.
CREATE TABLE IF NOT EXISTS perf.crux
(
    site_id         UInt32,
    target          String,
    is_competitor   UInt8,
    form_factor     LowCardinality(String),
    metric          LowCardinality(String),
    period_end      Date,
    p75             Nullable(Float64),
    good            Nullable(Float64),
    needs_improvement Nullable(Float64),
    poor            Nullable(Float64),
    pulled_at       DateTime
)
ENGINE = ReplacingMergeTree(pulled_at)
ORDER BY (site_id, target, form_factor, metric, period_end);
