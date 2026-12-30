<?php

namespace App\Services;

use App\Models\DrivingSchool;
use Illuminate\Support\Facades\{DB, Schema};

/**
 * Removes driving-school rows that were invented for demos instead of
 * sourced from a real listing. Only the exact known invented names
 * below are ever touched, and a row is deleted only when nothing real
 * hangs off it: no live booking mode, no real (non-demo/test)
 * Owner/Manager partner, no live lesson booking, class package or
 * private-session request, no live/non-demo payment, and no join
 * request. Practice/demo rows cascade away with the school. Anything
 * else is left in place for an admin to review — real data is never
 * deleted to tidy a listing.
 */
class InventedSchoolCleanup
{
    public const NAMES = [
        '[DEMO] Kathmandu Driving Academy',
        'Kathmandu Driving Academy',
        '[DEMO] Pokhara Learning School',
        'Pokhara Learning School',
    ];

    /** @return int number of invented school rows deleted */
    public static function cleanup(): int
    {
        $deleted = 0;
        foreach (DrivingSchool::whereIn('name', self::NAMES)->whereNull('demo_session_id')->get() as $school) {
            if (! self::isSafeToDelete($school)) {
                continue;
            }
            DB::transaction(function () use ($school, &$deleted) {
                // Re-check under lock: a real booking/payment landing
                // between the check and the delete must win.
                $locked = DrivingSchool::whereKey($school->id)->lockForUpdate()->first();
                if ($locked && self::isSafeToDelete($locked)) {
                    // Demo payments / booking-change rows restrict
                    // lesson deletion; the guard above has already
                    // proven every payment here is demo-only.
                    $lessonIds = DB::table('driving_lessons')
                        ->join('lesson_vehicles', 'lesson_vehicles.id', '=', 'driving_lessons.lesson_vehicle_id')
                        ->where('lesson_vehicles.driving_school_id', $locked->id)
                        ->pluck('driving_lessons.id');
                    if ($lessonIds->isNotEmpty()) {
                        if (Schema::hasTable('lesson_booking_changes')) {
                            DB::table('lesson_booking_changes')
                                ->where(fn ($q) => $q->whereIn('from_lesson_id', $lessonIds)
                                    ->orWhereIn('to_lesson_id', $lessonIds))->delete();
                        }
                        if (Schema::hasTable('school_lesson_payments')) {
                            $bookingIds = DB::table('lesson_bookings')
                                ->whereIn('driving_lesson_id', $lessonIds)->pluck('id');
                            DB::table('school_lesson_payments')->whereIn('lesson_booking_id', $bookingIds)
                                ->where('live', false)->where('gateway', 'demo')->delete();
                        }
                    }
                    $locked->delete();
                    $deleted++;
                }
            });
        }

        return $deleted;
    }

    public static function isSafeToDelete(DrivingSchool $school): bool
    {
        if (! in_array($school->name, self::NAMES, true) || $school->demo_session_id !== null) {
            return false;
        }
        if (! $school->isPracticeBooking() || $school->partnerMemberships()->exists()) {
            return false;
        }
        $id = $school->id;
        $live = fn (string $table, string $column = 'driving_school_id') => Schema::hasTable($table)
            && DB::table($table)->where($column, $id)->where('booking_mode', 'live')->exists();

        if ($live('school_memberships') || $live('class_packages') || $live('private_lesson_requests')) {
            return false;
        }
        if (Schema::hasTable('school_join_requests')
            && DB::table('school_join_requests')->where('driving_school_id', $id)->exists()) {
            return false;
        }
        // Live bookings/payments reach the school through its vehicles.
        $lessonIds = DB::table('driving_lessons')
            ->join('lesson_vehicles', 'lesson_vehicles.id', '=', 'driving_lessons.lesson_vehicle_id')
            ->where('lesson_vehicles.driving_school_id', $id)
            ->pluck('driving_lessons.id');
        if ($lessonIds->isEmpty()) {
            return true;
        }
        if (DB::table('lesson_bookings')->whereIn('driving_lesson_id', $lessonIds)
            ->where('booking_mode', 'live')->exists()) {
            return false;
        }
        if (Schema::hasTable('school_lesson_payments')) {
            $bookingIds = DB::table('lesson_bookings')->whereIn('driving_lesson_id', $lessonIds)->pluck('id');
            if ($bookingIds->isNotEmpty() && DB::table('school_lesson_payments')
                ->whereIn('lesson_booking_id', $bookingIds)
                ->where(fn ($q) => $q->where('live', true)->orWhere('gateway', '!=', 'demo'))
                ->exists()) {
                return false;
            }
        }

        return true;
    }
}
