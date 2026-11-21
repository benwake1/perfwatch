<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // "Have a look at this" items in the dashboard: a page that got slower, a page that got heavier.
        Schema::create('notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 40);          // page_slower, page_heavier
            $table->string('key', 64);           // what it's about, stable between runs (e.g. md5 of page and metric)
            $table->string('level', 10);         // ni or poor
            $table->string('title', 255);
            $table->string('detail', 500);
            $table->string('href', 1000)->nullable();
            $table->double('value');             // the latest bad number, to tell whether it got worse after a dismiss
            $table->double('dismissed_value')->nullable();
            $table->json('data')->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->foreignId('dismissed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['site_id', 'kind', 'key']);
            $table->index(['site_id', 'resolved_at', 'dismissed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notices');
    }
};
