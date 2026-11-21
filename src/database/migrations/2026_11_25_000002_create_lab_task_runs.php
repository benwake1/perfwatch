<?php

use App\Support\ClickHouse;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        ClickHouse::make()->statement(<<<'SQL'
CREATE TABLE IF NOT EXISTS lab_task_runs
(
    site_id       UInt32,
    task_id       String,
    task_kind     LowCardinality(String),  -- check | experiment | flow
    variant       String,
    step          UInt8 DEFAULT 0,
    step_name     String DEFAULT '',
    step_kind     LowCardinality(String) DEFAULT 'navigation',  -- navigation | timespan | snapshot | error
    run_at        DateTime,
    url           String,
    path          String,
    device        LowCardinality(String),
    runs          UInt8,
    score         Nullable(Float32),
    a11y_score    Nullable(Float32),
    fcp           Nullable(Float32),
    lcp           Nullable(Float32),
    cls           Nullable(Float32),
    tbt           Nullable(Float32),
    ttfb          Nullable(Float32),
    inp           Nullable(Float32),
    speed_index   Nullable(Float32),
    page_bytes    Nullable(UInt64),
    requests      Nullable(UInt32),
    weight_by_type String DEFAULT '',
    lcp_element   String DEFAULT '',
    opportunities String DEFAULT '',
    error         String DEFAULT '',
    run_id        String DEFAULT ''
)
ENGINE = MergeTree
PARTITION BY toYYYYMM(run_at)
ORDER BY (site_id, task_id, run_at)
TTL run_at + INTERVAL 400 DAY
SQL);
    }

    public function down(): void
    {
        ClickHouse::make()->statement('DROP TABLE IF EXISTS lab_task_runs');
    }
};
