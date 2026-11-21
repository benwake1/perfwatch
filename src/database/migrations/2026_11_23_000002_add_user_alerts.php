<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Email this person when a site's Core Web Vitals get clearly worse.
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('alerts')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('alerts');
        });
    }
};
