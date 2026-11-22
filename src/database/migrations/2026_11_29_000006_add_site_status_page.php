<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            // An opt-in public status page built from the uptime checks.
            $table->boolean('status_page_enabled')->default(false);
            $table->string('status_page_slug', 64)->nullable()->unique();
            $table->string('status_page_title', 100)->nullable();
            $table->boolean('status_page_response_times')->default(false);
            $table->boolean('status_page_indexable')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['status_page_enabled', 'status_page_slug', 'status_page_title', 'status_page_response_times', 'status_page_indexable']);
        });
    }
};
