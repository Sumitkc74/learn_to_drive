<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Class packages: 14-day and 30-day driving packages priced by
        // the school. The learner picks a daily start time (half-hour
        // steps) and a 30- or 60-minute session; each day becomes a
        // fixed appointment, not a walk-in queue place.
        Schema::table('driving_schools', function (Blueprint $table) {
            $table->unsignedInteger('package_14_price_paisa')->nullable();
            $table->unsignedInteger('package_30_price_paisa')->nullable();
            // Seats per class time, chosen by the school; null falls back
            // to the smaller of instructor and vehicle counts.
            $table->unsignedSmallInteger('class_seats')->nullable();
        });
        Schema::create('class_packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('driving_school_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('days');
            $table->date('start_date');
            $table->string('daily_time', 5);
            $table->unsignedSmallInteger('session_minutes')->default(60);
            $table->unsignedInteger('price_paisa');
            $table->string('status', 20)->default('Active');
            $table->timestamps();
        });
        Schema::create('package_appointments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_package_id')->constrained()->cascadeOnDelete();
            $table->date('appointment_date');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->foreignId('instructor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('lesson_vehicle_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('Booked');
            $table->timestamps();
            $table->index(['appointment_date', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('package_appointments');
        Schema::dropIfExists('class_packages');
        Schema::table('driving_schools', function (Blueprint $table) {
            $table->dropColumn(['package_14_price_paisa', 'package_30_price_paisa', 'class_seats']);
        });
    }
};
