<?php

namespace Tests\Feature;

use App\Models\Question;
use App\Models\User;
use App\Models\UserHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminDashboardAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_shows_key_stats_and_management_sections(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $learner = User::factory()->create(['name' => 'Asha Sharma', 'email' => 'asha.sharma@gmail.com', 'role' => 'PremiumUser', 'email_verified_at' => now(), 'phone_verified_at' => now()]);
        $question = Question::create(['question' => 'Frequently missed', 'option1' => 'A', 'option2' => 'B', 'option3' => 'C', 'option4' => 'D', 'correctOption' => 'A', 'category' => 'General', 'difficulty' => 'Medium', 'status' => 'Published']);
        UserHistory::create(['user_id' => $learner->id, 'attempted_questions' => json_encode([$question->id]), 'optionA' => '[]', 'optionB' => '[]', 'optionC' => '[]', 'optionD' => '[]', 'correct_options' => json_encode(['A']), 'selected_options' => json_encode(['B'])]);
        $this->actingAs($admin)->get(route('adminDashboard'))
            ->assertOk()
            ->assertSee('Total users')
            ->assertSee('Premium users')
            ->assertSee('Start here')
            ->assertSee('Respond to users')
            ->assertDontSee('Quick Actions')
            ->assertDontSee('Admin Tools')
            ->assertDontSee('Learning Health')
            ->assertSeeInOrder(['Needs attention', 'Start here', 'Content Review Workload', 'Content Readiness', 'Total users', 'Recent Admin Activity', 'Revenue breakdown'])
            ->assertViewHas('users', fn ($users) => $users['premium'] === 1 && $users['verified'] === 1)
            ->assertViewHas('performance', fn ($performance) => $performance['attempts'] === 1 && $performance['average'] === 0);
    }

    public function test_analytics_has_its_own_page_and_sidebar_exposes_management_pages(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);

        $this->actingAs($admin)->get(route('adminAnalytics'))
            ->assertOk()
            ->assertSee('Reports &amp; Insights', false)
            ->assertDontSee('Total users')
            ->assertSee('Learning Health')
            ->assertDontSee('Recent Admin Activity')
            ->assertDontSee('Content Review Workload')
            ->assertDontSee('managementNavToggle')
            ->assertSee('Users')
            ->assertSee('Questions')
            ->assertSee('Vision Tests')
            ->assertSee('Notices')
            ->assertSee('Government Notices');
    }

    public function test_signup_chart_initializes_after_its_library_without_demo_widgets(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        // A real signup, so the chart renders (admin/test/demo signups
        // are excluded and an all-zero range shows words, not a chart).
        User::factory()->create(['name' => 'Asha Sharma', 'email' => 'asha.sharma@gmail.com']);
        $this->actingAs($admin)->get(route('adminAnalytics'))->assertOk()
            ->assertSeeInOrder(['plugins/chart.js/Chart.min.js', 'new Chart('], false)
            ->assertDontSee('dist/js/pages/dashboard.js', false);
    }

    public function test_legacy_home_route_redirects_admin_to_the_data_backed_dashboard(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);

        $this->actingAs($admin)->get('/home')
            ->assertRedirect(route('adminDashboard'));

        $this->followingRedirects()->actingAs($admin)->get('/home')
            ->assertOk()
            ->assertSee('Start here');
    }

    public function test_frequently_missed_reads_practice_snapshot_ids_not_history_text(): void
    {
        // Regression: PracticeAttemptGrader stores question text in
        // UserHistory.attempted_questions, so an ID-only scan of
        // history found no misses. The snapshot carries the IDs.
        $admin = User::factory()->create(['role' => 'Admin']);
        $learner = User::factory()->create(['name' => 'Asha Sharma', 'email' => 'asha.sharma@gmail.com']);
        $question = Question::create(['question' => 'Snapshot missed question', 'option1' => 'A', 'option2' => 'B', 'option3' => 'C', 'option4' => 'D', 'correctOption' => 'A', 'category' => 'General', 'difficulty' => 'Medium', 'status' => 'Published', 'licence_category' => 'B']);
        \App\Models\LearnerPracticeAttempt::create([
            'user_id' => $learner->id,
            'questions' => [['id' => $question->id, 'text' => $question->question, 'options' => ['A' => 'A', 'B' => 'B', 'C' => 'C', 'D' => 'D'], 'correct' => 'A', 'licence_category' => 'B']],
            'answers' => [$question->id => 'B'],
            'score' => 0,
            'completed_at' => now(),
            'expires_at' => now()->addHour(),
        ]);
        // The duplicate text history row the grader also writes must
        // not double-count the attempt.
        UserHistory::create(['user_id' => $learner->id, 'attempted_questions' => json_encode([$question->question]), 'optionA' => '[]', 'optionB' => '[]', 'optionC' => '[]', 'optionD' => '[]', 'correct_options' => json_encode(['A']), 'selected_options' => json_encode(['B'])]);

        $this->actingAs($admin)->get(route('adminAnalytics'))
            ->assertOk()
            ->assertSee('Snapshot missed question')
            ->assertSee('1 of 1')
            ->assertSee('Answers by licence category')
            ->assertViewHas('performance', fn ($p) => $p['attempts'] === 1 && $p['passed'] === 0 && $p['started'] === 1 && $p['completion_rate'] === 100)
            ->assertViewHas('licenceBreakdown', fn ($rows) => $rows === [['licence_category' => 'B', 'answered' => 1, 'misses' => 1, 'miss_rate' => 100]]);
    }

    public function test_analytics_excludes_test_accounts_and_distinguishes_publication_from_verification(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $real = User::factory()->create(['name' => 'Asha Sharma', 'email' => 'asha.sharma@gmail.com']);
        $test = User::factory()->create(['name' => 'Bikash Thapa', 'email' => 'test.bikash@gmail.com']);
        $demo = User::factory()->create(['name' => 'Chitra Rai', 'email' => 'chitra.rai@gmail.com', 'is_demo' => true]);
        $publishedVerified = Question::create(['question' => 'Published verified', 'option1' => 'A', 'option2' => 'B', 'option3' => 'C', 'option4' => 'D', 'correctOption' => 'A', 'category' => 'General', 'difficulty' => 'Medium', 'status' => 'Published']);
        $publishedVerified->forceFill(['answer_verified_at' => now()])->saveQuietly();
        Question::create(['question' => 'Published unverified', 'option1' => 'A', 'option2' => 'B', 'option3' => 'C', 'option4' => 'D', 'correctOption' => 'A', 'category' => 'General', 'difficulty' => 'Medium', 'status' => 'Published']);
        foreach ([$real, $test, $demo] as $user) {
            UserHistory::create(['user_id' => $user->id, 'attempted_questions' => json_encode([$publishedVerified->id]), 'optionA' => '[]', 'optionB' => '[]', 'optionC' => '[]', 'optionD' => '[]', 'correct_options' => json_encode(['A']), 'selected_options' => json_encode(['B'])]);
        }

        $this->actingAs($admin)->get(route('adminAnalytics'))
            ->assertOk()
            ->assertSee('Answer-verified coverage')
            ->assertSee('1 published questions are verified and 1 published questions are not yet verified')
            ->assertViewHas('performance', fn ($p) => $p['attempts'] === 1 && $p['active_learners'] === 1)
            ->assertViewHas('users', fn ($u) => $u['total'] === 1)
            ->assertViewHas('questions', fn ($q) => $q['published'] === 2 && $q['verified'] === 1 && $q['published_verified'] === 1 && $q['published_unverified'] === 1)
            ->assertViewHas('signupCounts', fn ($counts) => $counts->sum() === 1);
    }
}
