<?php
namespace Tests\Feature;

use App\Models\{LearnerPracticeAttempt, LearnerReviewItem, Question, TrafficSign, User};
use App\Services\{SpacedReview, StudyPlan};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LearnerSpacedReviewTest extends TestCase
{
    use RefreshDatabase;

    private function question(string $text = 'Safe action at a red light?'): Question
    {
        return Question::create(['question' => $text, 'option1' => 'Stop', 'option2' => 'Rush',
            'option3' => 'Ignore', 'option4' => 'Speed', 'correctOption' => 'A',
            'explanation' => 'Wait until safe.', 'status' => 'Published', 'category' => 'General', 'difficulty' => 'Easy']);
    }

    private function attempt(User $user, Question $question, string $answer, string $completedAt): void
    {
        LearnerPracticeAttempt::create([
            'user_id' => $user->id,
            'questions' => [['id' => $question->id, 'text' => $question->question, 'correct' => 'A', 'category' => 'General']],
            'answers' => [$question->id => $answer],
            'score' => $answer === 'A' ? 1 : 0,
            'completed_at' => $completedAt, 'expires_at' => $completedAt,
        ]);
    }

    public function test_still_learning_sign_returns_after_1_3_then_7_days_and_graduates(): void
    {
        $this->travelTo(Carbon::parse('2026-12-29 00:00:00', 'UTC'));
        $user = User::factory()->create(['is_active' => true]);
        $sign = TrafficSign::create(['name' => 'Stop sign', 'nepaliSignName' => 'रोक्नुहोस्', 'description' => 'Stop.', 'image' => '']);
        $review = app(SpacedReview::class);

        $review->markSign($user->id, $sign->id, 'learning');
        $this->assertSame(0, $review->summary($user->id)['due']);
        $this->travel(1)->days();
        $this->assertSame(1, $review->summary($user->id)['due_signs']);

        $review->markSign($user->id, $sign->id, 'known');
        $item = LearnerReviewItem::first();
        $this->assertSame(3, $item->interval_days);
        $this->travel(2)->days();
        $this->assertSame(0, $review->summary($user->id)['due']);
        $this->travel(1)->days();
        $this->assertSame(1, $review->summary($user->id)['due']);

        $review->markSign($user->id, $sign->id, 'known');
        $this->assertSame(7, LearnerReviewItem::first()->interval_days);
        $this->travel(7)->days();
        $review->markSign($user->id, $sign->id, 'known');
        $this->assertSame(0, LearnerReviewItem::count(), 'passing the 7-day check graduates the sign');
    }

    public function test_still_learning_again_resets_to_one_day_and_import_is_idempotent(): void
    {
        $this->travelTo(Carbon::parse('2026-12-29 00:00:00', 'UTC'));
        $user = User::factory()->create(['is_active' => true]);
        $sign = TrafficSign::create(['name' => 'Yield', 'nepaliSignName' => 'बाटो दिनुहोस्', 'description' => 'Yield.', 'image' => '']);
        $review = app(SpacedReview::class);

        $marks = [['id' => $sign->id, 'state' => 'learning', 'due' => now()->subHour()->getTimestampMs()],
            ['id' => 999999, 'state' => 'learning'], ['id' => $sign->id, 'state' => 'known']];
        $this->assertSame(1, $review->importSigns($user->id, $marks));
        $this->assertSame(0, $review->importSigns($user->id, $marks));
        $this->assertSame(1, $review->summary($user->id)['due_signs']);

        $review->markSign($user->id, $sign->id, 'known'); // advance to 3 days
        $review->markSign($user->id, $sign->id, 'learning'); // reset
        $this->assertSame(1, LearnerReviewItem::first()->interval_days);
        $this->assertSame(0, $review->summary($user->id)['due']);
    }

    public function test_missed_question_is_due_next_day_and_early_correct_does_not_skip_spacing(): void
    {
        $this->travelTo(Carbon::parse('2026-12-29 00:00:00', 'UTC'));
        $user = User::factory()->create(['is_active' => true]);
        $question = $this->question();
        $review = app(SpacedReview::class);

        $this->attempt($user, $question, 'B', '2026-12-29 00:00:00');
        $this->assertSame(0, $review->summary($user->id)['due_questions']);

        // Correct 12 hours later, before the 1-day check is due: no advance.
        $this->attempt($user, $question, 'A', '2026-12-29 12:00:00');
        $this->travel(1)->days();
        $this->assertSame([$question->id], $review->dueQuestionIds($user->id)->all());
        $this->assertSame(1, LearnerReviewItem::first()->interval_days);

        // Correct on the due day advances to the 3-day check.
        $this->attempt($user, $question, 'A', '2026-12-30 00:00:00');
        $review->syncQuestions($user->id);
        $this->assertSame(3, LearnerReviewItem::first()->interval_days);
        $this->assertSame(0, $review->summary($user->id)['due_questions']);
        $this->travel(3)->days();
        $this->assertSame(1, $review->summary($user->id)['due_questions']);

        // Missing it again resets to 1 day.
        $this->attempt($user, $question, 'C', now()->toDateTimeString());
        $review->syncQuestions($user->id);
        $this->assertSame(1, LearnerReviewItem::first()->interval_days);
        $this->assertSame(0, $review->summary($user->id)['due_questions']);
    }

    public function test_review_page_plan_save_and_due_practice_session(): void
    {
        $this->travelTo(Carbon::parse('2026-12-29 00:00:00', 'UTC'));
        $user = User::factory()->create(['is_active' => true]);
        $question = $this->question();
        $this->attempt($user, $question, 'B', '2026-12-27 00:00:00');

        $this->get('/learn/review')->assertRedirect();
        $this->actingAs($user)->get('/learn/review')->assertOk()
            ->assertSee('Due for review')->assertSee('Tell us your licence category and exam date')
            ->assertSee('Safe action at a red light?');
        $this->actingAs($user)->get('/learn/account')->assertOk()->assertSee('due for review today');

        $this->actingAs($user)->post('/learn/review/plan', [
            'licence_category' => 'B', 'exam_date' => '2027-01-05',
        ])->assertRedirect(route('learn.review'));
        $this->assertSame('B', $user->fresh()->licence_category);
        $this->actingAs($user)->get('/learn/review')->assertOk()->assertSee('7 days until your exam');

        $this->actingAs($user)->post('/learn/review/plan', [
            'licence_category' => 'B', 'exam_date' => '2026-12-01',
        ])->assertSessionHasErrors('exam_date');

        $this->actingAs($user)->post('/learn/practice/start', ['mode' => 'review', 'count' => 5])
            ->assertRedirect();
        $attempt = LearnerPracticeAttempt::where('user_id', $user->id)->where('mode', 'review')->first();
        $this->assertNotNull($attempt);
        $this->assertSame([$question->id], array_column($attempt->questions, 'id'));
    }

    public function test_study_plan_scales_with_days_left_and_uses_weak_topic(): void
    {
        $this->travelTo(Carbon::parse('2026-12-29 00:00:00', 'UTC')); // 05:45 Nepal, 29 Dec
        $user = User::factory()->create(['is_active' => true]);
        $plan = app(StudyPlan::class);

        $setup = $plan->forUser($user);
        $this->assertTrue($setup['needs_setup']);
        $this->assertNull($setup['days_left']);

        $user->forceFill(['licence_category' => 'A/K', 'exam_date' => '2026-12-31'])->save();
        $intensive = $plan->forUser($user->fresh());
        $this->assertSame(2, $intensive['days_left']);
        $this->assertSame(20, $intensive['questions_today']);
        $this->assertTrue($intensive['mock_today']);

        $user->forceFill(['exam_date' => '2027-01-18'])->save();
        $steady = $plan->forUser($user->fresh());
        $this->assertSame(20, $steady['days_left']);
        $this->assertSame(10, $steady['questions_today']);
        $this->assertFalse($steady['mock_today']);

        $question = $this->question();
        $this->attempt($user, $question, 'B', '2026-12-28 00:00:00');
        $this->assertSame('General', $plan->forUser($user->fresh())['focus_topic']);
    }

    public function test_review_page_is_translated_and_flashcards_sync_only_when_signed_in(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $this->actingAs($user)->withSession(['learner_locale' => 'ne'])
            ->get('/learn/review')->assertOk()->assertSee('समीक्षा र अध्ययन योजना')->assertSee('आज समीक्षा गर्ने कुरा हेर्नुहोस्');
        $this->actingAs($user)->get('/learn/sign-flashcards')->assertOk()->assertSee('reviewMarksImported', false);
        auth()->logout();
        $this->get('/learn/sign-flashcards')->assertOk()->assertDontSee('reviewMarksImported', false);
    }

    public function test_sign_mark_endpoint_is_own_account_only_and_validates_state(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $sign = TrafficSign::create(['name' => 'No entry', 'nepaliSignName' => 'प्रवेश निषेध', 'description' => 'No entry.', 'image' => '']);
        $this->postJson("/learn/review/signs/{$sign->id}", ['state' => 'learning'])->assertRedirect();
        $this->actingAs($user)->postJson("/learn/review/signs/{$sign->id}", ['state' => 'maybe'])->assertStatus(422);
        $this->actingAs($user)->postJson("/learn/review/signs/{$sign->id}", ['state' => 'learning'])
            ->assertOk()->assertJsonPath('state', 'learning');
        $this->assertDatabaseHas('learner_review_items', ['user_id' => $user->id, 'item_type' => 'sign', 'item_id' => $sign->id]);
    }
}
