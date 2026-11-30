<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('premium_payments', function (Blueprint $table) {
            $table->string('manual_method')->nullable()->after('gateway');
            $table->string('manual_sender')->nullable()->after('manual_method');
            $table->text('manual_note')->nullable()->after('manual_sender');
            $table->text('review_note')->nullable()->after('refund_reason');
        });
    }

    public function down(): void
    {
        Schema::table('premium_payments', function (Blueprint $table) {
            $table->dropColumn(['manual_method', 'manual_sender', 'manual_note', 'review_note']);
        });
    }
};
