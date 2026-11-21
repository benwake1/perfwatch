<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A staging check or an experiment. Its results are in ClickHouse lab_task_runs.
        Schema::create('lab_tasks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 20);          // check | experiment
            $t->string('name', 255);
            $t->string('status', 20)->default('running'); // running | done | timed_out
            $t->string('verdict', 20)->nullable();         // passed | failed (checks)
            $t->json('spec');
            $t->unsignedInteger('expected');  // result rows to wait for
            $t->string('release', 100)->nullable();
            $t->json('result')->nullable();   // the summary, once finished
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
            $t->index(['site_id', 'kind', 'created_at']);
        });

        // A scripted journey tested on the site's lab schedule.
        Schema::create('lab_flows', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('name', 100);
            $t->json('devices');
            $t->json('steps');
            $t->boolean('enabled')->default(true);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_flows');
        Schema::dropIfExists('lab_tasks');
    }
};
