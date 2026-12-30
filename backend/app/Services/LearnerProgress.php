<?php

namespace App\Services;

use App\Models\LearnerPracticeAttempt;
use Carbon\CarbonImmutable;

class LearnerProgress
{
    public function forUser(?int $userId): array
    {
        $today = CarbonImmutable::now('Asia/Kathmandu')->startOfDay();
        $days = [];
        $sessions = $correct = $answered = 0;
        $trend = [];
        $topics = [];
        $mocks = [];
        if ($userId) {
            foreach (LearnerPracticeAttempt::where('user_id', $userId)->whereNotNull('completed_at')
                ->orderBy('completed_at')->orderBy('id')->select(['completed_at', 'questions', 'answers', 'score', 'mode'])->cursor() as $attempt) {
                $days[$attempt->completed_at->timezone('Asia/Kathmandu')->toDateString()] = true;
                $sessions++;
                $correct += $attempt->score;
                // Unanswered questions in a timed-out mock are not
                // "answered" (accuracy denominator).
                $attemptAnswered = collect($attempt->answers ?? [])->filter(fn ($a) => $a !== '' && $a !== null)->count();
                $answered += $attemptAnswered;
                if ($attemptAnswered) $trend[] = (int) round(100 * $attempt->score / $attemptAnswered);
                // Readiness facts, from the attempt snapshots: per-topic
                // scores and the most recent mock results. A mock pass
                // uses the same 60% mark the results page shows.
                foreach ($attempt->questions ?? [] as $saved) {
                    $category = $saved['category'] ?? null;
                    $answer = $attempt->answers[$saved['id']] ?? null;
                    if (! $category || $answer === null || $answer === '') continue;
                    $topics[$category] ??= ['topic' => $category, 'answered' => 0, 'correct' => 0];
                    $topics[$category]['answered']++;
                    if ($answer === ($saved['correct'] ?? null)) $topics[$category]['correct']++;
                }
                if (($attempt->mode ?? null) === 'mock' && count($attempt->questions ?? []) > 0) {
                    $total = count($attempt->questions);
                    $mocks[] = ['score' => (int) $attempt->score, 'total' => $total,
                        'passed' => $attempt->score >= (int) ceil($total * 0.6)];
                }
            }
        }
        $done = isset($days[$today->toDateString()]);
        $day = $done ? $today : $today->subDay();
        $streak = 0;
        while (isset($days[$day->toDateString()])) {
            $streak++;
            $day = $day->subDay();
        }
        return [
            'todayDone' => $done, 'streak' => $streak, 'sessions' => $sessions,
            'answered' => $answered, 'accuracy' => $answered ? (int) round(100 * $correct / $answered) : null,
            'trend' => array_slice($trend, -8),
            // Weakest topics first, so the readiness list shows where
            // practice helps most; percent is correct of answered.
            'topicScores' => collect($topics)
                ->map(fn ($row) => $row + ['percent' => (int) round(100 * $row['correct'] / $row['answered'])])
                ->sortBy(fn ($row) => [$row['percent'], -$row['answered']])->take(5)->values()->all(),
            'recentMocks' => [
                'passed' => collect(array_slice($mocks, -5))->where('passed', true)->count(),
                'considered' => min(5, count($mocks)),
                'results' => array_slice($mocks, -5),
            ],
            'week' => collect(range(6, 0))->map(fn ($ago) => [
                'label' => $today->subDays($ago)->format('D'),
                'date' => $today->subDays($ago)->format('j M'),
                'done' => isset($days[$today->subDays($ago)->toDateString()]),
            ])->all(),
        ];
    }
}
