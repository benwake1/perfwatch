<?php

use App\Support\ClickHouse;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Opt-in per site: also run Google PageSpeed Insights on the lab URLs once a day.
        Schema::table('sites', function (Blueprint $table) {
            $table->boolean('psi_enabled')->default(false);
        });

        // init.sql only runs on a fresh ClickHouse volume, so existing installs get the column here.
        ClickHouse::make()->statement(
            "ALTER TABLE perf.lab_runs ADD COLUMN IF NOT EXISTS source LowCardinality(String) DEFAULT 'local'"
        );
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('psi_enabled');
        });
    }
};
