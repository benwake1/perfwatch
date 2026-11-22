<?php

use App\Support\ClickHouse;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Custom timings (ms) and custom dimensions the site sends with a page view.
        $ch = ClickHouse::make();
        $ch->statement('ALTER TABLE pageviews ADD COLUMN IF NOT EXISTS custom_timings Map(LowCardinality(String), UInt32)');
        $ch->statement('ALTER TABLE pageviews ADD COLUMN IF NOT EXISTS custom_dims Map(LowCardinality(String), String)');
    }

    public function down(): void {}
};
