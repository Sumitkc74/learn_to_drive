<?php
namespace App\Services;

use App\Models\{LearnerPracticeAttempt, LearnerReviewItem, Question, TrafficSign, User};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Spaced repetition: items come back after 1 day, then 3 days, then
 * 7 days. A miss (or "Still learning") resets to 1 day; passing the
 * 7-day check graduates the item out of the queue.
 *
 * Signs are recorded explicitly from the flashcards / review page,
 * and a "known" mark only advances a sign on or after its due time:
 * re-marking it minutes later does not skip the spacing (the same
 * rule questions always had).
 *
 * Questions are folded in incrementally: each completed attempt is
 * applied exactly once (learner_practice_attempts.review_applied_at)
 * when it is graded, and due()/summary() only pick up completed
 * attempts that have not been applied yet. The one exception is the
 * first sync for a learner whose history predates the marker
 * (users.review_backfilled_at is null): that replays the full
 * history once, marks every completed attempt applied, and never
 * replays again. `php artisan review:backfill` runs that one-time
 * replay for everyone up front; `--force` replays again as an exact
 * repair (e.g. after a late-finalized mock landed out of order —
 * incremental application skips question events older than the
 * item's last review rather than rewinding it).
 */
class SpacedReview
{
    public const INTERVALS = [1, 3, 7];

    /** Record a sign self-mark: 'learning' resets, 'known' advances if due. */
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
        // Due-date enforcement: "known" before the check is due leaves
        // the schedule untouched instead of skipping the spacing.
        if ($item->due_at && $at->lessThan(CarbonImmutable::parse($item->due_at))) {
            return $item;
        }
        $index = array_search((int) $item->interval_days, self::INTERVALS, true);
        if ($index === false || $index >= count(self::INTERVALS) - 1) {
            $item->delete(); // passed the 7-day check: graduated
            return null;
        }
        $interval = self::INTERVALS[$index + 1];
        $item->update(['interval_days' => $interval, 'due_at' => $at->addDays($interval), 'last_reviewed_at' => $at]);
        return $item;
    }

    /**
     * Fold not-yet-applied completed attempts into the question queue.
     * Returns how many attempts were processed. With $forceRebuild
     * (or on the one-time backfill) the queue is rebuilt by replaying
     * the full history in completion order.
     */
    public function syncQuestions(int $userId, bool $forceRebuild = false): int
    {
        return DB::transaction(function () use ($userId, $forceRebuild) {
            // Serialize per learner so two tabs / a grading request and
            // a page load cannot apply the same attempt twice.
            $user = User::whereKey($userId)->lockForUpdate()->first();
            if (!$user) return 0;

            if ($forceRebuild || $user->review_backfilled_at === null) {
                return $this->rebuildQuestions($user);
            }

            $attempts = LearnerPracticeAttempt::where('user_id', $userId)
                ->whereNotNull('completed_at')->whereNull('review_applied_at')
                ->orderBy('completed_at')->orderBy('id')
                ->select(['id', 'questions', 'answers', 'completed_at'])->get();
            foreach ($attempts as $attempt) {
                $this->applyAttempt($userId, $attempt);
                LearnerPracticeAttempt::whereKey($attempt->id)
                    ->update(['review_applied_at' => now()]);
            }
            return $attempts->count();
        });
    }

    /** One-time exact rebuild from history; marks everything applied. */
    private function rebuildQuestions(User $user): int
    {
        $desired = []; // question id => [interval, due_at, last_reviewed_at]
        $processed = 0;
        $attempts = LearnerPracticeAttempt::where('user_id', $user->id)->whereNotNull('completed_at')
            ->orderBy('completed_at')->orderBy('id')->select(['id', 'questions', 'answers', 'completed_at'])->cursor();
        foreach ($attempts as $attempt) {
            $processed++;
            $at = CarbonImmutable::parse($attempt->completed_at);
            foreach ($this->attemptEvents($attempt) as [$id, $correct]) {
                $desired = $this->transition($desired, $id, $correct, $at);
            }
        }
        $existing = LearnerReviewItem::where('user_id', $user->id)->where('item_type', 'question')->get()->keyBy('item_id');
        foreach ($existing as $id => $item) {
            if (!isset($desired[$id])) $item->delete();
        }
        foreach ($desired as $id => $row) {
            $item = $existing[$id] ?? null;
            if ($item && (int) $item->interval_days === $row['interval_days']
                && $item->due_at->equalTo($row['due_at'])) continue; // unchanged
            LearnerReviewItem::updateOrCreate(
                ['user_id' => $user->id, 'item_type' => 'question', 'item_id' => $id], $row
            );
        }
        LearnerPracticeAttempt::where('user_id', $user->id)->whereNotNull('completed_at')
            ->update(['review_applied_at' => now()]);
        $user->forceFill(['review_backfilled_at' => now()])->save();
        return $processed;
    }

    /** Apply one newly completed attempt to the stored queue rows. */
    private function applyAttempt(int $userId, LearnerPracticeAttempt $attempt): void
    {
        $at = CarbonImmutable::parse($attempt->completed_at);
        $events = $this->attemptEvents($attempt);
        if (!$events) return;
        $state = LearnerReviewItem::where('user_id', $userId)->where('item_type', 'question')
            ->whereIn('item_id', array_column($events, 0))->get()->keyBy('item_id')
            ->map(fn ($item) => [
                'interval_days' => (int) $item->interval_days,
                'due_at' => CarbonImmutable::parse($item->due_at),
                'last_reviewed_at' => $item->last_reviewed_at ? CarbonImmutable::parse($item->last_reviewed_at) : null,
            ])->all();
        $before = $state;
        foreach ($events as [$id, $correct]) {
            // Stale event (a mock finalized long after it expired,
            // after newer attempts already moved this item): do not
            // rewind the schedule. review:backfill --force is the
            // exact repair if this ever matters.
            $last = $state[$id]['last_reviewed_at'] ?? null;
            if ($last && $at->lessThan($last)) continue;
            $state = $this->transition($state, $id, $correct, $at);
        }
        foreach ($before as $id => $row) {
            if (!isset($state[$id])) {
                LearnerReviewItem::where('user_id', $userId)->where('item_type', 'question')
                    ->where('item_id', $id)->delete(); // graduated
            }
        }
        foreach ($state as $id => $row) {
            $old = $before[$id] ?? null;
            if ($old && $old['interval_days'] === $row['interval_days']
                && $old['due_at']->equalTo($row['due_at'])) continue; // unchanged
            LearnerReviewItem::updateOrCreate(
                ['user_id' => $userId, 'item_type' => 'question', 'item_id' => $id], $row
            );
        }
    }

    /** @return array<int, array{0:int,1:bool}> [question id, answered correctly] */
    private function attemptEvents(LearnerPracticeAttempt $attempt): array
    {
        $events = [];
        foreach ((array) $attempt->questions as $saved) {
            $id = (int) ($saved['id'] ?? 0);
            $answer = $attempt->answers[$id] ?? $attempt->answers[(string) $id] ?? null;
            if (!$id || !in_array($answer, ['A', 'B', 'C', 'D'], true) || !isset($saved['correct'])) continue;
            $events[] = [$id, $answer === $saved['correct']];
        }
        return $events;
    }

    /** Pure queue transition shared by the rebuild and incremental paths. */
    private function transition(array $state, int $id, bool $correct, CarbonImmutable $at): array
    {
        if (!$correct) {
            $state[$id] = ['interval_days' => 1, 'due_at' => $at->addDays(1), 'last_reviewed_at' => $at];
        } elseif (isset($state[$id]) && $at->greaterThanOrEqualTo($state[$id]['due_at'])) {
            $index = array_search($state[$id]['interval_days'], self::INTERVALS, true);
            if ($index === false || $index >= count(self::INTERVALS) - 1) {
                unset($state[$id]); // passed the 7-day check
            } else {
                $interval = self::INTERVALS[$index + 1];
                $state[$id] = ['interval_days' => $interval, 'due_at' => $at->addDays($interval), 'last_reviewed_at' => $at];
            }
        }
        return $state;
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
