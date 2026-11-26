<?php

use App\Support\ClickHouse;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        ClickHouse::make()->statement(<<<'SQL'
CREATE TABLE IF NOT EXISTS a11y_readouts
(
    site_id       UInt32,
    task_id       String,
    run_at        DateTime,
    url           String,
    device        LowCardinality(String),
    lines         Array(String) CODEC(ZSTD(3))
)
ENGINE = MergeTree
PARTITION BY toYYYYMM(run_at)
ORDER BY (site_id, task_id, url, device)
TTL run_at + INTERVAL 90 DAY
SQL);
    }

    public function down(): void
    {
        ClickHouse::make()->statement('DROP TABLE IF EXISTS a11y_readouts');
    }
};
