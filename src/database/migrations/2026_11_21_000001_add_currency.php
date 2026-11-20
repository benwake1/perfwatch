<?php

use App\Support\ClickHouse;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // The currency the visitor shops in (every page view, for the Currency filter)
        // and the currency of a conversion's value (so totals are never added across currencies).
        $ch = ClickHouse::make();
        $ch->statement("ALTER TABLE pageviews ADD COLUMN IF NOT EXISTS currency LowCardinality(String) DEFAULT '' AFTER country");
        $ch->statement("ALTER TABLE pageviews ADD COLUMN IF NOT EXISTS conversion_currency LowCardinality(String) DEFAULT '' AFTER conversion_value");
    }

    public function down(): void {}
};
