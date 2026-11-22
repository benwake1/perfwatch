<?php

use App\Support\ClickHouse;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Which Lighthouse throttling made each run, so runs made one way are only compared with runs made the same way.
        $ch = ClickHouse::make();
        $ch->statement("ALTER TABLE lab_runs ADD COLUMN IF NOT EXISTS throttling LowCardinality(String) DEFAULT 'simulate' AFTER source");
        $ch->statement("ALTER TABLE lab_task_runs ADD COLUMN IF NOT EXISTS throttling LowCardinality(String) DEFAULT 'simulate' AFTER error");
    }

    public function down(): void {}
};
