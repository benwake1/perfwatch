<?php

use App\Support\ClickHouse;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Whether the page could come from the full-page cache ('cacheable' / 'not cacheable' / '').
        // init.sql only runs on a fresh ClickHouse volume, so existing installs get the column here.
        ClickHouse::make()->statement(
            "ALTER TABLE perf.pageviews ADD COLUMN IF NOT EXISTS cacheable LowCardinality(String) DEFAULT '' AFTER nav_type"
        );
    }

    public function down(): void {}
};
