<?php

use App\Support\ClickHouse;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $ch = ClickHouse::make();
        // Fonts each page view loaded, for font timing from real visitors.
        foreach (['font_urls Array(String)', 'font_start Array(Float32)', 'font_end Array(Float32)', 'font_bytes Array(UInt32)'] as $col) {
            $ch->statement("ALTER TABLE pageviews ADD COLUMN IF NOT EXISTS $col DEFAULT []");
        }
        $ch->statement("ALTER TABLE lab_runs ADD COLUMN IF NOT EXISTS run_id String DEFAULT ''");

        // The two new tables, as in docker/clickhouse/init.sql.
        $ch->statement(<<<'SQL'
CREATE TABLE IF NOT EXISTS lab_debug
(
    site_id   UInt32,
    run_id    String,
    run_at    DateTime,
    data      String CODEC(ZSTD(3)),
    report    String CODEC(ZSTD(6))
)
ENGINE = MergeTree
PARTITION BY toYYYYMM(run_at)
ORDER BY (site_id, run_id)
TTL run_at + INTERVAL 30 DAY
SQL);
        $ch->statement(<<<'SQL'
CREATE TABLE IF NOT EXISTS errors
(
    site_id      UInt32,
    pv_id        String,
    at           DateTime64(3),
    received_at  DateTime64(3),
    fingerprint  String,
    kind         LowCardinality(String),
    message      String,
    source       String,
    line         UInt32,
    col          UInt32,
    stack        String,
    third_party  UInt8,
    count        UInt16,
    path         String,
    template     LowCardinality(String),
    release      LowCardinality(String),
    device       LowCardinality(String),
    browser      LowCardinality(String)
)
ENGINE = ReplacingMergeTree(received_at)
PARTITION BY toYYYYMM(at)
ORDER BY (site_id, toDate(at), fingerprint, pv_id)
TTL toDateTime(at) + INTERVAL 90 DAY
SQL);

        Schema::table('sites', function (Blueprint $table) {
            $table->boolean('capture_console')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('capture_console');
        });
    }
};
