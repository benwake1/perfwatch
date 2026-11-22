<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            // Lab-test the competitor homepages once a day (mobile, and desktop when asked). Off by default.
            $table->boolean('lab_competitors')->default(false);
            $table->boolean('lab_competitors_desktop')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['lab_competitors', 'lab_competitors_desktop']);
        });
    }
};
