<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * audit_logs.event was VARCHAR(40), but the duplicate-payment
     * audit event 'school.duplicate_payment_refund_requested' is 41
     * characters. SQLite never enforces the length so the suite
     * stayed green there, but Postgres (production and CI) throws
     * 22001 and the whole payment-verify request fails — the second
     * paid attempt was never flagged for refund. Widen to 100 so
     * future dotted event names fit without another migration.
     */
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->string('event', 100)->change();
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->string('event', 40)->change();
        });
    }
};
