<?php

use App\Support\ClickHouse;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What each page scan noted for the checks made across pages (navigation order, link names, help, search, breadcrumbs), as JSON.
        ClickHouse::make()->statement("ALTER TABLE a11y_scans ADD COLUMN IF NOT EXISTS signals String DEFAULT '' AFTER ms");
        Schema::table('sites', function (Blueprint $t) {
            // Record a few seconds of pages where something moves, to look for flashes. Off unless a site turns it on: it's the slowest check.
            $t->boolean('a11y_flashes')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('sites', fn (Blueprint $t) => $t->dropColumn('a11y_flashes'));
    }
};
