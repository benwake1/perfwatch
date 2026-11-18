<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sites', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('origin');                 // https://www.example.com
            $table->string('public_key', 32)->unique(); // goes in the script tag
            $table->string('deploy_token', 64)->unique(); // secret for CI release markers
            $table->float('sample_rate')->default(1);
            $table->json('lab_urls')->nullable();      // full URLs to test in the lab
            $table->json('lab_devices')->nullable();   // ["mobile","desktop"]
            $table->unsignedInteger('lab_interval_minutes')->default(360);
            $table->timestamp('lab_last_queued_at')->nullable();
            $table->json('competitors')->nullable();   // origins for CrUX benchmarking
            $table->timestamps();
        });

        Schema::create('templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('name');       // "Product page"
            $table->string('pattern');    // "/products/*" (glob on the path) or "~^/p/\d+$" (regex)
            $table->string('owner')->nullable(); // owning team
            $table->unsignedInteger('position')->default(0); // first match wins
            $table->timestamps();
        });

        Schema::create('deploys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('release');
            $table->string('note')->nullable();
            $table->timestamp('deployed_at');
            $table->timestamps();
            $table->index(['site_id', 'deployed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deploys');
        Schema::dropIfExists('templates');
        Schema::dropIfExists('sites');
    }
};
