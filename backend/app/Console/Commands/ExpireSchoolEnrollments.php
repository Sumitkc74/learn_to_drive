<?php
namespace App\Console\Commands;
use App\Models\SchoolMembership;
use App\Services\SchoolEnrollment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
class ExpireSchoolEnrollments extends Command {
    protected $signature = 'schools:expire-enrollments {--dry-run : Show eligible enrolments without changing them}';
    protected $description = 'End student enrolments whose scheduled end time has passed';
    public function handle(): int {
        if (!$this->option('dry-run')) SchoolEnrollment::expireStaleJoinRequests();
        $count = 0;
        SchoolMembership::where('role', 'Student')->where('enrollment_status', 'Active')
            ->whereNotNull('enrollment_ends_at')->where('enrollment_ends_at', '<=', now())
            ->orderBy('id')->chunkById(100, function ($memberships) use (&$count) {
                foreach ($memberships as $membership) DB::transaction(function () use ($membership, &$count) {
                    $current = SchoolMembership::lockForUpdate()->find($membership->id);
                    if (!$current || $current->role !== 'Student' || $current->enrollment_status !== 'Active'
                        || !$current->enrollment_ends_at || $current->enrollment_ends_at->isFuture()) return;
                    $count++;
                    if ($this->option('dry-run')) return;
                    $current->update(['enrollment_status' => 'Ended']);
                    SchoolEnrollment::detachFutureBatches($current->driving_school_id, $current->user_id);
                    SchoolEnrollment::cancelFutureLearnerHolds($current->driving_school_id, $current->user_id);
                });
            });
        $this->info(($this->option('dry-run') ? 'Eligible: ' : 'Ended: ').$count.' enrolments.');
        return self::SUCCESS;
    }
}
