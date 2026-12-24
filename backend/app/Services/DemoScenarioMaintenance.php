<?php

namespace App\Services;

use App\Models\DrivingLesson;
use App\Models\LessonVehicle;
use App\Models\SchoolMembership;
use Database\Seeders\DemoScenarioSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Keeps a fresh reviewer able to book a practice course immediately.
 *
 * The boot-time seeder alone leaves a gap: once a reviewer books the
 * available scenario course, the next reviewer sees only waitlist /
 * held seats until a reboot or an admin reset. Course-list views call
 * this first; it is a cheap existence check when any practice course
 * is already bookable, and otherwise restores/creates the next demo
 * slot without cancelling anyone's booking and without touching the
 * full-course or private-session scenarios. No public reset: this
 * only ever adds the missing bookable slot.
 */
class DemoScenarioMaintenance
{
    public static function ensureBookablePracticeCourse(): void
    {
        if (! config('demo.scenarios_enabled') || self::bookablePracticeCourseExists()) {
            return;
        }

        DB::transaction(function () {
            // Re-check under lock so concurrent first views create one slot.
            $vehicle = LessonVehicle::where('registration', 'DEMO-SCENARIO-1')
                ->lockForUpdate()->first();
            if (self::bookablePracticeCourseExists()) {
                return;
            }
            if (! $vehicle
                || $vehicle->name !== 'Training hatchback'
                || $vehicle->school?->status !== 'Approved'
                || $vehicle->instructor?->email !== 'demo.scenario.instructor@example.test') {
                // Scenarios never seeded, or the sample setup drifted:
                // the seeder rebuilds it (and refuses on a name clash).
                (new DemoScenarioSeeder)->run();

                return;
            }
            // Repair only the demo instructor's visibility prerequisites.
            if (! $vehicle->instructor->is_active) {
                $vehicle->instructor->forceFill(['is_active' => true])->save();
            }
            SchoolMembership::updateOrCreate(
                ['driving_school_id' => $vehicle->driving_school_id, 'user_id' => $vehicle->instructor_id],
                ['role' => 'Instructor', 'enrollment_status' => 'Active']
            );
            (new DemoScenarioSeeder)->ensureAvailableSlot($vehicle);
        });
    }

    private static function bookablePracticeCourseExists(): bool
    {
        // The predictable scenario slot specifically: regional demo
        // schools also offer practice courses, but the reviewer
        // scenario must still be restored when its seat is taken.
        return DrivingLesson::availableProvider()
            ->where('scenario_key', 'available')
            ->where('cancelled', false)
            ->where('starts_at', '>', now())
            ->whereDoesntHave('bookings', fn ($b) => $b->where('status', 'Booked'))
            ->whereHas('vehicle.school', fn ($s) => $s->where(fn ($q) => $q
                ->whereNull('booking_mode')->orWhere('booking_mode', '!=', 'live')))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('lesson_waitlist')
                ->whereColumn('lesson_waitlist.driving_lesson_id', 'driving_lessons.id')
                ->where('lesson_waitlist.status', 'Offered')
                ->where('lesson_waitlist.held_until', '>', now()))
            ->exists();
    }
}
