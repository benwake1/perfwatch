<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which sites a non-admin can see: every site (the default, so nothing changes for
        // existing people), or only the ones listed in site_user.
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('all_sites')->default(true);
        });
        Schema::create('site_user', function (Blueprint $table) {
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->primary(['site_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_user');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('all_sites');
        });
    }
};
