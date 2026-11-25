<?php

use App\Support\ClickHouse;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What people decided about an issue: being fixed, not a real problem, or accepted for now.
        Schema::create('a11y_issue_statuses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('site_id')->constrained()->cascadeOnDelete();
            $t->string('issue_key', 64);
            $t->string('status', 20); // in_progress | false_positive | accepted
            $t->string('rule', 100)->nullable();
            $t->text('note')->nullable();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
            $t->unique(['site_id', 'issue_key']);
        });
        Schema::table('sites', function (Blueprint $t) {
            $t->boolean('a11y_shared')->default(false); // accessibility on share links and in the client report
        });

        $ch = ClickHouse::make();
        $ch->statement("ALTER TABLE a11y_instances ADD COLUMN IF NOT EXISTS component String DEFAULT '' AFTER fingerprint");
        $ch->statement("ALTER TABLE a11y_instances ADD COLUMN IF NOT EXISTS state LowCardinality(String) DEFAULT '' AFTER component");
        $ch->statement(<<<'SQL'
CREATE TABLE IF NOT EXISTS a11y_shots
(
    site_id       UInt32,
    task_id       String,
    run_at        DateTime,
    url           String,
    device        LowCardinality(String),
    fingerprint   String,
    component     String,
    image         String CODEC(ZSTD(3))
)
ENGINE = MergeTree
PARTITION BY toYYYYMM(run_at)
ORDER BY (site_id, task_id, component)
TTL run_at + INTERVAL 90 DAY
SQL);
    }

    public function down(): void
    {
        $ch = ClickHouse::make();
        $ch->statement('DROP TABLE IF EXISTS a11y_shots');
        $ch->statement('ALTER TABLE a11y_instances DROP COLUMN IF EXISTS state');
        $ch->statement('ALTER TABLE a11y_instances DROP COLUMN IF EXISTS component');
        Schema::table('sites', fn (Blueprint $t) => $t->dropColumn('a11y_shared'));
        Schema::dropIfExists('a11y_issue_statuses');
    }
};
