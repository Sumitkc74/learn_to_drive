<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('private_lesson_requests', function (Blueprint $table) {
            $table->unsignedInteger('proposed_price_npr')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('private_lesson_requests', function (Blueprint $table) {
            $table->dropColumn(['proposed_price_npr']);
        });
    }
};
