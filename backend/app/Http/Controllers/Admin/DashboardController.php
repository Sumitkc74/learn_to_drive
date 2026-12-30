<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiUsageLog;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\DrivingSchool;
use App\Models\GovernmentNoticeImport;
use App\Models\LearningContentImport;
use App\Models\ClassPackage;
use App\Models\LessonBooking;
use App\Models\Notice;
use App\Models\PdfExtractionRun;
use App\Models\PdfQuestionImport;
use App\Models\PremiumChatTurn;
use App\Models\PremiumPayment;
use App\Models\PrivateLessonRequest;
use App\Models\Question;
use App\Models\SchoolLessonPayment;
use App\Models\User;
use App\Models\LearnerPracticeAttempt;
use App\Models\UserHistory;
use App\Services\AdminSystemHealth;
use App\Services\ContentReadiness;
use App\Support\DemoPrivacy;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index()
    {
        // Demo admin: dashboard panels describe the visitor's own
        // demo copy only. Content-readiness, system-health and
        // import-alert panels are real operational state with no
        // visitor-copy equivalent, so they render unavailable/empty
        // instead of leaking real queue and infrastructure counts.
        $demoAdmin = DemoPrivacy::isDemoAdmin();

        return view('admin.dashboard', $this->dashboardData() + [
            'contentReadiness' => $demoAdmin ? null : $this->safe(fn () => app(ContentReadiness::class)->summary()),
            'systemHealth' => $demoAdmin ? null : $this->safe(fn () => app(AdminSystemHealth::class)->snapshot()),
            'importAlerts' => $demoAdmin
                ? ['failed_sources' => 0, 'needs_review' => 0, 'failed_ai' => 0, 'failed_ai_today' => 0, 'expiring' => 0, 'declined_rates' => 0, 'link_check' => null]
                : $this->importAlerts(),
        ]);
    }

    /** Analytics ranges in days; 180 (6 months) is the default view. */
    public const ANALYTICS_RANGES = [30, 90, 180, 365];

    public function analytics(Request $request)
    {
        $range = (int) ($request->validate([
            'range' => ['nullable', Rule::in(self::ANALYTICS_RANGES)],
        ])['range'] ?? 180);

        return view('admin.analytics', $this->dashboardData($range) + [
            'analyticsRange' => $range,
            'analyticsRanges' => self::ANALYTICS_RANGES,
            // Range start in Nepal time, matching the signup buckets.
            'rangeStart' => Carbon::now('Asia/Kathmandu')->subDays($range - 1)->startOfDay(),
            'passingScore' => AppSetting::read('exam_passing_score'),
        ]);
    }

    /**
     * One failing panel must not take down the whole dashboard: every
     * group below degrades to null-filled values (rendered as "—") when
     * its query fails, and the failure is reported for investigation.
     * Live, the dashboard 500'd on every load after the 719d7fbc deploy;
     * a missing rates_declined_at column is the leading suspect (it is
     * the only dashboard-only query added by that deploy), but the exact
     * live cause is unproven — no live logs or DB access were available.
     */
    private function dashboardData(?int $rangeDays = null): array
    {
        // Analytics passes a range so attempts, misses and signups all
        // describe the same window; the dashboard keeps all-time
        // performance and the last 6 signup months.
        // Nepal midnight, matching the analytics label and signup
        // buckets; converted to UTC at query time (created_at is UTC).
        // now() here was UTC midnight, so attempts used a window
        // shifted 5h45m from the labelled range.
        $rangeStart = $rangeDays === null ? null : Carbon::now('Asia/Kathmandu')->subDays($rangeDays - 1)->startOfDay();
        // Demo admin aggregates come from the visitor's demo copy
        // (its five role accounts), never from real accounts.
        $demoAdmin = DemoPrivacy::isDemoAdmin();
        $userBase = fn () => $demoAdmin ? DemoPrivacy::visitorUsers() : User::notDemoOrTestAccount();
        $users = $this->safe(fn () => ['total' => $userBase()->count(), 'premium' => $userBase()->withPremiumAccess()->count(), 'verified' => $userBase()->whereNotNull('email_verified_at')->whereNotNull('phone_verified_at')->count(), 'new_this_month' => $userBase()->where('created_at', '>=', now()->startOfMonth())->count(), 'demo' => $demoAdmin ? DemoPrivacy::visitorUsers()->count() : User::where('is_demo', true)->count()], ['total' => null, 'premium' => null, 'verified' => null, 'new_this_month' => null, 'demo' => null]);
        $questions = $this->safe(fn () => [
            'total' => Question::count(),
            'published' => Question::where('status', 'Published')->count(),
            'draft' => Question::where('status', 'Draft')->count(),
            'archived' => Question::where('status', 'Archived')->count(),
            // Publication (visible to learners) is not verification
            // (answer key checked, answer_verified_at set): a question
            // can be published but unverified, or verified but Draft.
            'verified' => Question::whereNotNull('answer_verified_at')->count(),
            'published_verified' => Question::where('status', 'Published')->whereNotNull('answer_verified_at')->count(),
            'published_unverified' => Question::where('status', 'Published')->whereNull('answer_verified_at')->count(),
        ], ['total' => null, 'published' => null, 'draft' => null, 'archived' => null, 'verified' => null, 'published_verified' => null, 'published_unverified' => null]);
        $operations = $this->safe(function () use ($demoAdmin) {
            if ($demoAdmin) {
                // Visitor copy: cloned school, its practice bookings
                // and any payments those demo accounts made.
                $bookings = fn () => LessonBooking::whereIn('learner_id', DemoPrivacy::visitorUserIds());
                $schoolPayments = fn () => SchoolLessonPayment::whereHas('booking', fn ($q) => $q->whereIn('learner_id', DemoPrivacy::visitorUserIds()));

                return ['schools' => DemoPrivacy::visitorSchools()->count(), 'schools_pending' => DemoPrivacy::visitorSchools()->where('status', 'Pending')->count(), 'lesson_bookings' => $bookings()->count(), 'school_payments' => $schoolPayments()->count(), 'school_paid_paisa' => $schoolPayments()->where('status', 'Paid')->sum('amount_paisa'), 'premium_payments' => PremiumPayment::whereIn('user_id', DemoPrivacy::visitorUserIds())->count()];
            }

            return ['schools' => DrivingSchool::publicListing()->count(), 'schools_pending' => DrivingSchool::publicListing()->where('status', 'Pending')->count(), 'lesson_bookings' => LessonBooking::whereHas('learner', fn ($q) => $q->notDemoOrTestAccount())->where('booking_mode', 'live')->count(), 'school_payments' => SchoolLessonPayment::where('live', true)->whereHas('booking', fn ($q) => $q->where('booking_mode', 'live')->whereHas('learner', fn ($u) => $u->notDemoOrTestAccount()))->count(), 'school_paid_paisa' => SchoolLessonPayment::where('status', 'Paid')->where('live', true)->whereHas('booking', fn ($q) => $q->where('booking_mode', 'live')->whereHas('learner', fn ($u) => $u->notDemoOrTestAccount()))->sum('amount_paisa'), 'premium_payments' => PremiumPayment::where('live', true)->whereHas('user', fn ($q) => $q->notDemoOrTestAccount())->count()];
        }, ['schools' => null, 'schools_pending' => null, 'lesson_bookings' => null, 'school_payments' => null, 'school_paid_paisa' => null, 'premium_payments' => null]);
        $passingScore = AppSetting::read('exam_passing_score');
        // The attempt scan decodes every learner attempt in PHP, so cache
        // the aggregates for 5 minutes instead of recomputing them on
        // every dashboard and analytics load. Only the miss counts are
        // cached; the most-missed questions themselves are re-queried
        // fresh below, so an edited or deleted question never lingers.
        // Question-level data lives in the practice-attempt snapshot
        // (question IDs + correct letter + the learner's answers).
        // UserHistory rows written by PracticeAttemptGrader store the
        // question *text* in attempted_questions (the learner archive
        // displays it), so the old scan — which required numeric IDs —
        // silently counted zero misses and "Frequently Missed" was
        // always empty despite failed attempts. Legacy UserHistory
        // rows that do carry numeric IDs (pre-retirement mobile
        // records, no matching practice attempt) are still counted;
        // text rows are skipped here because the same completed
        // attempt is already counted from its snapshot, and counting
        // both would double every web attempt.
        $cached = $this->safe(function () use ($passingScore, $rangeStart, $demoAdmin) {
            // Per-visitor cache key: a demo admin must never read the
            // real-account aggregates from cache, nor pollute them.
            $scopeKey = $demoAdmin ? 'demo_'.(DemoPrivacy::sessionId() ?? 'user_'.auth()->id()) : 'real_accounts';
            $cacheKey = 'admin_dashboard_performance_v4_'.$scopeKey.'_'.($rangeStart?->toDateString() ?? 'all').'_'.$passingScore;
            return Cache::remember($cacheKey, 300, function () use ($passingScore, $rangeStart, $demoAdmin) {
                $attemptCount = 0;
                $scoreTotal = 0;
                $passed = 0;
                $learners = [];
                $learnerDays = [];
                $misses = [];
                $seen = [];
                $licence = [];
                $record = function (int $userId, float $scorePercent, $when) use (&$attemptCount, &$scoreTotal, &$passed, &$learners, &$learnerDays, $passingScore) {
                    $attemptCount++;
                    $scoreTotal += $scorePercent;
                    $passed += (int) ($scorePercent >= $passingScore);
                    $learners[$userId] = true;
                    if ($when !== null) {
                        $learnerDays[$userId][Carbon::parse($when)->setTimezone('Asia/Kathmandu')->toDateString()] = true;
                    }
                };
                $recordAnswer = function (?int $questionId, ?string $licenceCategory, bool $correct) use (&$misses, &$seen, &$licence) {
                    $bucket = $licenceCategory ?: 'Not categorised';
                    $licence[$bucket] ??= ['licence_category' => $bucket, 'answered' => 0, 'misses' => 0];
                    $licence[$bucket]['answered']++;
                    if (! $correct) {
                        $licence[$bucket]['misses']++;
                    }
                    if ($questionId !== null) {
                        $seen[$questionId] = ($seen[$questionId] ?? 0) + 1;
                        if (! $correct) {
                            $misses[$questionId] = ($misses[$questionId] ?? 0) + 1;
                        }
                    }
                };

                $completed = ($demoAdmin
                    ? LearnerPracticeAttempt::whereIn('user_id', DemoPrivacy::visitorUserIds())
                    : LearnerPracticeAttempt::whereHas('user', fn ($q) => $q->notDemoOrTestAccount()))
                    ->whereNotNull('completed_at');
                if ($rangeStart !== null) {
                    $completed->where('completed_at', '>=', $rangeStart->copy()->utc());
                }
                // Licence category: snapshot value when present (newer
                // attempts), else the live question row; a deleted
                // question with no snapshot category is "Not
                // categorised", never guessed.
                $pendingLicence = [];
                foreach ($completed->select(['id', 'user_id', 'questions', 'answers', 'score', 'completed_at'])->cursor() as $attempt) {
                    $questions = is_array($attempt->questions) ? $attempt->questions : [];
                    $answers = is_array($attempt->answers) ? $attempt->answers : [];
                    if ($questions === []) {
                        continue;
                    }
                    $record((int) $attempt->user_id, (int) $attempt->score / count($questions) * 100, $attempt->completed_at);
                    foreach ($questions as $saved) {
                        if (! is_array($saved) || ! isset($saved['id'], $saved['correct'])) {
                            continue;
                        }
                        $answer = $answers[$saved['id']] ?? $answers[(string) $saved['id']] ?? null;
                        if ($answer === null || $answer === '') {
                            continue; // unanswered: not in the answered denominator
                        }
                        $correct = $answer === $saved['correct'];
                        if (array_key_exists('licence_category', $saved)) {
                            $recordAnswer((int) $saved['id'], $saved['licence_category'], $correct);
                        } else {
                            $pendingLicence[] = [(int) $saved['id'], $correct];
                        }
                    }
                }
                if ($pendingLicence !== []) {
                    $categories = Question::withTrashed()
                        ->whereIn('id', array_unique(array_column($pendingLicence, 0)))
                        ->pluck('licence_category', 'id');
                    foreach ($pendingLicence as [$questionId, $correct]) {
                        $recordAnswer($questionId, $categories[$questionId] ?? null, $correct);
                    }
                }

                $legacy = $demoAdmin
                    ? UserHistory::whereIn('user_id', DemoPrivacy::visitorUserIds())
                    : UserHistory::whereHas('user', fn ($q) => $q->notDemoOrTestAccount());
                if ($rangeStart !== null) {
                    $legacy->where('created_at', '>=', $rangeStart->copy()->utc());
                }
                foreach ($legacy->select(['id', 'user_id', 'attempted_questions', 'correct_options', 'selected_options', 'created_at'])->cursor() as $attempt) {
                    $questionIds = $this->decode($attempt->attempted_questions);
                    if ($questionIds === [] || array_filter($questionIds, fn ($id) => ! is_numeric($id)) !== []) {
                        continue; // text row: duplicate of a snapshot attempt (see above)
                    }
                    $correct = $this->decode($attempt->correct_options);
                    $selected = $this->decode($attempt->selected_options);
                    $record((int) $attempt->user_id, $attempt->score_percentage, $attempt->created_at);
                    $categories = Question::withTrashed()->whereIn('id', $questionIds)->pluck('licence_category', 'id');
                    foreach ($questionIds as $index => $id) {
                        if (isset($correct[$index], $selected[$index]) && $selected[$index] !== '') {
                            $recordAnswer((int) $id, $categories[(int) $id] ?? null, $correct[$index] === $selected[$index]);
                        }
                    }
                }

                // Completion: sessions started in the range (practice
                // attempts only; legacy history has no started state)
                // and how many of those were completed.
                $startedQuery = $demoAdmin
                    ? LearnerPracticeAttempt::whereIn('user_id', DemoPrivacy::visitorUserIds())
                    : LearnerPracticeAttempt::whereHas('user', fn ($q) => $q->notDemoOrTestAccount());
                if ($rangeStart !== null) {
                    $startedQuery->where('created_at', '>=', $rangeStart->copy()->utc());
                }
                $started = (clone $startedQuery)->count();
                $startedCompleted = (clone $startedQuery)->whereNotNull('completed_at')->count();
                // Retention proxy: active learners who completed
                // attempts on at least two different Nepal days in the
                // range (came back another day), out of active learners.
                $repeatLearners = count(array_filter($learnerDays, fn ($days) => count($days) >= 2));

                $licenceBreakdown = collect($licence)
                    ->map(fn ($row) => $row + ['miss_rate' => $row['answered'] ? (int) round($row['misses'] / $row['answered'] * 100) : null])
                    ->sortByDesc('answered')->values()->all();

                return [
                    // Null rate/average when there are no attempts: 0%
                    // would read as "everyone failed" instead of "no data".
                    'performance' => [
                        'attempts' => $attemptCount,
                        'passed' => $passed,
                        'average' => $attemptCount ? (int) round($scoreTotal / $attemptCount) : null,
                        'pass_rate' => $attemptCount ? (int) round($passed / $attemptCount * 100) : null,
                        'active_learners' => count($learners),
                        'started' => $started,
                        'started_completed' => $startedCompleted,
                        'completion_rate' => $started ? (int) round($startedCompleted / $started * 100) : null,
                        'repeat_learners' => $repeatLearners,
                        'repeat_rate' => count($learners) ? (int) round($repeatLearners / count($learners) * 100) : null,
                    ],
                    'misses' => $misses,
                    'seen' => $seen,
                    'licence_breakdown' => $licenceBreakdown,
                ];
            });
        }, ['performance' => ['attempts' => null, 'passed' => null, 'average' => null, 'pass_rate' => null, 'active_learners' => null, 'started' => null, 'started_completed' => null, 'completion_rate' => null, 'repeat_learners' => null, 'repeat_rate' => null], 'misses' => [], 'seen' => [], 'licence_breakdown' => []]);
        $performance = $cached['performance'];
        // Signup buckets match the analytics range: daily for 30 days,
        // weekly for 90, monthly for 180/365 (and the dashboard).
        [$bucketStarts, $bucketEnd, $labelFormat] = match ($rangeDays) {
            30 => [collect(range(29, 0))->map(fn ($offset) => Carbon::now('Asia/Kathmandu')->startOfDay()->subDays($offset)), fn ($start) => $start->copy()->addDay(), 'M j'],
            90 => [collect(range(12, 0))->map(fn ($offset) => Carbon::now('Asia/Kathmandu')->startOfWeek()->subWeeks($offset)), fn ($start) => $start->copy()->addWeek(), 'M j'],
            365 => [collect(range(11, 0))->map(fn ($offset) => Carbon::now('Asia/Kathmandu')->startOfMonth()->subMonths($offset)), fn ($start) => $start->copy()->addMonth(), 'M Y'],
            default => [collect(range(5, 0))->map(fn ($offset) => Carbon::now('Asia/Kathmandu')->startOfMonth()->subMonths($offset)), fn ($start) => $start->copy()->addMonth(), 'M Y'],
        };
        $signupLabels = $bucketStarts->map(fn ($start) => $start->format($labelFormat));
        $signupCounts = $this->safe(fn () => $bucketStarts->map(fn ($start) => $userBase()->where('created_at', '>=', $start->copy()->utc())->where('created_at', '<', $bucketEnd($start)->utc())->count()), $bucketStarts->map(fn () => null));
        // Dashboard lists are visitor-copy only for a demo admin:
        // audit activity by its own accounts, failed chats from its
        // own accounts, and no real content-review/extraction queue.
        $recentActivity = $this->safe(fn () => ($demoAdmin ? AuditLog::whereIn('actor_id', DemoPrivacy::visitorUserIds()) : AuditLog::query())->with('actor')->latest()->take(8)->get(), collect());
        $mostMissed = $this->safe(fn () => $this->mostMissedQuestions($cached['misses'], $cached['seen'] ?? []), collect());
        $reviewWorkload = $demoAdmin
            ? (object) ['pending' => 0, 'answers' => 0, 'diagrams' => 0, 'ocr' => 0]
            : $this->safe(fn () => PdfQuestionImport::where('status', 'Pending')->selectRaw('COUNT(*) AS pending, COALESCE(SUM(CASE WHEN needs_answer THEN 1 ELSE 0 END),0) AS answers, COALESCE(SUM(CASE WHEN needs_diagram THEN 1 ELSE 0 END),0) AS diagrams, COALESCE(SUM(CASE WHEN is_ocr THEN 1 ELSE 0 END),0) AS ocr')->first(), (object) ['pending' => null, 'answers' => null, 'diagrams' => null, 'ocr' => null]);
        $reviewBanks = $demoAdmin ? collect() : $this->safe(fn () => PdfQuestionImport::where('status', 'Pending')->select('learning_content_import_id')->selectRaw('COUNT(*) AS pending')->groupBy('learning_content_import_id')->orderByDesc('pending')->limit(6)->with('resource:id,title')->get(), collect());
        $extractionIssues = $demoAdmin ? collect() : $this->safe(fn () => PdfExtractionRun::whereIn('status', ['Queued', 'Running', 'Failed'])->with('resource:id,title')->latest('id')->limit(5)->get(), collect());
        $chatFailures = $this->safe(fn () => PremiumChatTurn::where('status', 'Failed')->when($demoAdmin, fn ($q) => $q->whereIn('user_id', DemoPrivacy::visitorUserIds()))->with('user:id,name,email')->latest('id')->limit(10)->get(), collect());
        if (DemoPrivacy::isDemoAdmin()) {
            foreach ($recentActivity as $entry) {
                DemoPrivacy::maskUser($entry->actor);
                $entry->subject_label = DemoPrivacy::maskSubjectLabel($entry->subject_type, $entry->subject_id, $entry->subject_label);
            }
            foreach ($chatFailures as $turn) {
                DemoPrivacy::maskUser($turn->user);
                // The learner's own words are private; the failure
                // reason (scrubbed) is the operational signal.
                $turn->message = 'Message hidden in demo view.';
                $turn->error = DemoPrivacy::scrubText($turn->error);
            }
        }

        $revenue = $this->safe(fn () => $this->revenue($demoAdmin), ['total_paisa' => null, 'premium_manual_paisa' => null, 'premium_esewa_paisa' => null, 'premium_khalti_paisa' => null, 'bookings_paisa' => null, 'session_bookings_paisa' => null, 'private_sessions_paisa' => null, 'class_packages_paisa' => null, 'commission_paisa' => null, 'school_payout_paisa' => null, 'enrollment_fees_paisa' => null, 'simulated_paisa' => null]);

        $licenceBreakdown = $cached['licence_breakdown'] ?? [];
        return compact('users', 'questions', 'operations', 'performance', 'licenceBreakdown', 'signupLabels', 'signupCounts', 'recentActivity', 'mostMissed', 'reviewWorkload', 'reviewBanks', 'extractionIssues', 'chatFailures', 'revenue') + ['demoAdminScope' => $demoAdmin];
    }

    /**
     * Real revenue only: completed (Paid) live payments from real
     * accounts. Demo and test accounts (User::notDemoOrTestAccount)
     * never count in any revenue row — premium, bookings, private
     * sessions, commission, payout or enrollment — and neither do
     * simulated/practice payments (live = false); the simulated
     * total is reported separately, labelled simulated. Booking
     * gross is split into platform commission (revenue) and school
     * payout (not revenue); total is Premium + commission +
     * enrollment fees. Refunded payments have status Refunded, so
     * the Paid filter already excludes them.
     */
    private function revenue(bool $demoAdmin = false): array
    {
        // Demo admin: only payments by the visitor's own demo
        // accounts count; real revenue is never aggregated for them.
        // Their practice payments land in the simulated row below.
        // Base closures keep the old notDemo rule for the separate
        // simulated row; revenue rows use the stricter closures that
        // also exclude test accounts.
        $premium = fn () => PremiumPayment::where('status', 'Paid')->countsTowardRevenue()
            ->when($demoAdmin, fn ($q) => $q->whereIn('user_id', DemoPrivacy::visitorUserIds()), fn ($q) => $q->whereHas('user', fn ($u) => $u->notDemo()));
        $bookings = fn () => SchoolLessonPayment::where('status', 'Paid')->countsTowardRevenue()
            ->when($demoAdmin, fn ($q) => $q->whereHas('booking', fn ($b) => $b->whereIn('learner_id', DemoPrivacy::visitorUserIds())), fn ($q) => $q->whereHas('booking.learner', fn ($u) => $u->notDemo()));
        $premiumReal = fn () => PremiumPayment::where('status', 'Paid')->countsTowardRevenue()
            ->when($demoAdmin, fn ($q) => $q->whereIn('user_id', DemoPrivacy::visitorUserIds()), fn ($q) => $q->whereHas('user', fn ($u) => $u->notDemoOrTestAccount()));
        $bookingsReal = fn () => SchoolLessonPayment::where('status', 'Paid')->countsTowardRevenue()
            ->when($demoAdmin, fn ($q) => $q->whereHas('booking', fn ($b) => $b->whereIn('learner_id', DemoPrivacy::visitorUserIds())), fn ($q) => $q->whereHas('booking.learner', fn ($u) => $u->notDemoOrTestAccount()));
        $byGateway = fn (string $gateway) => (int) $premiumReal()->where('live', true)->where('gateway', $gateway)->sum('amount_paisa');
        $manual = $byGateway('manual');
        $esewa = $byGateway('esewa');
        $khalti = $byGateway('khalti');
        $liveBookings = fn () => $bookingsReal()->where('live', true)
            ->whereHas('booking', fn ($q) => $q->where('booking_mode', 'live'));
        // An accepted private-session request creates its own lesson +
        // booking (PrivateLessonRequest.driving_lesson_id), so that link
        // separates private sessions from regular school session bookings.
        $privateLessonIds = fn () => PrivateLessonRequest::whereNotNull('driving_lesson_id')->select('driving_lesson_id');
        $privateTotal = (int) $liveBookings()
            ->whereHas('booking', fn ($q) => $q->whereIn('driving_lesson_id', $privateLessonIds()))->sum('amount_paisa');
        $sessionTotal = (int) $liveBookings()
            ->whereHas('booking', fn ($q) => $q->whereNotIn('driving_lesson_id', $privateLessonIds()))->sum('amount_paisa');
        $bookingTotal = $sessionTotal + $privateTotal;
        // Gross booking money is mostly the school's: platform revenue
        // is only the commission slice, the rest is school payout.
        $commission = (int) $liveBookings()->sum(\Illuminate\Support\Facades\DB::raw('COALESCE(commission_paisa, amount_paisa - COALESCE(school_payout_paisa, amount_paisa))'));
        $payout = (int) $liveBookings()->sum(\Illuminate\Support\Facades\DB::raw('COALESCE(school_payout_paisa, amount_paisa - COALESCE(commission_paisa, 0))'));
        // Enrollment fees recorded as owed by live schools for real
        // learners (ledger entries arise when a fee is charged).
        $enrollment = ! $demoAdmin && \Illuminate\Support\Facades\Schema::hasTable('school_enrollment_fee_ledger')
            ? (int) \Illuminate\Support\Facades\DB::table('school_enrollment_fee_ledger as ledger')
                ->join('driving_schools', 'driving_schools.id', '=', 'ledger.driving_school_id')
                ->whereIn('ledger.user_id', User::notDemoOrTestAccount()->select('users.id'))
                ->where('driving_schools.booking_mode', 'live')
                ->sum('ledger.amount_paisa')
            : 0;
        // Class packages have no checkout yet: a paid live package is
        // refused at booking (SchoolMapController::bookPackage), so real
        // package revenue is Rs 0 until package payment exists. Practice
        // package value is simulated, counted below.
        $packageTotal = 0;
        $simulated = (int) $premium()->where('live', false)->sum('amount_paisa')
            + (int) $bookings()->where(fn ($q) => $q->where('live', false)
                ->orWhereHas('booking', fn ($b) => $b->where('booking_mode', '!=', 'live')))->sum('amount_paisa')
            + (int) ClassPackage::where('booking_mode', '!=', 'live')
                ->when($demoAdmin, fn ($q) => $q->whereIn('user_id', DemoPrivacy::visitorUserIds()), fn ($q) => $q->whereHas('user', fn ($u) => $u->notDemo()))->sum('price_paisa');

        return [
            'total_paisa' => $manual + $esewa + $khalti + $commission + $enrollment + $packageTotal,
            'premium_manual_paisa' => $manual,
            'premium_esewa_paisa' => $esewa,
            'premium_khalti_paisa' => $khalti,
            'bookings_paisa' => $bookingTotal,
            'session_bookings_paisa' => $sessionTotal,
            'private_sessions_paisa' => $privateTotal,
            'class_packages_paisa' => $packageTotal,
            'commission_paisa' => $commission,
            'school_payout_paisa' => $payout,
            'enrollment_fees_paisa' => $enrollment,
            'simulated_paisa' => $simulated,
        ];
    }

    /**
     * The import-alert counts used to live as inline queries in the
     * blade, so one failing query (e.g. a missing column) 500'd the
     * whole dashboard. Each count is guarded on its own, so a failure
     * degrades just that count to null (rendered as "unavailable").
     */
    private function importAlerts(): array
    {
        return [
            'failed_sources' => $this->safe(fn () => DB::table('content_source_runs')->whereIn('id', DB::table('content_source_runs')->selectRaw('MAX(id)')->groupBy('source'))->where('status', 'Failed')->count()),
            'needs_review' => $this->safe(fn () => LearningContentImport::where('source_check_status', 'Needs review')->count()),
            // All-time failed content screenings; distinct from today's
            // failed provider calls on the AI Usage page.
            'failed_ai' => $this->safe(fn () => LearningContentImport::where('ai_status', 'Failed')->count() + GovernmentNoticeImport::where('ai_status', 'Failed')->count()),
            'failed_ai_today' => $this->safe(fn () => AiUsageLog::whereDate('day', now('Asia/Kathmandu')->toDateString())->where('status', 'failed')->count()),
            'expiring' => $this->safe(fn () => Notice::visibleToLearners()->whereBetween('expires_at', [now(), now()->addDays(7)])->count()),
            'declined_rates' => $this->safe(fn () => DrivingSchool::publicListing()->whereNotNull('rates_declined_at')->count()),
            'link_check' => $this->safe(function () {
                $decoded = json_decode((string) AppSetting::read('link_check_report'), true);

                return is_array($decoded) ? $decoded : null;
            }),
        ];
    }

    /** Run a dashboard query, reporting the failure and returning the fallback when it throws. */
    private function safe(callable $callback, mixed $fallback = null): mixed
    {
        try {
            return $callback();
        } catch (\Throwable $e) {
            report($e);

            return $fallback;
        }
    }

    private function mostMissedQuestions(array $misses, array $seen = [])
    {
        arsort($misses);
        $top = array_slice($misses, 0, 5, true);
        $questions = Question::whereIn('id', array_keys($top))->get()->keyBy('id');

        // 'seen' is the denominator: attempts in range where the
        // question was answered, so misses read as "3 of 10".
        return collect($top)->map(fn ($count, $id) => [
            'question' => $questions->get($id),
            'misses' => $count,
            'seen' => $seen[$id] ?? $count,
        ])->filter(fn ($item) => $item['question'] !== null)->values();
    }

    private function decode(?string $value): array
    {
        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? array_values($decoded) : [];
    }
}
