<?php

use App\Support\ClickHouse;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Bytes per resource type for each lab run ({"js": 812345, "img": ...}), for the page weight chart.
        ClickHouse::make()->statement("ALTER TABLE lab_runs ADD COLUMN IF NOT EXISTS weight_by_type String DEFAULT '' AFTER requests");
    }

    public function down(): void {}
};
