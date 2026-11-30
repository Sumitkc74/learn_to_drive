<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('premium_payments', function (Blueprint $table) {
            $table->string('manual_sender_name')->nullable()->after('manual_sender');
        });
    }

    public function down(): void
    {
        Schema::table('premium_payments', function (Blueprint $table) {
            $table->dropColumn(['manual_sender_name']);
        });
    }
};
