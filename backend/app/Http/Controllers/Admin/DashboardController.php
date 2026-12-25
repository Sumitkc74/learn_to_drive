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
use App\Models\UserHistory;
use App\Services\AdminSystemHealth;
use App\Services\ContentReadiness;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index()
    {
        return view('admin.dashboard', $this->dashboardData() + [
            'contentReadiness' => $this->safe(fn () => app(ContentReadiness::class)->summary()),
            'systemHealth' => $this->safe(fn () => app(AdminSystemHealth::class)->snapshot()),
            'importAlerts' => $this->importAlerts(),
        ]);
    }

    public function analytics()
    {
        return view('admin.analytics', $this->dashboardData());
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
    private function dashboardData(): array
    {
        $users = $this->safe(fn () => ['total' => User::notDemo()->count(), 'premium' => User::notDemo()->withPremiumAccess()->count(), 'verified' => User::notDemo()->whereNotNull('email_verified_at')->whereNotNull('phone_verified_at')->count(), 'new_this_month' => User::notDemo()->where('created_at', '>=', now()->startOfMonth())->count(), 'demo' => User::where('is_demo', true)->count()], ['total' => null, 'premium' => null, 'verified' => null, 'new_this_month' => null, 'demo' => null]);
        $questions = $this->safe(fn () => ['total' => Question::count(), 'published' => Question::where('status', 'Published')->count(), 'draft' => Question::where('status', 'Draft')->count(), 'archived' => Question::where('status', 'Archived')->count()], ['total' => null, 'published' => null, 'draft' => null, 'archived' => null]);
        $operations = $this->safe(fn () => ['schools' => DrivingSchool::count(), 'schools_pending' => DrivingSchool::where('status', 'Pending')->count(), 'lesson_bookings' => LessonBooking::whereHas('learner', fn ($q) => $q->notDemo())->where('booking_mode', 'live')->count(), 'school_payments' => SchoolLessonPayment::where('live', true)->whereHas('booking', fn ($q) => $q->where('booking_mode', 'live')->whereHas('learner', fn ($u) => $u->notDemo()))->count(), 'school_paid_paisa' => SchoolLessonPayment::where('status', 'Paid')->where('live', true)->whereHas('booking', fn ($q) => $q->where('booking_mode', 'live')->whereHas('learner', fn ($u) => $u->notDemo()))->sum('amount_paisa'), 'premium_payments' => PremiumPayment::where('live', true)->whereHas('user', fn ($q) => $q->notDemo())->count()], ['schools' => null, 'schools_pending' => null, 'lesson_bookings' => null, 'school_payments' => null, 'school_paid_paisa' => null, 'premium_payments' => null]);
        $passingScore = AppSetting::read('exam_passing_score');
        // The attempt scan decodes every learner attempt in PHP, so cache
        // the aggregates for 5 minutes instead of recomputing them on
        // every dashboard and analytics load. Only the miss counts are
        // cached; the most-missed questions themselves are re-queried
        // fresh below, so an edited or deleted question never lingers.
        $cached = $this->safe(function () use ($passingScore) {
            return Cache::remember('admin_dashboard_performance_v2_not_demo', 300, function () use ($passingScore) {
                $attemptCount = 0;
                $scoreTotal = 0;
                $passed = 0;
                $learners = [];
                $misses = [];
                foreach (UserHistory::whereHas('user', fn ($q) => $q->notDemo())->select(['id', 'user_id', 'attempted_questions', 'correct_options', 'selected_options'])->cursor() as $attempt) {
                    $questionIds = $this->decode($attempt->attempted_questions);
                    $correct = $this->decode($attempt->correct_options);
                    $selected = $this->decode($attempt->selected_options);
                    $score = $attempt->score_percentage;
                    $attemptCount++;
                    $scoreTotal += $score;
                    $passed += (int) ($score >= $passingScore);
                    $learners[$attempt->user_id] = true;
                    foreach ($questionIds as $index => $id) {
                        if (isset($correct[$index],$selected[$index]) && $correct[$index] !== $selected[$index] && is_numeric($id)) {
                            $misses[(int) $id] = ($misses[(int) $id] ?? 0) + 1;
                        }
                    }
                }
                return [
                    'performance' => ['attempts' => $attemptCount, 'average' => $attemptCount ? (int) round($scoreTotal / $attemptCount) : 0, 'pass_rate' => $attemptCount ? (int) round($passed / $attemptCount * 100) : 0, 'active_learners' => count($learners)],
                    'misses' => $misses,
                ];
            });
        }, ['performance' => ['attempts' => null, 'average' => null, 'pass_rate' => null, 'active_learners' => null], 'misses' => []]);
        $performance = $cached['performance'];
        $months = collect(range(5, 0))->map(fn ($offset) => Carbon::now('Asia/Kathmandu')->startOfMonth()->subMonths($offset));
        $signupLabels = $months->map(fn ($month) => $month->format('M Y'));
        $signupCounts = $this->safe(fn () => $months->map(fn ($month) => User::notDemo()->where('created_at', '>=', $month->copy()->utc())->where('created_at', '<', $month->copy()->addMonth()->utc())->count()), collect([null, null, null, null, null, null]));
        $recentActivity = $this->safe(fn () => AuditLog::with('actor')->latest()->take(8)->get(), collect());
        $mostMissed = $this->safe(fn () => $this->mostMissedQuestions($cached['misses']), collect());
        $reviewWorkload = $this->safe(fn () => PdfQuestionImport::where('status', 'Pending')->selectRaw('COUNT(*) AS pending, COALESCE(SUM(CASE WHEN needs_answer THEN 1 ELSE 0 END),0) AS answers, COALESCE(SUM(CASE WHEN needs_diagram THEN 1 ELSE 0 END),0) AS diagrams, COALESCE(SUM(CASE WHEN is_ocr THEN 1 ELSE 0 END),0) AS ocr')->first(), (object) ['pending' => null, 'answers' => null, 'diagrams' => null, 'ocr' => null]);
        $reviewBanks = $this->safe(fn () => PdfQuestionImport::where('status', 'Pending')->select('learning_content_import_id')->selectRaw('COUNT(*) AS pending')->groupBy('learning_content_import_id')->orderByDesc('pending')->limit(6)->with('resource:id,title')->get(), collect());
        $extractionIssues = $this->safe(fn () => PdfExtractionRun::whereIn('status', ['Queued', 'Running', 'Failed'])->with('resource:id,title')->latest('id')->limit(5)->get(), collect());
        $chatFailures = $this->safe(fn () => PremiumChatTurn::where('status', 'Failed')->with('user:id,name,email')->latest('id')->limit(10)->get(), collect());

        $revenue = $this->safe(fn () => $this->revenue(), ['total_paisa' => null, 'premium_manual_paisa' => null, 'premium_esewa_paisa' => null, 'premium_khalti_paisa' => null, 'bookings_paisa' => null, 'session_bookings_paisa' => null, 'private_sessions_paisa' => null, 'class_packages_paisa' => null, 'commission_paisa' => null, 'school_payout_paisa' => null, 'enrollment_fees_paisa' => null, 'simulated_paisa' => null]);

        return compact('users', 'questions', 'operations', 'performance', 'signupLabels', 'signupCounts', 'recentActivity', 'mostMissed', 'reviewWorkload', 'reviewBanks', 'extractionIssues', 'chatFailures', 'revenue');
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
    private function revenue(): array
    {
        // Base closures keep the old notDemo rule for the separate
        // simulated row; revenue rows use the stricter closures that
        // also exclude test accounts.
        $premium = fn () => PremiumPayment::where('status', 'Paid')->countsTowardRevenue()->whereHas('user', fn ($q) => $q->notDemo());
        $bookings = fn () => SchoolLessonPayment::where('status', 'Paid')->countsTowardRevenue()
            ->whereHas('booking.learner', fn ($q) => $q->notDemo());
        $premiumReal = fn () => PremiumPayment::where('status', 'Paid')->countsTowardRevenue()->whereHas('user', fn ($q) => $q->notDemoOrTestAccount());
        $bookingsReal = fn () => SchoolLessonPayment::where('status', 'Paid')->countsTowardRevenue()
            ->whereHas('booking.learner', fn ($q) => $q->notDemoOrTestAccount());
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
        $enrollment = \Illuminate\Support\Facades\Schema::hasTable('school_enrollment_fee_ledger')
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
                ->whereHas('user', fn ($q) => $q->notDemo())->sum('price_paisa');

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
            'declined_rates' => $this->safe(fn () => DrivingSchool::whereNotNull('rates_declined_at')->count()),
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

    private function mostMissedQuestions(array $misses)
    {
        arsort($misses);
        $top = array_slice($misses, 0, 5, true);
        $questions = Question::whereIn('id', array_keys($top))->get()->keyBy('id');

        return collect($top)->map(fn ($count, $id) => ['question' => $questions->get($id), 'misses' => $count])->filter(fn ($item) => $item['question'] !== null)->values();
    }

    private function decode(?string $value): array
    {
        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? array_values($decoded) : [];
    }
}
