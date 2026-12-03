<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Booking mode is per school and separate from the learner rules:
        // 'practice' schools run the full journey with simulated payments
        // and no real reservation; 'live' schools take real reservations
        // once participating schools are ready. Same enrollment, booking,
        // notification, and Premium rules either way.
        Schema::table('driving_schools', function (Blueprint $table) {
            $table->string('booking_mode', 20)->default('practice');
        });
        Schema::table('school_memberships', function (Blueprint $table) {
            $table->string('enrollment_status', 20)->default('Active');
        });
    }

    public function down(): void
    {
        Schema::table('driving_schools', fn (Blueprint $table) => $table->dropColumn('booking_mode'));
        Schema::table('school_memberships', fn (Blueprint $table) => $table->dropColumn('enrollment_status'));
    }
};
