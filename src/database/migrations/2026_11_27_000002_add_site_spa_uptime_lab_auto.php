<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            // Single-page apps: report route changes as page views of their own (&spa=1).
            $table->boolean('spa_enabled')->default(false);

            // Uptime checks: a path on the site's own origin, every N minutes.
            $table->boolean('uptime_enabled')->default(false);
            $table->string('uptime_path', 500)->default('/');
            $table->unsignedSmallInteger('uptime_interval')->default(5);
            // "up", "down" or null (not checked yet), when it last changed, failures in a row.
            $table->string('uptime_state', 10)->nullable();
            $table->timestamp('uptime_changed_at')->nullable();
            $table->unsignedInteger('uptime_fails')->default(0);
            $table->timestamp('uptime_checked_at')->nullable();
            $table->string('uptime_error', 300)->nullable();

            // Lab pages picked from real traffic: the busiest URL of the top N page types.
            $table->unsignedSmallInteger('lab_auto')->default(0);
            $table->json('lab_auto_urls')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['spa_enabled', 'uptime_enabled', 'uptime_path', 'uptime_interval', 'uptime_state', 'uptime_changed_at',
                'uptime_fails', 'uptime_checked_at', 'uptime_error', 'lab_auto', 'lab_auto_urls']);
        });
    }
};
