<?php

namespace App\Services;

use App\Models\Question;

/**
 * Display text for a question's explanation.
 *
 * Audit (seeded bank, 1,118 questions): the 118 app-written questions
 * (44 English + 44 Nepali general, 15 + 15 sign) carry a real one-line
 * reason in both languages. The 1,000 official DoTM 2082-83 pool
 * questions (500 Category A/K + 500 Category B, English only) carry no
 * reason at all: their stored explanation is only the source line
 * "From the Department of Transport Management 2082-83 question
 * collection for Category …".
 *
 * Writing invented reasons for those 1,000 rows would state facts the
 * source does not verify, so instead this builds a deterministic
 * one-line fallback from the question, the correct option and the
 * source fields only. Templates were checked against the official
 * pool data: the exact sign wording (170 rows), combined answers
 * such as "All of the above" / "Both A and B" (171 rows), narrow
 * "should not / not allowed" phrasings, and a plain restatement for
 * the rest. The fallback is display-only: it is never written to the
 * explanation column, so answer review, publishing safeguards and
 * the Premium AI explainer keep seeing the stored value.
 */
class QuestionExplanationDisplay
{
    /** Stored text that is only a source line (or nothing), not a reason. */
    public static function isSourceOnly(?string $explanation): bool
    {
        $text = trim((string) $explanation);

        return $text === ''
            || (bool) preg_match('/^From the Department of Transport Management 2082-83 question collection for Category .+\.$/', $text);
    }

    /** @return array{text: string, is_fallback: bool} */
    public function forQuestion(Question $question): array
    {
        $options = ['A' => $question->option1, 'B' => $question->option2,
            'C' => $question->option3, 'D' => $question->option4];

        return $this->build(
            (string) $question->question,
            $options,
            (string) $question->correctOption,
            $question->explanation,
            $question->licence_category,
            $question->source_number ? (int) $question->source_number : null,
            $question->source_page ? (int) $question->source_page : null,
            $question->source === 'dotm-2082-83',
        );
    }

    /**
     * Same, from a practice-attempt snapshot row. Legacy snapshots may
     * lack the source fields; the category is then read back from the
     * stored source line when present.
     *
     * @return array{text: string, is_fallback: bool}
     */
    public function forSnapshot(array $saved): array
    {
        return $this->build(
            (string) ($saved['text'] ?? ''),
            $saved['options'] ?? [],
            (string) ($saved['correct'] ?? ''),
            $saved['explanation'] ?? null,
            $saved['licence_category'] ?? null,
            isset($saved['source_number']) ? (int) $saved['source_number'] : null,
            isset($saved['source_page']) ? (int) $saved['source_page'] : null,
            ($saved['source'] ?? null) === 'dotm-2082-83'
                || self::isSourceOnly($saved['explanation'] ?? null) && trim((string) ($saved['explanation'] ?? '')) !== '',
        );
    }

    /** @return array{text: string, is_fallback: bool} */
    private function build(string $question, array $options, string $correct, ?string $explanation,
        ?string $licenceCategory, ?int $sourceNumber, ?int $sourcePage, bool $official): array
    {
        if (! self::isSourceOnly($explanation)) {
            return ['text' => trim((string) $explanation), 'is_fallback' => false];
        }
        // Category can be recovered from the stored source line itself.
        if (! $licenceCategory && preg_match('/for Category (.+)\.$/', trim((string) $explanation), $m)) {
            $licenceCategory = $m[1];
        }
        $answer = trim((string) ($options[$correct] ?? ''));
        if ($answer === '') {
            return ['text' => trim((string) $explanation), 'is_fallback' => true];
        }
        $lowerAnswer = mb_strtolower($answer);
        if (trim($question) === 'What does this traffic sign indicate?') {
            $line = __('This sign means “:answer”.', ['answer' => $answer]);
        } elseif (str_starts_with($lowerAnswer, 'none of the above')) {
            $line = __('None of the other options is correct here, so “:answer” is the correct answer.', ['answer' => $answer]);
        } elseif (preg_match('/^(all of( the)? above|both\b)/', $lowerAnswer)) {
            $line = __('Every option covered by “:answer” applies here, so the combined answer is correct.', ['answer' => $answer]);
        } elseif (preg_match('/should not|what should one not|where is .* not allowed|in what condition is .* not allowed|prohibited for stopping/i', $question)) {
            $line = __('This question asks what to avoid. Remember the answer to avoid: “:answer”.', ['answer' => $answer]);
        } else {
            $line = __('The correct answer is “:answer”. Remember this exact answer for the exam.', ['answer' => $answer]);
        }
        if ($official && $licenceCategory) {
            $source = __('Source: DoTM 2082-83 question collection, Category :category', ['category' => $licenceCategory]);
            if ($sourceNumber) {
                $source .= ', '.__('question :number', ['number' => $sourceNumber]);
            }
            if ($sourcePage) {
                $source .= ' ('.__('page :page', ['page' => $sourcePage]).')';
            }
            $line .= ' '.$source.'.';
        }

        return ['text' => $line, 'is_fallback' => true];
    }
}
