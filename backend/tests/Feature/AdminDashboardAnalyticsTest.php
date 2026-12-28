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
        $learner = User::factory()->create(['role' => 'PremiumUser', 'email_verified_at' => now(), 'phone_verified_at' => now()]);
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
}
