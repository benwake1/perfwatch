<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('a11y_manual_checks', function (Blueprint $t) {
            // The scan it was recorded against, so later scans can say what changed since.
            $t->uuid('task_id')->nullable()->after('applies_from');
            $t->json('pages')->nullable()->after('note'); // the pages checked
            $t->string('tools', 200)->nullable()->after('pages'); // e.g. VoiceOver on Safari, keyboard only
        });
        // Screenshots backing up a result. In the database, so they're in the backups with the result.
        Schema::create('a11y_evidence', function (Blueprint $t) {
            $t->id();
            $t->foreignId('manual_check_id')->constrained('a11y_manual_checks')->cascadeOnDelete();
            $t->string('name', 200);
            $t->string('mime', 30);
            $t->unsignedInteger('bytes');
            $t->longText('data'); // base64
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
        });
        Schema::table('sites', function (Blueprint $t) {
            $t->json('a11y_absent')->nullable(); // features the site doesn't have (video, time limits…): their criteria aren't on these pages
        });
    }

    public function down(): void
    {
        Schema::table('sites', fn (Blueprint $t) => $t->dropColumn('a11y_absent'));
        Schema::dropIfExists('a11y_evidence');
        Schema::table('a11y_manual_checks', fn (Blueprint $t) => $t->dropColumn(['task_id', 'pages', 'tools']));
    }
};
