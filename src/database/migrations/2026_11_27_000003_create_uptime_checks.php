<?php

use App\Support\ClickHouse;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        ClickHouse::make()->statement(<<<'SQL'
CREATE TABLE IF NOT EXISTS uptime_checks
(
    site_id     UInt32,
    checked_at  DateTime,
    ok          UInt8,
    status      UInt16,              -- HTTP status, 0 when there was no answer
    ms          Nullable(UInt32),    -- total time including redirects
    error       String DEFAULT ''
)
ENGINE = MergeTree
PARTITION BY toYYYYMM(checked_at)
ORDER BY (site_id, checked_at)
TTL checked_at + INTERVAL 400 DAY
SQL);
    }

    public function down(): void
    {
        ClickHouse::make()->statement('DROP TABLE IF EXISTS uptime_checks');
    }
};
