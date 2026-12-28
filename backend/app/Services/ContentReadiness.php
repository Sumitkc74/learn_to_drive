<?php

namespace App\Services;

use App\Models\Question;
use App\Support\QuestionCompleteness;
use Illuminate\Database\Eloquent\Builder;

class ContentReadiness
{
    /**
     * Issue queues, most urgent first. Every queue covers Draft and
     * Published questions: a problem on a Published question is already
     * visible to learners, so it must not hide behind the draft-only
     * counts. summary() splits each count by status.
     */
    public const LABELS = [
        'options' => 'Duplicate or invalid options',
        'answer' => 'Incomplete answers',
        'verification' => 'Answers not verified',
        'image' => 'Missing sign/diagram images',
        'explanation' => 'Missing explanations',
    ];

    public static function answerHash(Question $question): string
    {
        $data = $question->only(['question', 'option1', 'option2', 'option3', 'option4', 'correctOption']);
        $media = $question->relationLoaded('media') ? $question->media : $question->media()->get();
        $data['images'] = $media->where('collection_name', 'question-images')->sortBy('id')->map(fn ($image) => $image->only(['id', 'file_name', 'size', 'updated_at']))->values()->all();

        return hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Why this question's options are duplicate or invalid, as plain
     * reasons for the review queue. Catches the extraction patterns
     * seen in imported banks: the same option repeated with different
     * case/punctuation or a leftover "(A)" marker, the next option
     * bleeding into this one ("... (C) None of the above"), a stray
     * trailing question number ("... 595."), empty options, and a
     * correct answer that is not A-D.
     *
     * @return list<string>
     */
    public function optionIssues(Question $question): array
    {
        $reasons = [];
        if (! in_array($question->correctOption, ['A', 'B', 'C', 'D'], true)) {
            $reasons[] = 'Correct answer is missing or is not A, B, C or D.';
        }

        $options = [
            'A' => $question->option1, 'B' => $question->option2,
            'C' => $question->option3, 'D' => $question->option4,
        ];
        $byNormalized = [];
        foreach ($options as $letter => $option) {
            $text = trim((string) $option);
            if ($text === '') {
                $reasons[] = "Option {$letter} is empty.";
                continue;
            }
            $artifact = QuestionCompleteness::optionArtifactReason($text);
            if ($artifact !== null) {
                $reasons[] = "Option {$letter}: {$artifact}.";
            } elseif (preg_match('/\S\s*\(\s*[A-Da-d]\s*\)\s+\S/u', $text)) {
                $reasons[] = "Option {$letter} contains another option marker inside it, like extraction bleed.";
            }
            $normalized = self::normalizeOption($text);
            if ($normalized !== '') {
                $byNormalized[$normalized][] = $letter;
            }
        }
        foreach ($byNormalized as $letters) {
            if (count($letters) > 1) {
                $reasons[] = 'Options '.implode(' and ', $letters).' are the same after ignoring case, punctuation and option markers.';
            }
        }

        return $reasons;
    }

    /** Normalized option text for duplicate identity comparisons. */
    public static function normalizeOption(?string $option): string
    {
        $text = preg_replace('/^\(?\s*[A-Da-d]\s*[).:]\s*/u', '', trim((string) $option));

        return QuestionCompleteness::normalize($text);
    }

    /** Answer completeness for one question, whatever its status. */
    public function answerIsComplete(Question $question): bool
    {
        return trim((string) $question->question) !== ''
            && $this->optionIssues($question) === [];
    }

    public function query(?string $issue = null): Builder
    {
        // The default queue is all drafts. Issue queues also surface
        // Published questions with the same problem (legacy rows, or
        // content published before the check existed) so a defect a
        // learner can already hit is flagged instead of invisible.
        $query = $issue === null
            ? Question::where('status', 'Draft')
            : Question::whereIn('status', ['Draft', 'Published']);

        return match ($issue) {
            'options' => $query->whereIn('id', $this->optionIssueIds()),
            'answer' => $query->where(function ($q) {
                $q->whereNull('correctOption')->orWhereNotIn('correctOption', ['A', 'B', 'C', 'D']);
                foreach (['question', 'option1', 'option2', 'option3', 'option4'] as $field) {
                    $q->orWhereNull($field)->orWhereRaw("TRIM($field) = ''");
                }
                foreach ([[1, 2], [1, 3], [1, 4], [2, 3], [2, 4], [3, 4]] as [$a, $b]) {
                    $q->orWhereColumn('option'.$a, 'option'.$b);
                }
                // Normalized duplicates ("Stop." vs "stop") and bleed
                // artifacts are not visible to the exact-match SQL above.
                $q->orWhereIn('id', $this->optionIssueIds());
            }),
            'verification' => $query->whereNull('answer_verified_at'),
            'explanation' => $query->where(fn ($q) => $q->whereNull('explanation')->orWhereRaw("TRIM(explanation) = ''")),
            'image' => $query->where(function ($q) {
                $q->where('category', 'Road Signs')->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('pdf_question_imports')->whereColumn('question_id', 'questions.id')->where('needs_diagram', true));
            })->whereDoesntHave('media', fn ($q) => $q->where('collection_name', 'question-images')),
            default => $query,
        };
    }

    /**
     * Totals plus a Draft/Published split for every queue, e.g.
     * ['drafts' => n, 'published' => n, 'options' => n,
     *  'options_draft' => n, 'options_published' => n, ...].
     * Published counts are the urgent ones: learners see them now.
     */
    public function summary(): array
    {
        $counts = [
            'drafts' => Question::where('status', 'Draft')->count(),
            'published' => Question::where('status', 'Published')->count(),
        ];
        foreach (array_keys(self::LABELS) as $issue) {
            $byStatus = $this->query($issue)
                ->selectRaw('status, COUNT(*) AS total')
                ->groupBy('status')
                ->pluck('total', 'status');
            $counts[$issue.'_draft'] = (int) ($byStatus['Draft'] ?? 0);
            $counts[$issue.'_published'] = (int) ($byStatus['Published'] ?? 0);
            $counts[$issue] = $counts[$issue.'_draft'] + $counts[$issue.'_published'];
        }

        return $counts;
    }

    /** @return list<int> */
    private function optionIssueIds(): array
    {
        return Question::whereIn('status', ['Draft', 'Published'])
            ->select(['id', 'question', 'option1', 'option2', 'option3', 'option4', 'correctOption'])
            ->cursor()
            ->filter(fn (Question $question) => $this->optionIssues($question) !== [])
            ->map(fn (Question $question) => $question->id)
            ->values()
            ->all();
    }
}
