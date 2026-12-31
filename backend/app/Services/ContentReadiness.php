<?php

namespace App\Services;

use App\Models\Question;
use App\Support\QuestionCompleteness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ContentReadiness
{
    /** Per-request memo: summary() + selected queue reuse one scan. */
    private ?array $optionIds = null;

    /** @var array{required: list<int>, optional: list<int>}|null */
    private ?array $imageIds = null;

    /**
     * Issue queues, most urgent first. Every queue covers Draft and
     * Published questions: a problem on a Published question is already
     * visible to learners, so it must not hide behind the draft-only
     * counts. summary() splits each count by status.
     *
     * The two image queues are deliberately separate. `image` is a
     * required diagram: the question cannot be answered without it
     * (it points at "this traffic sign", names a sign only by code,
     * or a PDF import flagged needs_diagram), so publishing without
     * one is blocked. `image_optional` is a Road Signs question that
     * describes the sign in words and is answerable as text; an
     * illustration would help, but its absence is not a defect and
     * never blocks publishing. Counting the optional ones as missing
     * diagrams reported 28 published "missing images", at least 16
     * of them seeded answerable text questions, hiding any genuinely
     * required one among them.
     */
    /**
     * Offline packet reviews by the developer (single-rater, not
     * independent). These are recorded samples only: they did not set
     * answer_verified_at on any question and must never be counted as
     * formal verification. Shown on the readiness page under their own
     * heading so the two numbers cannot be mistaken for each other.
     * Mapping and reasoning: docs/verification-reconciliation.md.
     *
     * @var list<array{label: string, result: string, detail: string}>
     */
    public const DEVELOPER_REVIEWED_SAMPLES = [
        ['label' => 'Corrected answer keys', 'result' => '210/210 agree',
            'detail' => 'A/K 138, B 72; Sumit, single-rater, 26 Dec 2026'],
        ['label' => 'Validation questions (key and wording)', 'result' => '101/101 agree/ok',
            'detail' => 'Sampled questions; Sumit, single-rater, 27 Dec 2026'],
        ['label' => 'Validation translations', 'result' => '56/60 ok, 4/60 awkward',
            'detail' => 'UI/content strings, not questions; Sumit, single-rater, 27 Dec 2026'],
    ];

    public const LABELS = [
        'options' => 'Duplicate or invalid options',
        'answer' => 'Incomplete answers',
        'verification' => 'Answers not verified',
        'image' => 'Missing required sign/diagram images',
        'image_optional' => 'Optional sign illustration missing',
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
     * correct answer that is not A-D. A combined option such as
     * "Both (A) and (B)" is a legitimate official-pool convention
     * (17 published DoTM rows), not bleed, and is not flagged.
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
            } elseif (($bleed = QuestionCompleteness::optionBleedReason($text, $letter)) !== null) {
                $reasons[] = "Option {$letter} {$bleed}.";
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

    /**
     * Whether this question needs a diagram to be answerable at all:
     * its text points at a sign/picture or names a sign only by code
     * (Question::textRequiresImage), or it came from a PDF import
     * flagged needs_diagram. Merely being in the Road Signs category
     * does not make a diagram required.
     */
    public function requiresDiagram(Question $question): bool
    {
        if ($question->requiresImage()) {
            return true;
        }

        return $question->exists
            && Schema::hasTable('pdf_question_imports')
            && DB::table('pdf_question_imports')
                ->where('question_id', $question->id)
                ->where('needs_diagram', true)
                ->exists();
    }

    /**
     * 'required' when the question is unanswerable without a diagram,
     * 'optional' when it is a Road Signs question described in words
     * (an illustration would help but is not needed), else 'none'.
     */
    public function imageRequirement(Question $question): string
    {
        if ($this->requiresDiagram($question)) {
            return 'required';
        }

        return self::isSignCategory($question->category) ? 'optional' : 'none';
    }

    /**
     * Sign categories whose text-described questions only lack an
     * optional illustration. Canonical admin/import category is
     * 'Road Signs'; case/whitespace variants and the singular /
     * 'Traffic Signs' spellings a legacy live row may carry count
     * the same. The official pools' 'Traffic Signals' subject does
     * not: most of its non-diagram rows are general signal theory,
     * so counting them would bury the 16 genuinely optional rows.
     */
    private static function isSignCategory(?string $category): bool
    {
        $normalized = preg_replace('/\s+/u', ' ', mb_strtolower(trim((string) $category)));

        return in_array($normalized, ['road signs', 'road sign', 'traffic signs', 'traffic sign'], true);
    }

    public function hasDiagram(Question $question): bool
    {
        if (! $question->exists) {
            return false;
        }
        // Always ask the database: a media relation loaded before the
        // diagram was attached (the seeder's draft-then-attach flow)
        // is stale and would report a just-attached diagram missing.
        return $question->media()->where('collection_name', 'question-images')->exists();
    }

    /**
     * Everything that must stop this question being published, as
     * plain-English reasons: duplicate/invalid options, an empty
     * question, or a missing required diagram. An optional
     * illustration never appears here. $hasDiagram overrides the
     * stored-media check for a publish that attaches the diagram in
     * the same request (admin upload) or seed step.
     *
     * @return list<string>
     */
    public function publishIssues(Question $question, ?bool $hasDiagram = null): array
    {
        $issues = $this->optionIssues($question);
        if (trim((string) $question->question) === '') {
            array_unshift($issues, 'The question text is empty.');
        }
        if ($this->requiresDiagram($question) && ! ($hasDiagram ?? $this->hasDiagram($question))) {
            $issues[] = 'This question needs its sign/diagram image before it can be published.';
        }

        return $issues;
    }

    /**
     * The publishing safeguard shared by every publish path (admin
     * form, spreadsheet import, approval workflow, seeder): throws a
     * validation error naming each problem instead of letting an
     * invalid or unanswerable question reach learners. Drafts are
     * unaffected; they may hold problems until they are fixed.
     */
    public function assertPublishable(Question $question, ?bool $hasDiagram = null): void
    {
        $issues = $this->publishIssues($question, $hasDiagram);
        if ($issues !== []) {
            throw ValidationException::withMessages([
                'status' => 'This question cannot be published yet: '.implode(' ', $issues),
            ]);
        }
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
            'image' => $query->whereIn('id', $this->imageIssueIds('required')),
            'image_optional' => $query->whereIn('id', $this->imageIssueIds('optional')),
            default => $query,
        };
    }

    /**
     * Totals plus a Draft/Published split for every queue, e.g.
     * ['drafts' => n, 'published' => n, 'options' => n,
     *  'options_draft' => n, 'options_published' => n, ...], plus
     * 'verification_progress' grouped by category and by source.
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
        $counts['verification_progress'] = $this->verificationProgress();

        return $counts;
    }

    /**
     * Answer-verification progress for Draft + Published questions,
     * grouped by category and by source (official rows split by
     * licence category, authored rows under 'Authored / no source'),
     * so a reviewer can see which part of the bank still needs
     * checking instead of one bank-wide unverified total. A row
     * counts as verified only while its review hash still matches
     * its current wording, options and diagram.
     *
     * @return array{by_category: list<array<string, mixed>>, by_source: list<array<string, mixed>>}
     */
    public function verificationProgress(): array
    {
        $questions = Question::whereIn('status', ['Draft', 'Published'])
            ->with(['media' => fn ($q) => $q->where('collection_name', 'question-images')])
            ->select(['id', 'question', 'option1', 'option2', 'option3', 'option4',
                'correctOption', 'category', 'status', 'source', 'licence_category',
                'answer_verified_at', 'answer_review_hash'])
            ->cursor();

        $byCategory = [];
        $bySource = [];
        foreach ($questions as $question) {
            $verified = $question->answer_verified_at !== null
                && $question->answer_review_hash
                && hash_equals($question->answer_review_hash, self::answerHash($question));
            $category = trim((string) $question->category) ?: 'Uncategorized';
            $source = trim((string) $question->source) ?: 'Authored / no source';
            if ($question->licence_category) {
                $source .= ' ('.$question->licence_category.')';
            }
            foreach ([&$byCategory, &$bySource] as $index => &$groups) {
                $key = $index === 0 ? $category : $source;
                $groups[$key] ??= ['key' => $key, 'total' => 0, 'verified' => 0,
                    'published' => 0, 'published_verified' => 0];
                $groups[$key]['total']++;
                $groups[$key]['verified'] += $verified ? 1 : 0;
                if ($question->status === 'Published') {
                    $groups[$key]['published']++;
                    $groups[$key]['published_verified'] += $verified ? 1 : 0;
                }
            }
            unset($groups);
        }

        $finish = function (array $groups): array {
            ksort($groups);

            return array_values(array_map(fn (array $row) => $row + [
                'unverified' => $row['total'] - $row['verified'],
                'percent_verified' => $row['total'] > 0
                    ? round(100 * $row['verified'] / $row['total'], 1) : 0.0,
            ], $groups));
        };

        return ['by_category' => $finish($byCategory), 'by_source' => $finish($bySource)];
    }

    /** @return list<int> */
    private function optionIssueIds(): array
    {
        return $this->optionIds ??= Question::whereIn('status', ['Draft', 'Published'])
            ->select(['id', 'question', 'option1', 'option2', 'option3', 'option4', 'correctOption'])
            ->cursor()
            ->filter(fn (Question $question) => $this->optionIssues($question) !== [])
            ->map(fn (Question $question) => $question->id)
            ->values()
            ->all();
    }

    /**
     * Ids of Draft/Published questions with no diagram attached,
     * split by whether the diagram is required to answer the
     * question or only an optional illustration.
     *
     * @return list<int>
     */
    private function imageIssueIds(string $requirement): array
    {
        if ($this->imageIds === null) {
            $needsDiagram = Schema::hasTable('pdf_question_imports')
                ? DB::table('pdf_question_imports')->where('needs_diagram', true)
                    ->whereNotNull('question_id')->pluck('question_id')->flip()
                : collect();
            $this->imageIds = ['required' => [], 'optional' => []];
            $rows = Question::whereIn('status', ['Draft', 'Published'])
                ->whereDoesntHave('media', fn ($q) => $q->where('collection_name', 'question-images'))
                ->select(['id', 'question', 'category'])
                ->cursor();
            foreach ($rows as $question) {
                if ($question->requiresImage() || $needsDiagram->has($question->id)) {
                    $this->imageIds['required'][] = $question->id;
                } elseif (self::isSignCategory($question->category)) {
                    $this->imageIds['optional'][] = $question->id;
                }
            }
        }

        return $this->imageIds[$requirement];
    }

}
