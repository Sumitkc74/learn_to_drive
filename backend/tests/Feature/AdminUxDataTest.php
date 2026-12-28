<?php

namespace Tests\Feature;

use App\Models\DrivingSchool;
use App\Models\Question;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\UserHistory;
use App\Services\ContentReadiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Admin UX/data batch: dashboard hierarchy (urgent first, revenue
 * last), sidebar groups/badges/active state, analytics date range
 * with denominators, readiness Draft/Published split, and duplicate
 * or invalid option detection.
 */
class AdminUxDataTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::where('is_seed_admin', true)->firstOrFail();
        $this->actingAs($admin);

        return $admin;
    }

    private function question(array $attributes = []): Question
    {
        return Question::create($attributes + [
            'question' => 'What should a driver do at a red light?',
            'option1' => 'Stop', 'option2' => 'Wait', 'option3' => 'Turn', 'option4' => 'Proceed',
            'correctOption' => 'A', 'category' => 'General', 'difficulty' => 'Easy',
            'status' => 'Draft', 'explanation' => 'Stop at red.',
        ]);
    }

    public function test_dashboard_puts_urgent_work_before_totals_and_revenue_last(): void
    {
        $this->admin();
        $html = $this->get(route('adminDashboard'))->assertOk()->getContent();

        $positions = [];
        foreach (['Needs attention', 'Import alerts', 'Start here', 'Content Review Workload', 'ltd-panel__title">Content Readiness', 'ltd-stat-card__label">Total users', 'Recent Admin Activity', 'Revenue breakdown'] as $label) {
            $positions[$label] = strpos($html, $label);
            $this->assertNotFalse($positions[$label], $label);
        }
        $ordered = array_values($positions);
        $sorted = $ordered;
        sort($sorted);
        $this->assertSame($sorted, $ordered);
    }

    public function test_sidebar_has_logical_collapsible_groups_badges_and_active_state(): void
    {
        $this->admin();
        SupportTicket::create(['subject' => 'Help', 'type' => 'Other', 'status' => 'New', 'message' => 'Please help']);
        DrivingSchool::create(['name' => 'Pending School', 'status' => 'Pending']);

        $response = $this->get(route('adminAnalytics'))->assertOk();
        foreach (['overview', 'review', 'content', 'people', 'payments', 'system', 'account'] as $group) {
            $response->assertSee('data-nav-toggle="'.$group.'"', false);
        }
        $response->assertSee('Review Queue')->assertSee('People &amp; Schools', false)
            ->assertSee('ltd-nav__badge', false)
            // Analytics is the current page: active class + aria-current,
            // and its group renders open.
            ->assertSee('ltd-nav__item is-active', false)
            ->assertSee('aria-current="page"', false);

        // Pages that previously had no active styling now get it.
        $this->get(route('reviewOperations'))->assertOk()
            ->assertSee('href="'.route('reviewOperations').'" class="ltd-nav__item is-active"', false);
        $this->get(route('backups'))->assertOk()
            ->assertSee('href="'.route('backups').'" class="ltd-nav__item is-active"', false);
    }

    public function test_analytics_date_range_filters_attempts_and_shows_denominators(): void
    {
        $admin = $this->admin();
        $learner = User::factory()->create(['name' => 'Asha Sharma', 'email' => 'asha.sharma@gmail.com', 'role' => 'User']);
        $question = $this->question(['status' => 'Published']);
        $attempt = fn (bool $correct) => [
            'user_id' => $learner->id,
            'attempted_questions' => json_encode([$question->id]),
            'optionA' => '[]', 'optionB' => '[]', 'optionC' => '[]', 'optionD' => '[]',
            'correct_options' => json_encode(['A']),
            'selected_options' => json_encode([$correct ? 'A' : 'B']),
        ];
        UserHistory::create($attempt(true));
        $old = UserHistory::create($attempt(false));
        $old->forceFill(['created_at' => now()->subDays(40)])->saveQuietly();

        $this->get(route('adminAnalytics', ['range' => 30]))->assertOk()
            ->assertViewHas('performance', fn ($p) => $p['attempts'] === 1 && $p['passed'] === 1 && $p['pass_rate'] === 100)
            ->assertSee('1 of 1 attempts')
            ->assertSee('How these numbers are counted')
            ->assertSee('Last 30 Days');

        $this->get(route('adminAnalytics', ['range' => 90]))->assertOk()
            ->assertViewHas('performance', fn ($p) => $p['attempts'] === 2 && $p['passed'] === 1 && $p['pass_rate'] === 50)
            ->assertSee('1 of 2 attempts')
            // Missed question denominator: 1 miss of 2 answered.
            ->assertSee('1 of 2');

        $this->get(route('adminAnalytics', ['range' => 7]))->assertSessionHasErrors('range');
    }

    public function test_analytics_range_start_is_nepal_midnight_not_utc_midnight(): void
    {
        $this->admin();
        $learner = User::factory()->create(['name' => 'Asha Sharma', 'email' => 'asha.sharma@gmail.com', 'role' => 'User']);
        $question = $this->question(['status' => 'Published']);
        $attempt = fn () => [
            'user_id' => $learner->id,
            'attempted_questions' => json_encode([$question->id]),
            'optionA' => '[]', 'optionB' => '[]', 'optionC' => '[]', 'optionD' => '[]',
            'correct_options' => json_encode(['A']),
            'selected_options' => json_encode(['A']),
        ];
        // 2026-12-27 20:00 UTC is already 2026-12-28 in Nepal, so the
        // 30-day range starts 2026-11-29 00:00 Nepal = 2026-11-28
        // 18:15 UTC. An attempt that morning (UTC) is before the
        // labelled range and must not count; one that evening must.
        $before = UserHistory::create($attempt());
        $before->forceFill(['created_at' => '2026-11-28 12:00:00'])->saveQuietly();
        $inside = UserHistory::create($attempt());
        $inside->forceFill(['created_at' => '2026-11-28 20:00:00'])->saveQuietly();

        $this->travelTo(new \DateTimeImmutable('2026-12-27 20:00:00', new \DateTimeZone('UTC')));
        $this->get(route('adminAnalytics', ['range' => 30]))->assertOk()
            ->assertViewHas('rangeStart', fn ($start) => $start->format('Y-m-d') === '2026-11-29')
            ->assertViewHas('performance', fn ($p) => $p['attempts'] === 1);
    }

    public function test_analytics_empty_range_says_no_data_instead_of_zero_percent(): void
    {
        $this->admin();
        $this->get(route('adminAnalytics', ['range' => 30]))->assertOk()
            ->assertSee('No learner attempts in this date range yet')
            ->assertDontSee('Pass rate</span><strong>0%', false);
    }

    public function test_duplicate_and_invalid_options_are_detected_and_split_by_status(): void
    {
        $this->admin();
        $readiness = app(ContentReadiness::class);

        // Same option repeated with different case/punctuation/marker.
        $duplicate = $this->question(['status' => 'Published', 'option2' => '(B) stop.']);
        // Extraction bleed: next option inside this one, stray number.
        $bleed = $this->question(['option3' => 'Turn left (D) None of the above 595.']);
        // Invalid correct answer.
        $invalid = $this->question(['correctOption' => 'E']);
        $clean = $this->question();

        $this->assertNotSame([], $readiness->optionIssues($duplicate));
        $this->assertNotSame([], $readiness->optionIssues($bleed));
        $this->assertNotSame([], $readiness->optionIssues($invalid));
        $this->assertSame([], $readiness->optionIssues($clean));
        $this->assertFalse($readiness->answerIsComplete($duplicate));

        $counts = $readiness->summary();
        $this->assertSame(2, $counts['options_draft']);
        $this->assertSame(1, $counts['options_published']);
        $this->assertSame(3, $counts['options']);

        $this->get(route('contentReadiness', ['issue' => 'options']))->assertOk()
            ->assertSee('Duplicate or invalid options')
            ->assertSee('are the same after ignoring case')
            ->assertViewHas('questions', fn ($items) => $items->count() === 3);

        // A question with duplicate options cannot be verified.
        $this->post(route('contentReadiness.verify', $duplicate), [
            'confirmed' => 1,
            'review_hash' => ContentReadiness::answerHash($duplicate),
        ])->assertSessionHasErrors('answer');
    }

    public function test_admin_tables_have_no_malformed_headers_and_search_contrast_vars_exist(): void
    {
        foreach (glob(resource_path('views/admin/**/*.blade.php')) as $file) {
            $this->assertStringNotContainsString('"col"ead', file_get_contents($file), $file);
        }
        $css = file_get_contents(public_path('dist/css/admin-theme.css'));
        $this->assertStringContainsString('--search-placeholder: #d6d6d6', $css);
        $this->assertStringContainsString('--search-placeholder: #cbd5e1', $css);
        $this->assertStringContainsString('.ltd-nav__badge', $css);
        $this->assertStringContainsString('.ltd-nav__item:focus-visible', $css);
    }
}
