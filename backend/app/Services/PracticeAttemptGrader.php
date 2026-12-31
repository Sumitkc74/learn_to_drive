<?php
namespace App\Services;
use App\Models\{LearnerPracticeAttempt, UserHistory};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Grades a practice attempt purely from its question snapshot, so later
 * edits, archival or deletion of the live questions cannot brick an
 * in-flight or completed attempt (findings 12 and 31).
 */
class PracticeAttemptGrader
{
    // Answers submitted with a late mock submit/saveDraft are only
    // honoured within this grace window after expiry (clock skew and
    // an in-flight/slow request; a submit one minute late has always
    // been graded). Later than that, only the draft saved before
    // expiry is graded, so extra time cannot be bought by simply
    // not submitting.
    public const LATE_SUBMIT_GRACE_SECONDS = 120;

    /** Snapshot entries must carry everything grading/display needs. */
    public function assertSnapshot($attempt): void
    {
        if (!is_array($attempt->questions) || $attempt->questions === []) {
            abort(409, __('This practice session is incomplete. Please start a new session.'));
        }
        foreach ($attempt->questions as $saved) {
            if (!is_array($saved) || !isset($saved['id'], $saved['text'], $saved['options'], $saved['correct'])
                || !is_array($saved['options'])
                || array_diff(['A', 'B', 'C', 'D'], array_keys($saved['options'])) !== []
                || !in_array($saved['correct'], ['A', 'B', 'C', 'D'], true)) {
                abort(409, __('This practice session is incomplete. Please start a new session.'));
            }
        }
    }

    /**
     * Complete an attempt from the snapshot. $completedAt defaults to now;
     * expired mocks pass their expiry time so completed_at records when
     * time ran out, not when the learner happened to revisit.
     * Caller must hold the attempt row lock (or accept the re-check here).
     */
    public function complete($attempt, array $submitted, bool $allowUnanswered = false, $completedAt = null): void
    {
        $this->assertSnapshot($attempt);
        if ($attempt->completed_at) return;
        $answers = [];
        $score = 0;
        foreach ($attempt->questions as $q) {
            $answer = $submitted[$q['id']] ?? $submitted[(string) $q['id']] ?? null;
            if ($answer === null && !$allowUnanswered) {
                throw ValidationException::withMessages(['answers' => __('Answer every question before submitting.')]);
            }
            $answer = $answer ?? '';
            $answers[$q['id']] = $answer;
            $score += (int) ($answer === $q['correct']);
        }
        $attempt->update(['answers' => $answers, 'score' => $score, 'completed_at' => $completedAt ?? now()]);
        $payload = ['user_id' => $attempt->user_id,
            'attempted_questions' => json_encode(array_column($attempt->questions, 'text')),
            'correct_options' => json_encode(array_column($attempt->questions, 'correct')),
            'selected_options' => json_encode(array_values($answers))];
        foreach (['A', 'B', 'C', 'D'] as $letter) {
            $payload['option'.$letter] = json_encode(array_map(fn ($q) => $q['options'][$letter], $attempt->questions));
        }
        UserHistory::create($payload);
        // Fold this attempt into the spaced-review queue now, so the
        // review page never replays history. Best-effort: the attempt
        // stays unapplied on failure and the next review sync picks
        // it up; grading itself must not fail over the queue.
        try {
            app(SpacedReview::class)->syncQuestions((int) $attempt->user_id);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Spaced-review sync failed after grading', [
                'attempt_id' => $attempt->id, 'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Grade an expired, incomplete mock from its saved draft answers.
     * Returns true when this call finalized the attempt. Safe to call on
     * any access and from the scheduler command; the row lock plus the
     * completed_at re-check keep it idempotent.
     */
    public function finalizeExpiredMock(int $attemptId, array $extraAnswers = []): bool
    {
        return DB::transaction(function () use ($attemptId, $extraAnswers) {
            $attempt = LearnerPracticeAttempt::whereKey($attemptId)->lockForUpdate()->first();
            if (!$attempt || $attempt->completed_at || $attempt->mode !== 'mock'
                || !$attempt->expires_at || !$attempt->expires_at->isPast()) {
                return false;
            }
            $withinGrace = now()->lte($attempt->expires_at->copy()->addSeconds(self::LATE_SUBMIT_GRACE_SECONDS));
            $answers = array_replace($attempt->answers ?? [], $withinGrace ? $extraAnswers : []);
            $this->complete($attempt, $answers, true, $attempt->expires_at);
            return true;
        });
    }
}
