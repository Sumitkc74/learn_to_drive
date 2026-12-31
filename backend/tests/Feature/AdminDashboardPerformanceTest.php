<?php

namespace Tests\Feature;

use App\Models\Question;
use App\Models\User;
use App\Models\UserHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Query-count and asset-weight guards for the admin dashboard and the
 * shared admin layout (sidebar badges run on every admin page).
 *
 * Counts are total DB queries for the whole request (auth, layout and
 * panels included) with a small seeded dataset, so a reintroduced
 * per-bucket / per-count / per-row query trips the ceiling instead of
 * silently slowing every admin page again.
 */
class AdminDashboardPerformanceTest extends TestCase
{
    use RefreshDatabase;

    /** Run $callback and return [result, total query count, queries]. */
    private function countQueries(callable $callback): array
    {
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $result = $callback();

        return [$result, count($queries), $queries];
    }

    private function seedDashboardData(): User
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $learner = User::factory()->create([
            'name' => 'Asha Sharma', 'email' => 'asha.sharma@gmail.com',
            'role' => 'PremiumUser', 'email_verified_at' => now(), 'phone_verified_at' => now(),
        ]);
        User::factory()->create(['name' => 'Bikash Thapa', 'email' => 'bikash.thapa@gmail.com']);
        $question = Question::create(['question' => 'Frequently missed', 'option1' => 'A', 'option2' => 'B', 'option3' => 'C', 'option4' => 'D', 'correctOption' => 'A', 'category' => 'General', 'difficulty' => 'Medium', 'status' => 'Published']);
        Question::create(['question' => 'Draft question', 'option1' => 'A', 'option2' => 'B', 'option3' => 'C', 'option4' => 'D', 'correctOption' => 'A', 'category' => 'General', 'difficulty' => 'Medium', 'status' => 'Draft']);
        // Several legacy (numeric-ID) history rows: the licence-category
        // lookup for these must be one query total, not one per row.
        for ($i = 0; $i < 8; $i++) {
            UserHistory::create(['user_id' => $learner->id, 'attempted_questions' => json_encode([$question->id]), 'optionA' => '[]', 'optionB' => '[]', 'optionC' => '[]', 'optionD' => '[]', 'correct_options' => json_encode(['A']), 'selected_options' => json_encode(['B'])]);
        }

        return $admin;
    }

    public function test_dashboard_query_count_stays_bounded_cold_and_warm(): void
    {
        $admin = $this->seedDashboardData();
        Cache::flush();

        [$cold, $coldCount] = $this->countQueries(fn () => $this->actingAs($admin)->get(route('adminDashboard')));
        $cold->assertOk()
            ->assertViewHas('users', fn ($users) => $users['total'] === 2 && $users['premium'] === 1 && $users['verified'] === 1)
            ->assertViewHas('questions', fn ($q) => $q['total'] === 2 && $q['published'] === 1 && $q['draft'] === 1)
            ->assertViewHas('signupCounts', fn ($counts) => collect($counts)->sum() === 2);

        // Warm: sidebar badges, content readiness and the performance
        // aggregates are short-cached, so a repeat load is cheaper.
        [$warm, $warmCount] = $this->countQueries(fn () => $this->actingAs($admin)->get(route('adminDashboard')));
        $warm->assertOk();

        $this->assertLessThanOrEqual(70, $coldCount, "Cold dashboard ran {$coldCount} queries");
        $this->assertLessThanOrEqual(42, $warmCount, "Warm dashboard ran {$warmCount} queries");
        $this->assertLessThan($coldCount, $warmCount, "Warm load ({$warmCount}) should beat cold load ({$coldCount})");
    }

    public function test_analytics_signup_buckets_do_not_query_per_bucket(): void
    {
        $admin = $this->seedDashboardData();
        Cache::flush();

        // 30 daily buckets used to be 30 separate COUNT queries.
        [$response, $count, $queries] = $this->countQueries(
            fn () => $this->actingAs($admin)->get(route('adminAnalytics', ['range' => 30]))
        );
        $response->assertOk()
            ->assertViewHas('signupCounts', fn ($counts) => count($counts) === 30 && collect($counts)->sum() === 2);

        $signupQueries = collect($queries)->filter(
            fn ($sql) => str_contains($sql, 'AS bucket_0')
        )->count();
        $this->assertSame(1, $signupQueries, "Signup buckets should be one aggregate query, ran {$signupQueries}");
        $this->assertLessThanOrEqual(45, $count, "Analytics ran {$count} queries");
    }

    public function test_sidebar_badges_are_cached_across_admin_pages(): void
    {
        $admin = $this->seedDashboardData();
        Cache::flush();

        // First render computes the seven badge counts; the second
        // render (any other admin page) must not re-run them.
        [, $firstCount, $firstQueries] = $this->countQueries(fn () => view('admin.layout.sidebar')->render());
        [, $secondCount, $secondQueries] = $this->countQueries(fn () => view('admin.layout.sidebar')->render());

        $badgeTables = ['pdf_question_imports', 'learning_content_imports', 'government_notice_imports', 'support_tickets', 'driving_schools', 'premium_payments'];
        foreach ($badgeTables as $table) {
            $first = collect($firstQueries)->filter(fn ($sql) => str_contains($sql, $table))->count();
            $second = collect($secondQueries)->filter(fn ($sql) => str_contains($sql, $table))->count();
            $this->assertSame(1, $first, "First sidebar render should count {$table} once");
            $this->assertSame(0, $second, "Second sidebar render should reuse cached {$table} badge");
        }
        $this->assertLessThan($firstCount, $secondCount);
        $this->assertNotNull($admin);
    }

    public function test_admin_layout_does_not_load_unused_plugins(): void
    {
        $admin = $this->seedDashboardData();

        $dashboard = $this->actingAs($admin)->get(route('adminDashboard'))->assertOk();
        foreach ([
            'plugins/summernote/', 'plugins/daterangepicker/', 'plugins/tempusdominus-bootstrap-4/',
            'plugins/jqvmap/', 'plugins/sparklines/', 'plugins/jquery-knob/',
            'plugins/overlayScrollbars/', 'plugins/icheck-bootstrap/', 'plugins/jquery-ui/',
            'plugins/moment/', 'dist/js/adminlte.js',
            // Chart.js is only needed by the analytics signups chart.
            'plugins/chart.js/Chart.min.js',
            // Vite bundle = second Bootstrap (v5) + axios; admin
            // runs on Bootstrap 4 (AdminLTE) only.
            'build/assets/',
        ] as $unused) {
            $dashboard->assertDontSee($unused, false);
        }
        // Trimmed AdminLTE CSS, never the full 1.4 MB build.
        $dashboard->assertSee('dist/css/adminlte.trim.min.css', false)
            ->assertDontSee('dist/css/adminlte.min.css', false);
        $this->assertLessThan(
            500_000,
            filesize(public_path('dist/css/adminlte.trim.min.css')),
            'Trimmed AdminLTE CSS grew back; re-run scripts/trim-adminlte-css.py'
        );
        // Still-loaded shared pieces the layout actually uses.
        $dashboard->assertSee('plugins/jquery/jquery.min.js', false)
            ->assertSee('plugins/bootstrap/js/bootstrap.bundle.min.js', false)
            ->assertSee('plugins/toastr/toastr.min.js', false)
            ->assertSee('plugins/sweetalert2/sweetalert2.min.js', false);

        $this->actingAs($admin)->get(route('adminAnalytics'))->assertOk()
            ->assertSeeInOrder(['plugins/chart.js/Chart.min.js', 'new Chart('], false);
    }
}
