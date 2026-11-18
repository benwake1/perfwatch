<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // App-wide settings edited from the dashboard (values are encrypted with APP_KEY).
        Schema::create('settings', function (Blueprint $table) {
            $table->string('key', 100)->primary();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        // Optional per-site CrUX API key, so each client's usage counts against their own Google Cloud project.
        Schema::table('sites', function (Blueprint $table) {
            $table->text('crux_key')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('crux_key');
        });
        Schema::dropIfExists('settings');
    }
};
