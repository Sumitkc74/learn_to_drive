<?php

namespace App\Services;

use App\Models\{ClassPackage, DrivingLesson, LessonBooking, LessonSchedule, PackageSwapRequest, PrivateLessonRequest, SchoolLessonPayment, SchoolMembership};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shared enrolment bookkeeping so every path that creates, converts or
 * removes a school membership (direct enrol, join approval, invitation
 * acceptance, role change, member removal) leaves the same consistent
 * state behind: no stale pending join/invitation, no stale batch
 * roster or batch-instructor references, and a dated fee-ledger entry
 * whenever a fee becomes owed.
 */
class SchoolEnrollment
{
    /** Record a fee becoming owed (or a signed adjustment). */
    public static function recordFee(SchoolMembership $membership, int $amountPaisa, string $source): void
    {
        if ($amountPaisa === 0 || !Schema::hasTable('school_enrollment_fee_ledger')) {
            return;
        }
        DB::table('school_enrollment_fee_ledger')->insert([
            'driving_school_id' => $membership->driving_school_id,
            'user_id' => $membership->user_id,
            'school_membership_id' => $membership->id,
            'amount_paisa' => $amountPaisa,
            'source' => $source,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Expire any pending join request / invitation for this user at
     * this school. Once someone is a member (by any path) a leftover
     * pending request must not later silently re-apply old terms.
     */
    public static function clearPending(int $schoolId, int $userId): void
    {
        $join = DB::table('school_join_requests')
            ->where('driving_school_id', $schoolId)->where('user_id', $userId)
            ->where('status', 'Pending');
        $join->update(Schema::hasColumn('school_join_requests', 'pending_key')
            ? ['status' => 'Expired', 'pending_key' => null, 'updated_at' => now()]
            : ['status' => 'Expired', 'updated_at' => now()]);
        DB::table('school_invitations')
            ->where('driving_school_id', $schoolId)->where('user_id', $userId)
            ->where('status', 'Pending')
            ->update(['status' => 'Expired', 'updated_at' => now()]);
    }

    /** Expire pending join requests past their expiry (30 days). */
    public static function expireStaleJoinRequests(?int $schoolId = null, ?int $userId = null): void
    {
        $query = DB::table('school_join_requests')->where('status', 'Pending')
            ->when($schoolId, fn ($q) => $q->where('driving_school_id', $schoolId))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->where(function ($q) {
                $q->where(function ($x) {
                    if (Schema::hasColumn('school_join_requests', 'expires_at')) {
                        $x->whereNotNull('expires_at')->where('expires_at', '<=', now());
                    }
                })->orWhere('created_at', '<=', now()->subDays(30));
            });
        $query->update(Schema::hasColumn('school_join_requests', 'pending_key')
            ? ['status' => 'Expired', 'pending_key' => null, 'updated_at' => now()]
            : ['status' => 'Expired', 'updated_at' => now()]);
    }

    /**
     * Remove the user from this school's batches that are still
     * running or upcoming, so roster/capacity/notifications stop
     * counting them. Finished batches keep their historical roster;
     * attendance and feedback rows are separate and untouched.
     */
    public static function detachFutureBatches(int $schoolId, int $userId): void
    {
        $today = now('Asia/Kathmandu')->toDateString();
        $batchIds = DB::table('school_batches as b')
            ->join('school_courses as c', 'c.id', '=', 'b.school_course_id')
            ->where('c.driving_school_id', $schoolId)
            ->where(function ($q) use ($today) {
                $q->where('b.ends_on', '>=', $today)
                    ->orWhereExists(fn ($x) => $x->selectRaw('1')
                        ->from('school_class_sessions as s')
                        ->whereColumn('s.school_batch_id', 'b.id')
                        ->where('s.cancelled', false)->where('s.ends_at', '>', now()));
            })
            ->pluck('b.id');
        if ($batchIds->isNotEmpty()) {
            DB::table('school_batch_members')->whereIn('school_batch_id', $batchIds)
                ->where('user_id', $userId)->delete();
        }
    }

    /**
     * Clear this user as instructor of this school's batches. The
     * batch keeps its roster/sessions with no instructor until an
     * Owner/Manager reassigns one; scheduling new sessions is refused
     * while instructor_id is null.
     */
    public static function clearInstructorBatches(int $schoolId, int $userId): void
    {
        $batchIds = DB::table('school_batches as b')
            ->join('school_courses as c', 'c.id', '=', 'b.school_course_id')
            ->where('c.driving_school_id', $schoolId)
            ->where('b.instructor_id', $userId)->pluck('b.id');
        if ($batchIds->isNotEmpty()) {
            DB::table('school_batches')->whereIn('id', $batchIds)
                ->update(['instructor_id' => null, 'updated_at' => now()]);
        }
    }

    /**
     * Cancel everything a departed learner still holds at this school:
     * future lesson bookings (paid ones move to RefundRequested, the
     * same pattern as a learner/instructor cancellation), waitlist
     * entries, active class packages and pending private-session
     * requests. Without this a removed/ended learner keeps blocking
     * seats, instructors and vehicles indefinitely. Callers run this
     * inside their transaction; past/completed records are untouched.
     */
    public static function cancelFutureLearnerHolds(int $schoolId, int $userId, string $reason = 'Enrollment ended'): void
    {
        // Waitlist first, so releasing a cancelled booking below cannot
        // offer the seat back to the departed learner.
        $waitlistLessonIds = DB::table('lesson_waitlist as w')
            ->join('driving_lessons as l', 'l.id', '=', 'w.driving_lesson_id')
            ->join('lesson_vehicles as v', 'v.id', '=', 'l.lesson_vehicle_id')
            ->where('v.driving_school_id', $schoolId)->where('w.user_id', $userId)
            ->whereIn('w.status', ['Waiting', 'Notified', 'Offered'])
            ->where('l.starts_at', '>', now())->pluck('w.driving_lesson_id');
        if ($waitlistLessonIds->isNotEmpty()) {
            DB::table('lesson_waitlist')->whereIn('driving_lesson_id', $waitlistLessonIds)
                ->where('user_id', $userId)->whereIn('status', ['Waiting', 'Notified', 'Offered'])
                ->update(['status' => 'Cancelled', 'held_until' => null, 'updated_at' => now()]);
        }

        $bookings = LessonBooking::where('learner_id', $userId)->where('status', 'Booked')
            ->whereHas('lesson', fn ($q) => $q->where('cancelled', false)->where('starts_at', '>', now())
                ->whereHas('vehicle', fn ($v) => $v->where('driving_school_id', $schoolId)))
            ->with('lesson.vehicle')->orderBy('id')->lockForUpdate()->get();
        foreach ($bookings as $booking) {
            $booking->update(['status' => 'Cancelled', 'active_lesson_id' => null]);
            SchoolLessonPayment::where('lesson_booking_id', $booking->id)
                ->where('status', 'Paid')->update(['status' => 'RefundRequested']);
            SchoolNotifications::send($userId, $booking->isPracticeBooking()
                ? 'Your practice booking was cancelled because your enrollment at the school ended. No real seat was reserved.'
                : 'Your driving lesson booking was cancelled because your enrollment at the school ended. Check any refund status.');
            $instructorId = $booking->lesson?->vehicle?->instructor_id;
            if (!$booking->isPracticeBooking() && $instructorId && (int) $instructorId !== $userId) {
                SchoolNotifications::send((int) $instructorId, 'A learner booking was cancelled because their enrollment at the school ended.');
            }
            // Offer the freed seat to the next waitlisted learner.
            LessonWaitlist::released((int) $booking->driving_lesson_id);
        }
        // An offered waitlist hold the departed learner gave up (on a
        // lesson they had not booked) advances to the next learner too.
        foreach ($waitlistLessonIds->unique() as $lessonId) {
            LessonWaitlist::released((int) $lessonId);
        }

        $packages = ClassPackage::where('user_id', $userId)->where('driving_school_id', $schoolId)
            ->where('status', 'Active')->orderBy('id')->lockForUpdate()->get();
        foreach ($packages as $package) {
            self::cancelPackage($package, 'because your enrollment at the school ended');
        }
        // Swap requests involving the departed learner, and any hold
        // they themselves were granted, must not keep blocking a daily
        // time for everyone else. (An accepted hold granted to someone
        // else stays: the target departing does not revoke it.)
        PackageSwapRequest::where('driving_school_id', $schoolId)
            ->where(fn ($q) => $q->where('requester_id', $userId)->orWhere('target_user_id', $userId))
            ->where('status', 'Pending')
            ->update(['status' => 'Expired', 'held_until' => null]);
        PackageSwapRequest::where('driving_school_id', $schoolId)
            ->where('requester_id', $userId)->where('status', 'Accepted')
            ->update(['status' => 'Expired', 'held_until' => null]);

        $requests = PrivateLessonRequest::where('learner_id', $userId)
            ->where('driving_school_id', $schoolId)
            ->whereIn('status', ['Pending', 'PriceProposed'])->where('starts_at', '>', now())
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($requests as $request) {
            $request->update(['status' => 'Cancelled', 'decline_reason' => $reason]);
            SchoolNotifications::send($userId, $request->isPracticeBooking()
                ? 'Your practice private session request was cancelled because your enrollment at the school ended.'
                : 'Your private session request was cancelled because your enrollment at the school ended.');
            if ((int) $request->instructor_id !== $userId) {
                SchoolNotifications::send((int) $request->instructor_id, $request->isPracticeBooking()
                    ? 'Practice request: a private session request was cancelled because the learner enrollment ended.'
                    : 'A private session request was cancelled because the learner enrollment ended.');
            }
        }
    }

    /**
     * Cancel everything a removed instructor still holds at this
     * school: recurring schedules are deactivated, future published
     * lessons are cancelled (bookings cancelled, paid ones move to
     * RefundRequested, waitlist notified — via LessonCancellation),
     * pending private-session requests are declined, and active class
     * packages with future appointments assigned to them are cancelled.
     * Callers run this inside their transaction.
     */
    public static function cancelFutureInstructorHolds(int $schoolId, int $userId, string $reason = 'Instructor membership ended'): void
    {
        self::deactivateInstructorSchedules($schoolId, $userId);

        $lessons = DrivingLesson::where('cancelled', false)->where('starts_at', '>', now())
            ->whereHas('vehicle', fn ($q) => $q->where('driving_school_id', $schoolId)
                ->where('instructor_id', $userId))
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($lessons as $lesson) {
            LessonCancellation::cancel($lesson, 'instructor');
        }

        $requests = PrivateLessonRequest::where('instructor_id', $userId)
            ->where('driving_school_id', $schoolId)
            ->whereIn('status', ['Pending', 'PriceProposed'])->where('starts_at', '>', now())
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($requests as $request) {
            $request->update(['status' => 'Declined', 'decline_reason' => $reason]);
            SchoolNotifications::send((int) $request->learner_id, $request->isPracticeBooking()
                ? 'Your practice private session request was declined because the instructor is no longer at the school.'
                : 'Your private session request was declined because the instructor is no longer at the school.');
        }

        $packages = ClassPackage::where('driving_school_id', $schoolId)->where('status', 'Active')
            ->whereHas('appointments', fn ($q) => $q->where('status', 'Booked')
                ->where('starts_at', '>', now())->where('instructor_id', $userId))
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($packages as $package) {
            self::cancelPackage($package, 'because the assigned instructor is no longer at the school');
        }
    }

    /** Stop a departed instructor's recurring patterns at this school. */
    public static function deactivateInstructorSchedules(int $schoolId, int $userId): void
    {
        LessonSchedule::where('instructor_id', $userId)->where('active', true)
            ->whereHas('vehicle', fn ($q) => $q->where('driving_school_id', $schoolId))
            ->update(['active' => false]);
    }

    /**
     * Cancel one active package: future appointments freed, pending
     * swaps against it expired, owner notified. A package whose
     * appointments have all ended completes instead of cancelling.
     */
    private static function cancelPackage(ClassPackage $package, string $because): void
    {
        $package->refreshCompletion();
        if ($package->status !== 'Active') {
            return;
        }
        if (!$package->appointments()->where('status', 'Booked')->where('starts_at', '>', now())->exists()) {
            return;
        }
        $package->appointments()->where('status', 'Booked')->where('starts_at', '>', now())
            ->update(['status' => 'Cancelled']);
        $package->update(['status' => 'Cancelled']);
        PackageSwapRequest::where('class_package_id', $package->id)
            ->where('status', 'Pending')
            ->update(['status' => 'Expired', 'held_until' => null]);
        SchoolNotifications::send((int) $package->user_id,
            ($package->isPracticeBooking() ? 'Practice package cancelled. ' : '')
            .'Your class package was cancelled '.$because.'. Future sessions are freed.',
            'package');
    }

    /** Notify the school's Owner/Managers (optionally excluding one). */
    public static function notifyStaff(int $schoolId, string $message, ?int $excludeUserId = null): void
    {
        $ids = SchoolMembership::where('driving_school_id', $schoolId)
            ->whereIn('role', ['Owner', 'Manager'])
            ->when($excludeUserId, fn ($q) => $q->where('user_id', '!=', $excludeUserId))
            ->pluck('user_id');
        foreach ($ids as $id) {
            SchoolNotifications::send((int) $id, $message);
        }
    }
}
