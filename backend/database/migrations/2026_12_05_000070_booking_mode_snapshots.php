<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Snapshot the school's booking mode onto each record when it is
     * created. History, notifications and checkout must read the
     * stored value: flipping a school from practice to live must not
     * turn old practice bookings/enrollments/packages into real ones.
     * Existing rows are backfilled from their school's current mode
     * (the best available record of how they were created).
     */
    public function up(): void
    {
        foreach (['lesson_bookings', 'school_memberships', 'class_packages', 'private_lesson_requests'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->string('booking_mode', 20)->default('practice');
            });
        }

        DB::statement(
            'UPDATE lesson_bookings SET booking_mode = COALESCE(('
            .'SELECT driving_schools.booking_mode FROM driving_lessons '
            .'JOIN lesson_vehicles ON lesson_vehicles.id = driving_lessons.lesson_vehicle_id '
            .'JOIN driving_schools ON driving_schools.id = lesson_vehicles.driving_school_id '
            .'WHERE driving_lessons.id = lesson_bookings.driving_lesson_id'
            ."), 'practice')"
        );
        foreach (['school_memberships', 'class_packages', 'private_lesson_requests'] as $table) {
            DB::statement(
                "UPDATE {$table} SET booking_mode = COALESCE(("
                .'SELECT driving_schools.booking_mode FROM driving_schools '
                ."WHERE driving_schools.id = {$table}.driving_school_id"
                ."), 'practice')"
            );
        }
    }

    public function down(): void
    {
        foreach (['lesson_bookings', 'school_memberships', 'class_packages', 'private_lesson_requests'] as $table) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn('booking_mode'));
        }
    }
};
