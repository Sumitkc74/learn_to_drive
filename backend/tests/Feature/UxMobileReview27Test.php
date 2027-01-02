<?php

namespace Tests\Feature;

use App\Models\LearnerPracticeAttempt;
use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Jan 1 2027 review, Track C (UX/mobile): single primary next step,
 * exam-vs-driving copy, admin action-first dashboard, review-queue
 * keyboard flow, Nepali/360px CSS, privacy-safe funnel counts.
 */
class UxMobileReview27Test extends TestCase
{
    use RefreshDatabase;

    public function test_account_has_one_primary_next_step_and_consolidated_review_links(): void
    {
        Question::create(['question' => 'Q', 'option1' => 'A', 'option2' => 'B', 'option3' => 'C', 'option4' => 'D', 'correctOption' => 'A', 'category' => 'General', 'difficulty' => 'Medium', 'status' => 'Published']);
        $learner = User::factory()->create(['name' => 'Asha Sharma', 'email' => 'asha.sharma@gmail.com', 'is_active' => true, 'email_verified_at' => now()]);

        $response = $this->actingAs($learner)->get(route('learn.account'))->assertOk();
        // Recommended next step is the only primary (filled) button in
        // the next-step/review cards; review entry is secondary.
        $response->assertSee('Recommended next step')
            ->assertSee('button secondary" href="'.route('learn.review').'"', false)
            ->assertSee(route('learn.review'), false)
            ->assertSee(route('learn.revision'), false)
            ->assertSee('Review my mistakes')
            // First-time learner (no completed sessions) sees the
            // exam-practice vs driving-instruction distinction.
            ->assertSee('Practice here prepares you for the written licence exam. Driving lessons at a school teach you to drive the vehicle.');
    }

    public function test_home_distinguishes_exam_practice_from_driving_lessons(): void
    {
        $this->get(route('learn.home'))->assertOk()
            ->assertSee('Practice here prepares you for the written licence exam. Driving lessons at a school teach you to drive the vehicle.');
    }

    public function test_learner_css_covers_nepali_and_360px_congestion(): void
    {
        $css = file_get_contents(public_path('css/learner.css'));
        $this->assertStringContainsString('.section-links{display:flex;flex-wrap:wrap', $css);
        $this->assertStringContainsString('.next-step{border-left:6px solid var(--accent)}', $css);
        $this->assertStringContainsString('html[lang="ne"] .button', $css);
        $this->assertStringContainsString('@media(max-width:400px)', $css);
        $this->assertMatchesRegularExpression('/@media\(max-width:400px\)\{[^}]*\.card\{padding:20px\}/s', $css);
        $this->assertMatchesRegularExpression('/@media\(max-width:400px\)\{.*\.stats\{flex-wrap:wrap/s', $css);
    }

    public function test_admin_dashboard_collapses_reference_panels_but_keeps_queues_open(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $html = $this->actingAs($admin)->get(route('adminDashboard'))->assertOk()->getContent();
        $attention = strpos($html, 'Needs attention');
        $details = strpos($html, '<summary><h2 id="overview"');
        $overview = strpos($html, '>At a glance</h2>');
        $this->assertNotFalse($attention);
        $this->assertNotFalse($details);
        // Action queues render before the first collapsed panel.
        $this->assertLessThan($details, $attention);
        $this->assertLessThan($overview, $details);
        $this->assertStringContainsString('Money', $html);
    }

    public function test_review_operations_offer_select_all_count_and_keyboard_flow(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $this->actingAs($admin)->get(route('reviewOperations'))->assertOk()
            ->assertSee('id="select-all-items"', false)
            ->assertSee('id="selected-count"', false)
            ->assertSee('press j or k to move between items, x to select', false)
            // Bulk publishing stays an individual review action.
            ->assertSee('Publishing remains an individual review action.');
    }

    public function test_funnel_counts_mock_and_bookings_excluding_demo(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $real = User::factory()->create(['name' => 'Asha Sharma', 'email' => 'asha.sharma@gmail.com']);
        $demo = User::factory()->create(['name' => 'Chitra Rai', 'email' => 'chitra.rai@gmail.com', 'is_demo' => true]);
        foreach ([[$real, now()], [$real, null], [$demo, now()]] as [$user, $completedAt]) {
            LearnerPracticeAttempt::create([
                'user_id' => $user->id, 'mode' => 'mock', 'questions' => [],
                'answers' => [], 'score' => $completedAt ? 20 : null,
                'completed_at' => $completedAt, 'expires_at' => now()->addHour(),
            ]);
        }

        $this->actingAs($admin)->get(route('adminAnalytics'))->assertOk()
            ->assertSee('Mock exams completed')
            ->assertSee('Lesson bookings made')
            ->assertViewHas('performance', fn ($p) => $p['mock_started'] === 2
                && $p['mock_completed'] === 1
                && $p['lesson_bookings'] === 0);
    }
}
