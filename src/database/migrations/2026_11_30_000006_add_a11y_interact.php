<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $t) {
            // Let the scan try forms and filters (sort-by selects, filters): requests blocked, nothing sent. On unless a site turns it off.
            $t->boolean('a11y_interact')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('sites', fn (Blueprint $t) => $t->dropColumn('a11y_interact'));
    }
};
