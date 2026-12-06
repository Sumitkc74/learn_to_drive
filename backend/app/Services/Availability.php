<?php

namespace App\Services;

use App\Models\{DrivingLesson, LessonBooking, PackageAppointment, PrivateLessonRequest};
use Illuminate\Support\Facades\DB;

/**
 * One clash rule for every booking system: published lessons, private
 * session requests awaiting an answer, school class sessions, and
 * class-package appointments all block the same instructor, vehicle,
 * and learner. Times are UTC instants everywhere (entered in
 * Asia/Kathmandu, converted on save).
 *
 * Options: excludePackageId, excludeLessonId, excludePrivateRequestId
 * skip the record being moved/checked itself.
 */
class Availability
{
    // Serialize check-then-book across every booking system. Callers
    // run inside a transaction; on Postgres a transaction advisory
    // lock makes a concurrent check wait until the first booking
    // commits, after which its queries see that booking. SQLite
    // (tests) is single-writer already.
    private static function lock(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::select('SELECT pg_advisory_xact_lock(?)', [20261205]);
        }
    }

    public static function instructorBusy(int $instructorId, $start, $end, array $opts = []): bool
    {
        return in_array($instructorId, self::busyInstructorIds($start, $end, $opts), true);
    }

    public static function vehicleBusy(int $vehicleId, $start, $end, array $opts = []): bool
    {
        return in_array($vehicleId, self::busyVehicleIds($start, $end, $opts), true);
    }

    public static function learnerBusy(int $userId, $start, $end, array $opts = []): bool
    {
        self::lock();
        if (LessonBooking::where('learner_id', $userId)->where('status', 'Booked')
            ->whereHas('lesson', fn ($q) => $q->where('cancelled', false)
                ->when($opts['excludeLessonId'] ?? null, fn ($q, $id) => $q->where('id', '!=', $id))
                ->overlapping($start, $end))->exists()) {
            return true;
        }
        if (DB::table('school_class_sessions as s')
            ->join('school_batch_members as m', 'm.school_batch_id', '=', 's.school_batch_id')
            ->where('m.user_id', $userId)->where('s.cancelled', false)
            ->where('s.starts_at', '<', $end)->where('s.ends_at', '>', $start)->exists()) {
            return true;
        }
        if (PrivateLessonRequest::where('learner_id', $userId)
            ->whereIn('status', ['Pending', 'PriceProposed'])
            ->when($opts['excludePrivateRequestId'] ?? null, fn ($q, $id) => $q->where('id', '!=', $id))
            ->get()->contains(fn ($r) => $r->starts_at < $end && $r->endsAt() > $start)) {
            return true;
        }
        return PackageAppointment::where('status', 'Booked')
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)
            ->when($opts['excludePackageId'] ?? null, fn ($q, $id) => $q->where('class_package_id', '!=', $id))
            ->whereHas('package', fn ($q) => $q->where('user_id', $userId))->exists();
    }

    /** Instructor ids blocked at [start, end) by any system. */
    public static function busyInstructorIds($start, $end, array $opts = []): array
    {
        self::lock();
        $ids = DrivingLesson::where('driving_lessons.cancelled', false)
            ->where('driving_lessons.starts_at', '<', $end)
            ->where('driving_lessons.ends_at', '>', $start)
            ->when($opts['excludeLessonId'] ?? null, fn ($q, $id) => $q->where('driving_lessons.id', '!=', $id))
            ->join('lesson_vehicles', 'lesson_vehicles.id', '=', 'driving_lessons.lesson_vehicle_id')
            ->pluck('lesson_vehicles.instructor_id')->all();
        $ids = array_merge($ids, DB::table('school_class_sessions as s')
            ->join('school_batches as b', 'b.id', '=', 's.school_batch_id')
            ->where('s.cancelled', false)
            ->where('s.starts_at', '<', $end)->where('s.ends_at', '>', $start)
            ->pluck('b.instructor_id')->all());
        $ids = array_merge($ids, PrivateLessonRequest::whereIn('status', ['Pending', 'PriceProposed'])
            ->when($opts['excludePrivateRequestId'] ?? null, fn ($q, $id) => $q->where('id', '!=', $id))
            ->get()->filter(fn ($r) => $r->starts_at < $end && $r->endsAt() > $start)
            ->pluck('instructor_id')->all());
        $ids = array_merge($ids, PackageAppointment::where('status', 'Booked')
            ->whereNotNull('instructor_id')
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)
            ->when($opts['excludePackageId'] ?? null, fn ($q, $id) => $q->where('class_package_id', '!=', $id))
            ->pluck('instructor_id')->all());
        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** Vehicle ids blocked at [start, end) by any system. */
    public static function busyVehicleIds($start, $end, array $opts = []): array
    {
        self::lock();
        $ids = DrivingLesson::where('driving_lessons.cancelled', false)
            ->where('driving_lessons.starts_at', '<', $end)
            ->where('driving_lessons.ends_at', '>', $start)
            ->when($opts['excludeLessonId'] ?? null, fn ($q, $id) => $q->where('driving_lessons.id', '!=', $id))
            ->pluck('lesson_vehicle_id')->all();
        $ids = array_merge($ids, PrivateLessonRequest::whereIn('status', ['Pending', 'PriceProposed'])
            ->when($opts['excludePrivateRequestId'] ?? null, fn ($q, $id) => $q->where('id', '!=', $id))
            ->get()->filter(fn ($r) => $r->starts_at < $end && $r->endsAt() > $start)
            ->pluck('lesson_vehicle_id')->all());
        $ids = array_merge($ids, PackageAppointment::where('status', 'Booked')
            ->whereNotNull('lesson_vehicle_id')
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)
            ->when($opts['excludePackageId'] ?? null, fn ($q, $id) => $q->where('class_package_id', '!=', $id))
            ->pluck('lesson_vehicle_id')->all());
        return array_values(array_unique(array_map('intval', $ids)));
    }
}
