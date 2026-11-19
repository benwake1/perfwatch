<?php

use App\Support\ClickHouse;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Chart markers: 'release' from CI, or a 'note' someone added by hand ("CDN switched", "Sale started").
        Schema::table('deploys', function (Blueprint $table) {
            $table->string('kind', 10)->default('release');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
        });

        // Performance targets: [{"type": "Product page" or "*", "metric": "lcp", "value": 2000}, ...].
        Schema::table('sites', function (Blueprint $table) {
            $table->json('targets')->nullable();
        });

        // Read-only links to one site's dashboard, for people without an account.
        Schema::create('share_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique(); // sha256 of the token; the link itself is only shown once
            $table->string('label', 100);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });

        // Weekly summary email, opt-in per person.
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('digest')->default(false);
        });

        // Lighthouse accessibility score and failing checks, next to performance.
        // init.sql only runs on a fresh ClickHouse volume, so existing installs get the columns here.
        $ch = ClickHouse::make();
        $ch->statement('ALTER TABLE lab_runs ADD COLUMN IF NOT EXISTS a11y_score Nullable(Float32) AFTER score');
        $ch->statement("ALTER TABLE lab_runs ADD COLUMN IF NOT EXISTS a11y_issues String DEFAULT '' AFTER opportunities");
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('digest'));
        Schema::dropIfExists('share_links');
        Schema::table('sites', fn (Blueprint $t) => $t->dropColumn('targets'));
        Schema::table('deploys', function (Blueprint $t) {
            $t->dropConstrainedForeignId('user_id');
            $t->dropColumn('kind');
        });
    }
};
