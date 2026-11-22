<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            // A Slack/Teams webhook of the site's own (encrypted: the URL is a secret), and whether
            // it's used "also" alongside the install-wide one or "instead" of it.
            $table->text('alert_webhook')->nullable();
            $table->string('alert_webhook_mode', 10)->default('also');
        });

        // What's currently missed and already alerted about (a lab budget or a field target),
        // so each change from met to missed alerts once, and recovery once.
        Schema::create('alert_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 30);
            $table->string('key', 64);
            $table->string('title', 500);
            $table->timestamp('missed_at');
            $table->timestamps();
            $table->unique(['site_id', 'kind', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_states');
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['alert_webhook', 'alert_webhook_mode']);
        });
    }
};
