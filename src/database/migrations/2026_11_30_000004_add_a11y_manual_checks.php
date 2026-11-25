<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A person's result for a success criterion automated checks can't decide (captions, sensible link text…).
        Schema::create('a11y_manual_checks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('criterion', 10);
            $t->string('result', 10); // pass | fail | na
            $t->string('impact', 10)->nullable(); // for a fail: critical | serious | moderate | minor
            $t->text('note')->nullable();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // The scan being looked at when it was recorded: it counts for that scan and later ones.
            $t->timestamp('applies_from');
            $t->timestamps();
            $t->unique(['site_id', 'criterion']);
        });
        Schema::table('a11y_issue_statuses', function (Blueprint $t) {
            $t->foreignId('assigned_to')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
        });
        Schema::table('sites', function (Blueprint $t) {
            $t->string('a11y_github_repo', 140)->nullable(); // owner/name, for "Create GitHub issue" links
        });
    }

    public function down(): void
    {
        Schema::table('sites', fn (Blueprint $t) => $t->dropColumn('a11y_github_repo'));
        Schema::table('a11y_issue_statuses', function (Blueprint $t) {
            $t->dropConstrainedForeignId('assigned_to');
        });
        Schema::dropIfExists('a11y_manual_checks');
    }
};
