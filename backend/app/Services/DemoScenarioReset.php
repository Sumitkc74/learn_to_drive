<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\LessonBooking;
use App\Models\PremiumPayment;
use App\Models\SchoolMembership;
use App\Models\User;
use Database\Seeders\DemoScenarioSeeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Reviewer demo reset: returns ONLY the DemoScenarioSeeder-managed
 * sample data to its fresh, predictable state so the next reviewer
 * sees the same flow (available course, full course with one learner
 * waiting, private session awaiting a price decision, demo accounts
 * with no leftover demo state).
 *
 * Guard rails:
 * - Refuses unless demo scenarios are enabled for this deployment
 *   (config demo.scenarios_enabled), so it can never run where the
 *   sample data was not deliberately switched on.
 * - Demo accounts are matched by their exact scenario emails, the
 *   scenario vehicle by its DEMO-SCENARIO-1 registration, and the
 *   scenario lessons/proposal by their meeting-point markers (the
 *   seeder re-checks those markers and refuses on a name clash).
 * - Refuses if a demo account somehow holds a live (real-money)
 *   Premium payment: that is no longer sample data.
 * - Real schools, ordinary learner accounts, and all content are
 *   untouched. A reviewer's own booking/waitlist entry ON a scenario
 *   lesson is cleared (that seat is the sample), but their account,
 *   notifications, and everything else stay as they are.
 */
class DemoScenarioReset
{
    public const DEMO_EMAILS = [
        'demo.scenario.instructor@example.test',
        'demo.scenario.booked@example.test',
        'demo.scenario.waitlist@example.test',
        'demo.scenario.proposal@example.test',
    ];

    /**
     * @return array<string, int> counts of what was reset/cleared
     */
    public function reset(?int $actorId = null): array
    {
        if (! config('demo.scenarios_enabled')) {
            throw new RuntimeException('Demo scenarios are not enabled on this deployment; nothing was reset.');
        }

        return DB::transaction(function () use ($actorId) {
            $demoUsers = User::whereIn('email', self::DEMO_EMAILS)->lockForUpdate()->get();
            $demoIds = $demoUsers->pluck('id')->all();

            if ($demoIds && PremiumPayment::whereIn('user_id', $demoIds)->where('live', true)->exists()) {
                throw new RuntimeException('A demo account holds a live Premium payment; reset refused so real payment records stay intact.');
            }

            $report = [
                'demo_notifications_cleared' => 0,
                'demo_payments_cleared' => 0,
                'demo_bookings_cancelled' => 0,
                'demo_waitlist_cleared' => 0,
                'demo_memberships_cleared' => 0,
                'scenario_lessons_reset' => 0,
                'private_proposal_reset' => 0,
            ];

            if ($demoIds) {
                // Fresh demo accounts: no leftover notifications, demo
                // payments, bookings, waitlist entries, or memberships
                // from the previous reviewer, and no Premium carried
                // over. The seeder below recreates exactly the sample
                // memberships/booking/waitlist/proposal.
                $report['demo_notifications_cleared'] = DB::table('school_notifications')
                    ->whereIn('user_id', $demoIds)->delete();
                $report['demo_payments_cleared'] = PremiumPayment::whereIn('user_id', $demoIds)
                    ->where('live', false)->delete();
                $report['demo_bookings_cancelled'] = LessonBooking::whereIn('learner_id', $demoIds)
                    ->where('status', 'Booked')
                    ->update(['status' => 'Cancelled', 'active_lesson_id' => null]);
                $report['demo_waitlist_cleared'] = DB::table('lesson_waitlist')
                    ->whereIn('user_id', $demoIds)->delete();
                $report['demo_memberships_cleared'] = SchoolMembership::whereIn('user_id', $demoIds)->delete();
                User::whereIn('id', $demoIds)->update(['premium_until' => null]);
            }

            // Restore the three scenarios with fresh predictable dates
            // (available +7d, full +8d, private +9d, 09:00 Nepal time),
            // freeing the available seat and clearing any waitlist
            // offer left pending on the scenario lessons.
            (new DemoScenarioSeeder)->withForceFreshDates()->run();
            $report['scenario_lessons_reset'] = 2;
            $report['private_proposal_reset'] = 1;

            AuditLog::create([
                'actor_id' => $actorId,
                'event' => 'demo.scenarios_reset',
                'subject_type' => self::class,
                'subject_label' => 'Reviewer demo sample data reset',
                'new_values' => $report,
            ]);

            return $report;
        });
    }
}
