<?php
namespace Tests\Feature;

use App\Models\{LearnerPracticeAttempt, LearnerReviewItem, Question, TrafficSign, User};
use App\Services\{PracticeAttemptGrader, SpacedReview};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Review 25 (1): incremental review state, one-time backfill, sign due enforcement. */
class Review25SpacedReviewIncrementalTest extends TestCase
{
    use RefreshDatabase;

    private function question(): Question
    {
        return Question::create(['question' => 'Safe action at a red light?', 'option1' => 'Stop',
            'option2' => 'Rush', 'option3' => 'Ignore', 'option4' => 'Speed', 'correctOption' => 'A',
            'explanation' => 'Wait until safe.', 'status' => 'Published', 'category' => 'General', 'difficulty' => 'Easy']);
    }

    private function attempt(User $user, Question $question, string $answer, string $completedAt): LearnerPracticeAttempt
    {
        return LearnerPracticeAttempt::create([
            'user_id' => $user->id,
            'questions' => [['id' => $question->id, 'text' => $question->question,
                'options' => ['A' => 'Stop', 'B' => 'Rush', 'C' => 'Ignore', 'D' => 'Speed'],
                'correct' => 'A', 'category' => 'General']],
            'answers' => [$question->id => $answer],
            'score' => $answer === 'A' ? 1 : 0,
            'completed_at' => $completedAt, 'expires_at' => $completedAt,
        ]);
    }

    public function test_sign_known_before_due_does_not_advance_or_graduate(): void
    {
        $this->travelTo(Carbon::parse('2026-12-29 00:00:00', 'UTC'));
        $user = User::factory()->create(['is_active' => true]);
        $sign = TrafficSign::create(['name' => 'Stop sign', 'nepaliSignName' => 'रोक्नुहोस्', 'description' => 'Stop.', 'image' => '']);
        $review = app(SpacedReview::class);

        $review->markSign($user->id, $sign->id, 'learning'); // due in 1 day
        $this->travel(2)->hours();
        $item = $review->markSign($user->id, $sign->id, 'known'); // too early
        $this->assertSame(1, $item->interval_days, 'early known must not skip to the 3-day check');
        $this->assertSame('2026-12-30 00:00:00', $item->due_at->format('Y-m-d H:i:s'));

        // Even at the 7-day interval, early known cannot graduate it.
        LearnerReviewItem::query()->update(['interval_days' => 7,
            'due_at' => now()->addDays(5), 'last_reviewed_at' => now()->subDays(2)]);
        $item = $review->markSign($user->id, $sign->id, 'known');
        $this->assertNotNull($item);
        $this->assertSame(1, LearnerReviewItem::count(), 'early known must not graduate the sign');

        $this->travel(5)->days();
        $this->assertNull($review->markSign($user->id, $sign->id, 'known'));
        $this->assertSame(0, LearnerReviewItem::count());
    }

    public function test_backfill_replays_once_then_only_new_attempts_apply(): void
    {
        $this->travelTo(Carbon::parse('2026-12-29 00:00:00', 'UTC'));
        $user = User::factory()->create(['is_active' => true]);
        $question = $this->question();
        $review = app(SpacedReview::class);

        $miss = $this->attempt($user, $question, 'B', '2026-12-28 00:00:00');
        // First sync = one-time backfill replay.
        $this->assertSame(1, $review->syncQuestions($user->id));
        $this->assertNotNull($user->fresh()->review_backfilled_at);
        $this->assertNotNull($miss->fresh()->review_applied_at);
        $this->assertSame(1, LearnerReviewItem::first()->interval_days);

        // Second sync processes nothing: no full-history replay.
        $this->assertSame(0, $review->syncQuestions($user->id));

        // Tampering with already-applied history changes nothing until
        // an explicit forced rebuild.
        $miss->update(['answers' => [$question->id => 'A']]);
        $this->assertSame(0, $review->syncQuestions($user->id));
        $this->assertSame(1, LearnerReviewItem::count());
        $this->artisan('review:backfill', ['--user' => $user->id, '--force' => true])
            ->assertSuccessful();
        $this->assertSame(0, LearnerReviewItem::count(), 'forced rebuild replays the corrected history');

        // A new attempt after backfill applies exactly once.
        $this->attempt($user, $question, 'B', '2026-12-29 00:00:00');
        $this->assertSame(1, $review->syncQuestions($user->id));
        $this->assertSame(0, $review->syncQuestions($user->id));
        $this->travel(1)->days();
        $this->attempt($user, $question, 'A', now()->toDateTimeString());
        $this->assertSame(1, $review->syncQuestions($user->id));
        $this->assertSame(3, LearnerReviewItem::first()->interval_days);
        $this->assertSame(0, $review->syncQuestions($user->id));
        $this->assertSame(3, LearnerReviewItem::first()->interval_days,
            're-sync must not double-advance the same correct answer');
    }

    public function test_grading_folds_attempt_into_queue_without_page_sync(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $question = $this->question();
        $attempt = LearnerPracticeAttempt::create([
            'user_id' => $user->id,
            'questions' => [['id' => $question->id, 'text' => $question->question,
                'options' => ['A' => 'Stop', 'B' => 'Rush', 'C' => 'Ignore', 'D' => 'Speed'],
                'correct' => 'A', 'category' => 'General']],
            'answers' => [], 'expires_at' => now()->addHour(),
        ]);
        app(PracticeAttemptGrader::class)->complete($attempt, [$question->id => 'B']);
        $this->assertNotNull($attempt->fresh()->review_applied_at);
        $this->assertDatabaseHas('learner_review_items', [
            'user_id' => $user->id, 'item_type' => 'question', 'item_id' => $question->id,
            'interval_days' => 1]);
    }

    public function test_backfill_command_skips_already_backfilled_users(): void
    {
        $user = User::factory()->create(['is_active' => true]);
        $question = $this->question();
        $this->attempt($user, $question, 'B', now()->subDay()->toDateTimeString());
        $this->artisan('review:backfill')->assertSuccessful()
            ->expectsOutputToContain('1 completed attempt(s) replayed');
        $this->artisan('review:backfill')->assertSuccessful()
            ->expectsOutputToContain('0 learner(s), 0 completed attempt(s)');
    }
}
