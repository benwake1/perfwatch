<?php

use App\Models\Site;
use App\Support\ClickHouse;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            // Query-string parameters kept on stored URLs; everything else is removed before storage.
            $table->json('query_params')->nullable();
            // Conversion tracking needs a per-tab session id, so it's opt-in per site.
            $table->boolean('conversions_enabled')->default(false);
        });
        // Existing sites kept every parameter until now; they move to the safe default.
        DB::table('sites')->update(['query_params' => json_encode(Site::DEFAULT_QUERY_PARAMS)]);

        // Release review: someone looked at the verdict and signed it off.
        Schema::table('deploys', function (Blueprint $table) {
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('review_note', 255)->nullable();
        });

        // init.sql only runs on a fresh ClickHouse volume, so existing installs get the columns here.
        $ch = ClickHouse::make();
        $ch->statement("ALTER TABLE pageviews ADD COLUMN IF NOT EXISTS cdn_cache LowCardinality(String) DEFAULT '' AFTER cacheable");
        $ch->statement("ALTER TABLE pageviews ADD COLUMN IF NOT EXISTS server_cache LowCardinality(String) DEFAULT '' AFTER cdn_cache");
        $ch->statement("ALTER TABLE pageviews ADD COLUMN IF NOT EXISTS session_id String DEFAULT '' AFTER server_timing");
        $ch->statement('ALTER TABLE pageviews ADD COLUMN IF NOT EXISTS landing UInt8 DEFAULT 0 AFTER session_id');
        $ch->statement("ALTER TABLE pageviews ADD COLUMN IF NOT EXISTS conversion LowCardinality(String) DEFAULT '' AFTER landing");
        $ch->statement('ALTER TABLE pageviews ADD COLUMN IF NOT EXISTS conversion_value Nullable(Float64) AFTER conversion');
    }

    public function down(): void
    {
        Schema::table('deploys', function (Blueprint $t) {
            $t->dropConstrainedForeignId('reviewed_by');
            $t->dropColumn(['reviewed_at', 'review_note']);
        });
        Schema::table('sites', fn (Blueprint $t) => $t->dropColumn(['query_params', 'conversions_enabled']));
    }
};
