<?php

namespace App\Services;

use App\Models\SchoolMembership;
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
