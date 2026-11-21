<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Traffic to leave out of a site's data: IP addresses or ranges, and user-agent text. ["203.0.113.7", "2001:db8::/64", "Pingdom"]
        Schema::table('sites', function (Blueprint $table) {
            $table->json('exclude')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('exclude');
        });
    }
};
