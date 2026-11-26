<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $t) {
            // Scan accessibility when a release is marked through the deploy API, so the release page can say what it changed.
            $t->boolean('a11y_on_release')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('sites', fn (Blueprint $t) => $t->dropColumn('a11y_on_release'));
    }
};
