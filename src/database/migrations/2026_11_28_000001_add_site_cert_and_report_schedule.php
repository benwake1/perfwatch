<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            // HTTPS certificate, read alongside uptime checks every few hours.
            $table->timestamp('cert_expires_at')->nullable();
            $table->string('cert_issuer', 200)->nullable();
            $table->timestamp('cert_checked_at')->nullable();
            // The last expiry warning sent: 14, 3 or 0 days. Null once renewed.
            $table->unsignedSmallInteger('cert_alerted')->nullable();

            // The monthly client report by email: who gets it, and the last month sent ("2026-10").
            $table->json('report_recipients')->nullable();
            $table->string('report_sent_month', 7)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['cert_expires_at', 'cert_issuer', 'cert_checked_at', 'cert_alerted', 'report_recipients', 'report_sent_month']);
        });
    }
};
