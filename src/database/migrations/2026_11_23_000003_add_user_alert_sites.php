<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which sites this person's regression alerts cover: site ids, or null for every site.
        Schema::table('users', function (Blueprint $table) {
            $table->json('alert_sites')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('alert_sites');
        });
    }
};
