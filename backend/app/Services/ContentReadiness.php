<?php

namespace App\Services;

use App\Models\Question;
use Illuminate\Database\Eloquent\Builder;

class ContentReadiness
{
    public const LABELS = ['answer' => 'Incomplete answers', 'verification' => 'Answers not verified', 'image' => 'Missing sign/diagram images', 'explanation' => 'Missing explanations'];

    public static function answerHash(Question $question): string
    {
        $data = $question->only(['question', 'option1', 'option2', 'option3', 'option4', 'correctOption']);
        $media = $question->relationLoaded('media') ? $question->media : $question->media()->get();
        $data['images'] = $media->where('collection_name', 'question-images')->sortBy('id')->map(fn ($image) => $image->only(['id', 'file_name', 'size', 'updated_at']))->values()->all();

        return hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    /** Answer completeness for one question, whatever its status. */
    public function answerIsComplete(Question $question): bool
    {
        if (! in_array($question->correctOption, ['A', 'B', 'C', 'D'], true)) {
            return false;
        }
        $options = [$question->option1, $question->option2, $question->option3, $question->option4];
        foreach (array_merge([$question->question], $options) as $field) {
            if ($field === null || trim((string) $field) === '') {
                return false;
            }
        }

        return count(array_unique($options)) === 4;
    }

    public function query(?string $issue = null): Builder
    {
        // The verification queue also surfaces published-but-unverified
        // questions (legacy rows, or content published before verification
        // existed) so they are flagged instead of invisible (finding 34).
        // Other queues stay Draft-only.
        $query = $issue === 'verification'
            ? Question::whereIn('status', ['Draft', 'Published'])
            : Question::where('status', 'Draft');

        return match ($issue) {
            'answer' => $query->where(function ($q) {
                $q->whereNull('correctOption')->orWhereNotIn('correctOption', ['A', 'B', 'C', 'D']);
                foreach (['question', 'option1', 'option2', 'option3', 'option4'] as $field) {
                    $q->orWhereNull($field)->orWhereRaw("TRIM($field) = ''");
                }
                foreach ([[1, 2], [1, 3], [1, 4], [2, 3], [2, 4], [3, 4]] as [$a,$b]) {
                    $q->orWhereColumn('option'.$a, 'option'.$b);
                }
            }),
            'verification' => $query->whereNull('answer_verified_at'),
            'explanation' => $query->where(fn ($q) => $q->whereNull('explanation')->orWhereRaw("TRIM(explanation) = ''")),
            'image' => $query->where(function ($q) {
                $q->where('category', 'Road Signs')->orWhereExists(fn ($sub) => $sub->selectRaw('1')->from('pdf_question_imports')->whereColumn('question_id', 'questions.id')->where('needs_diagram', true));
            })->whereDoesntHave('media', fn ($q) => $q->where('collection_name', 'question-images')),
            default => $query,
        };
    }

    public function summary(): array
    {
        $counts = ['drafts' => $this->query()->count()];
        foreach (array_keys(self::LABELS) as $issue) {
            $counts[$issue] = $this->query($issue)->count();
        }

        return $counts;
    }
}
