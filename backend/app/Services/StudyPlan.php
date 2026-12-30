<?php
namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Guided start: from the learner's licence category and exam date,
 * suggest a simple amount to study today. Weak topics (from missed
 * questions) become the focus topic when there are any.
 */
class StudyPlan
{
    public function forUser(User $user, int $dueCount = 0): array
    {
        $today = CarbonImmutable::now('Asia/Kathmandu')->startOfDay();
        $examDate = $user->exam_date ? CarbonImmutable::parse($user->exam_date, 'Asia/Kathmandu')->startOfDay() : null;
        $daysLeft = $examDate ? (int) $today->diffInDays($examDate, false) : null;
        $weakTopics = app(PracticeRevision::class)->weakTopics($user->id, 3);

        // [phase, questions today, signs today, mock today]
        [$phase, $questions, $signs, $mock] = match (true) {
            $daysLeft === null => ['setup', 10, 5, false],
            $daysLeft < 0 => ['passed', 5, 5, false],
            $daysLeft === 0 => ['exam-day', 5, 5, false],
            $daysLeft === 1 => ['final', 10, 5, true],
            $daysLeft <= 3 => ['intensive', 20, 10, true],
            $daysLeft <= 7 => ['focused', 20, 10, false],
            $daysLeft <= 14 => ['building', 10, 10, false],
            $daysLeft <= 30 => ['steady', 10, 5, false],
            default => ['early', 5, 5, false],
        };

        return [
            'licence_category' => $user->licence_category,
            'exam_date' => $examDate,
            'days_left' => $daysLeft,
            'needs_setup' => !$user->licence_category || !$examDate,
            'phase' => $phase,
            'questions_today' => $questions,
            'signs_today' => $signs,
            'mock_today' => $mock,
            'due_count' => $dueCount,
            'weak_topics' => $weakTopics,
            'focus_topic' => $weakTopics->first()['topic'] ?? null,
        ];
    }
}
