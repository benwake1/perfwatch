<?php

use App\Support\ClickHouse;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $t) {
            $t->string('a11y_target', 10)->nullable();  // headline WCAG version and level, e.g. "2.2-AA"
            $t->json('a11y_laws')->nullable();          // law ids from resources/a11y/laws.json
            $t->json('a11y_urls')->nullable();          // imported pages to scan (sitemap, CSV, text)
            $t->unsignedSmallInteger('a11y_sample')->default(5); // pages per page type; 0 = every page
            $t->boolean('a11y_weekly')->default(false);
            $t->timestamp('a11y_last_queued_at')->nullable();
        });

        // Same tables as docker/clickhouse/init.sql, for servers whose ClickHouse already exists.
        $ch = ClickHouse::make();
        $ch->statement(<<<'SQL'
CREATE TABLE IF NOT EXISTS a11y_scans
(
    site_id       UInt32,
    task_id       String,
    run_at        DateTime,
    url           String,
    path          String,
    page_type     LowCardinality(String),
    device        LowCardinality(String),
    axe_version   LowCardinality(String),
    rules         String,  -- JSON: [{id, outcome: fail|review|pass|na, impact, criteria: ["1.4.3"]}]
    violations    UInt32,
    incomplete    UInt32,
    error         String DEFAULT '',
    ms            UInt32 DEFAULT 0
)
ENGINE = MergeTree
PARTITION BY toYYYYMM(run_at)
ORDER BY (site_id, task_id, url, device)
TTL run_at + INTERVAL 400 DAY
SQL);
        $ch->statement(<<<'SQL'
CREATE TABLE IF NOT EXISTS a11y_instances
(
    site_id       UInt32,
    task_id       String,
    run_at        DateTime,
    url           String,
    path          String,
    page_type     LowCardinality(String),
    device        LowCardinality(String),
    fingerprint   String,
    rule          LowCardinality(String),
    kind          LowCardinality(String),
    impact        LowCardinality(String),
    criteria      Array(LowCardinality(String)),
    selector      String,
    html          String,   -- truncated, emails/phones/card numbers removed
    summary       String,
    help          String,
    help_url      String
)
ENGINE = MergeTree
PARTITION BY toYYYYMM(run_at)
ORDER BY (site_id, task_id, fingerprint)
TTL run_at + INTERVAL 400 DAY
SQL);
    }

    public function down(): void
    {
        ClickHouse::make()->statement('DROP TABLE IF EXISTS a11y_instances');
        ClickHouse::make()->statement('DROP TABLE IF EXISTS a11y_scans');
        Schema::table('sites', function (Blueprint $t) {
            $t->dropColumn(['a11y_target', 'a11y_laws', 'a11y_urls', 'a11y_sample', 'a11y_weekly', 'a11y_last_queued_at']);
        });
    }
};
