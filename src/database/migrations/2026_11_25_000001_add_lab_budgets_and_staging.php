<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $t) {
            // [{path: '*' or a path, device: '*'|'mobile'|'desktop', metric, value}]
            $t->json('lab_budgets')->nullable();
            // Hosts a staging check may test, and the HTTP auth they ask for (encrypted).
            $t->json('staging_hosts')->nullable();
            $t->text('staging_auth')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sites', fn (Blueprint $t) => $t->dropColumn(['lab_budgets', 'staging_hosts', 'staging_auth']));
    }
};
