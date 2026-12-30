<?php
namespace App\Services;

use App\Models\{LearnerPracticeAttempt, LearnerReviewItem, Question, TrafficSign};
use Carbon\CarbonImmutable;

/**
 * Spaced repetition: items come back after 1 day, then 3 days, then
 * 7 days. A miss (or "Still learning") resets to 1 day; passing the
 * 7-day check graduates the item out of the queue.
 *
 * Signs are recorded explicitly from the flashcards / review page.
 * Missed questions are derived by replaying completed practice
 * attempts in order, so no grading code has to change and history
 * from before this feature is scheduled correctly too. A correct
 * answer only advances a question when it happens on or after its
 * due time, so re-answering minutes later does not skip the spacing.
 */
class SpacedReview
{
    public const INTERVALS = [1, 3, 7];

    /** Record a sign self-mark: 'learning' resets, 'known' advances. */
    public function markSign(int $userId, int $signId, string $state, ?CarbonImmutable $at = null): ?LearnerReviewItem
    {
        $at ??= CarbonImmutable::now();
        $item = LearnerReviewItem::where('user_id', $userId)->where('item_type', 'sign')->where('item_id', $signId)->first();
        if ($state === 'learning') {
            return LearnerReviewItem::updateOrCreate(
                ['user_id' => $userId, 'item_type' => 'sign', 'item_id' => $signId],
                ['interval_days' => 1, 'due_at' => $at->addDays(1), 'last_reviewed_at' => $at]
            );
        }
        // Known with nothing scheduled needs no queue entry.
        if (!$item) return null;
        return $this->advance($item, $at);
    }

    /** Import earlier browser-only "Still learning" marks, once each. */
    public function importSigns(int $userId, array $marks): int
    {
        $ids = collect($marks)->pluck('id')->map(fn ($id) => (int) $id)->filter()->unique();
        $valid = TrafficSign::whereIn('id', $ids)->pluck('id')->flip();
        $imported = 0;
        foreach ($marks as $mark) {
            $signId = (int) ($mark['id'] ?? 0);
            if (!isset($valid[$signId]) || ($mark['state'] ?? '') !== 'learning') continue;
            $due = isset($mark['due']) && is_numeric($mark['due'])
                ? CarbonImmutable::createFromTimestampMs((int) $mark['due'])
                : CarbonImmutable::now()->addDay();
            // Never trust a browser clock far outside a sane window.
            $due = $due->max(CarbonImmutable::now()->subDays(30))->min(CarbonImmutable::now()->addDays(30));
            $item = LearnerReviewItem::firstOrCreate(
                ['user_id' => $userId, 'item_type' => 'sign', 'item_id' => $signId],
                ['interval_days' => 1, 'due_at' => $due, 'last_reviewed_at' => $due->subDay()]
            );
            if ($item->wasRecentlyCreated) $imported++;
        }
        return $imported;
    }

    private function advance(LearnerReviewItem $item, CarbonImmutable $at): ?LearnerReviewItem
    {
        $index = array_search((int) $item->interval_days, self::INTERVALS, true);
        if ($index === false || $index >= count(self::INTERVALS) - 1) {
            $item->delete(); // passed the 7-day check: graduated
            return null;
        }
        $interval = self::INTERVALS[$index + 1];
        $item->update(['interval_days' => $interval, 'due_at' => $at->addDays($interval), 'last_reviewed_at' => $at]);
        return $item;
    }

    /** Rebuild the question side of the queue from attempt history. */
    public function syncQuestions(int $userId): void
    {
        $desired = []; // question id => [interval, due_at, last_reviewed_at]
        $attempts = LearnerPracticeAttempt::where('user_id', $userId)->whereNotNull('completed_at')
            ->orderBy('completed_at')->orderBy('id')->select(['questions', 'answers', 'completed_at'])->cursor();
        foreach ($attempts as $attempt) {
            $at = CarbonImmutable::parse($attempt->completed_at);
            foreach ((array) $attempt->questions as $saved) {
                $id = (int) ($saved['id'] ?? 0);
                $answer = $attempt->answers[$id] ?? $attempt->answers[(string) $id] ?? null;
                if (!$id || !in_array($answer, ['A', 'B', 'C', 'D'], true) || !isset($saved['correct'])) continue;
                if ($answer !== $saved['correct']) {
                    $desired[$id] = ['interval_days' => 1, 'due_at' => $at->addDays(1), 'last_reviewed_at' => $at];
                } elseif (isset($desired[$id]) && $at->greaterThanOrEqualTo($desired[$id]['due_at'])) {
                    $index = array_search($desired[$id]['interval_days'], self::INTERVALS, true);
                    if ($index === false || $index >= count(self::INTERVALS) - 1) {
                        unset($desired[$id]); // passed the 7-day check
                    } else {
                        $interval = self::INTERVALS[$index + 1];
                        $desired[$id] = ['interval_days' => $interval, 'due_at' => $at->addDays($interval), 'last_reviewed_at' => $at];
                    }
                }
            }
        }
        $existing = LearnerReviewItem::where('user_id', $userId)->where('item_type', 'question')->get()->keyBy('item_id');
        foreach ($existing as $id => $item) {
            if (!isset($desired[$id])) $item->delete();
        }
        foreach ($desired as $id => $row) {
            $item = $existing[$id] ?? null;
            if ($item && (int) $item->interval_days === $row['interval_days']
                && $item->due_at->equalTo($row['due_at'])) continue; // unchanged: no write on page loads
            LearnerReviewItem::updateOrCreate(
                ['user_id' => $userId, 'item_type' => 'question', 'item_id' => $id], $row
            );
        }
    }

    /** Due items with their sign/question resolved, oldest due first. */
    public function due(int $userId)
    {
        $this->syncQuestions($userId);
        $items = LearnerReviewItem::where('user_id', $userId)->due()->orderBy('due_at')->orderBy('id')->get();
        $signs = TrafficSign::with('media')->whereIn('id', $items->where('item_type', 'sign')->pluck('item_id'))->get()->keyBy('id');
        $questions = Question::where('status', 'Published')->servableInPractice()
            ->whereIn('id', $items->where('item_type', 'question')->pluck('item_id'))->get()->keyBy('id');
        return $items->map(function ($item) use ($signs, $questions) {
            $item->setRelation('content', $item->item_type === 'sign' ? ($signs[$item->item_id] ?? null) : ($questions[$item->item_id] ?? null));
            return $item;
        })->filter(fn ($item) => $item->content !== null)->values();
    }

    public function dueQuestionIds(int $userId)
    {
        return $this->due($userId)->where('item_type', 'question')->pluck('item_id')->values();
    }

    public function summary(int $userId): array
    {
        $due = $this->due($userId);
        $next = LearnerReviewItem::where('user_id', $userId)->where('due_at', '>', now())->min('due_at');
        return [
            'due' => $due->count(),
            'due_signs' => $due->where('item_type', 'sign')->count(),
            'due_questions' => $due->where('item_type', 'question')->count(),
            'scheduled' => LearnerReviewItem::where('user_id', $userId)->count(),
            'next_due_at' => $next ? CarbonImmutable::parse($next) : null,
        ];
    }
}
