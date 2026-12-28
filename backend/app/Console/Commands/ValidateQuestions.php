<?php

namespace App\Console\Commands;

use App\Models\Question;
use App\Support\QuestionCompleteness;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only question-bank validation. Nothing is written; the exit
 * code is the contract (0 = no errors, 1 = errors found, or warnings
 * too under --strict).
 *
 * Errors are problems on Published rows a learner can hit: duplicate
 * or conflicting copies, incomplete fragment questions (extraction
 * tails with no interrogative, mid-citation openings, option bleed),
 * image-dependent questions with no diagram
 * attached, an invalid/missing correct answer (or empty/duplicate
 * options), and a language column that disagrees with the script of
 * the question text. The same problems on Draft/Archived rows are
 * warnings, because malformed imports are deliberately held as Draft
 * until repaired. Missing Nepali/English counterparts and explanation
 * script mismatches are warnings: the official DoTM pool is
 * English-only by source, so a counterpart gap is reported for
 * visibility, not treated as a defect on its own. Counterparts are
 * only paired where a stable key exists (official source number, or
 * the sign code in "traffic sign A1" / "ट्राफिक चिन्ह A1"); authored
 * English/Nepali rows have no pairing column, so per-category counts
 * are reported instead of guessing pairs.
 */
class ValidateQuestions extends Command
{
    protected $signature = 'questions:validate
        {--json : Output the full report as JSON}
        {--strict : Fail on warnings as well as errors}
        {--limit=20 : Maximum rows listed per section in text output (0 = all)}';

    protected $description = 'Read-only validation of the question bank: duplicates, missing diagrams, invalid answers, translation gaps';

    public function handle(): int
    {
        $questions = Question::with(['media' => fn ($q) => $q->where('collection_name', 'question-images')])
            ->orderBy('id')->get();
        $needsDiagram = Schema::hasTable('pdf_question_imports')
            ? DB::table('pdf_question_imports')->where('needs_diagram', true)
                ->whereNotNull('question_id')->pluck('question_id')->flip()
            : collect();

        $issues = [];
        $add = function (string $severity, string $type, Question $q, string $detail) use (&$issues) {
            $issues[] = [
                'severity' => $severity, 'type' => $type, 'id' => $q->id,
                'status' => $q->status, 'language' => $q->language,
                'category' => $q->category, 'detail' => $detail,
                'question' => mb_substr(trim((string) $q->question), 0, 120),
            ];
        };
        // Published problems are errors; held Draft/Archived rows warn.
        $severity = fn (Question $q) => $q->status === 'Published' ? 'error' : 'warning';

        $readiness = app(\App\Services\ContentReadiness::class);
        foreach ($questions as $q) {
            $options = [$q->option1, $q->option2, $q->option3, $q->option4];
            // Same option detector as the readiness queue and the
            // publishing safeguard, so all three judge duplicate /
            // invalid options identically (including extraction
            // bleed, and never flagging a legitimate combined option
            // such as "Both (A) and (B)").
            foreach ($readiness->optionIssues($q) as $reason) {
                $add($severity($q), 'invalid_answer', $q, $reason);
            }
            if (trim((string) $q->question) === '') {
                $add($severity($q), 'invalid_answer', $q, 'question text is empty');
            }

            $fragment = QuestionCompleteness::fragmentReason($q->question, $options);
            if ($fragment !== null && trim((string) $q->question) !== '') {
                $add($severity($q), 'fragment', $q, $fragment);
            }

            if (($q->requiresImage() || $needsDiagram->has($q->id)) && $q->media->isEmpty()) {
                $add($severity($q), 'missing_image', $q, 'image-dependent question has no diagram attached');
            }

            $devanagari = (bool) preg_match('/\p{Devanagari}/u', (string) $q->question);
            if (($q->language === 'ne' && ! $devanagari) || ($q->language === 'en' && $devanagari)) {
                $add($severity($q), 'translation', $q, "language is '{$q->language}' but the question text is ".($devanagari ? 'Devanagari' : 'not Devanagari'));
            }
            if (trim((string) $q->explanation) !== ''
                && (bool) preg_match('/\p{Devanagari}/u', (string) $q->explanation) !== $devanagari) {
                $add('warning', 'translation', $q, 'explanation script does not match the question script');
            }
        }

        // Duplicates/conflicts on normalized text AND option set,
        // within one language and licence pool (the A/K and B pools
        // legitimately overlap). The official pools repeat the same
        // sign wording (and a few plain questions) with different
        // distractors; those are distinct questions, not duplicates.
        // Rows pointing at different diagrams are likewise different
        // sign questions, so the image file name is part of the
        // identity. A group with at most one Published row is already
        // resolved (the copies are held as Draft), so it only warns;
        // two or more Published copies are an error.
        $groups = [];
        foreach ($questions as $q) {
            $options = array_map(fn ($o) => self::normalize($o),
                [$q->option1, $q->option2, $q->option3, $q->option4]);
            sort($options);
            $key = implode('|', [$q->language, $q->licence_category ?? '', self::normalize($q->question),
                implode(',', $options), $q->media->first()?->file_name ?? '']);
            $groups[$key][] = $q;
        }
        foreach ($groups as $rows) {
            if (count($rows) < 2 || self::normalize($rows[0]->question) === '') {
                continue;
            }
            $answers = array_unique(array_map(fn ($q) => self::normalize(self::correctText($q)), $rows));
            $ids = implode(', ', array_map(fn ($q) => '#'.$q->id, $rows));
            $published = count(array_filter($rows, fn ($q) => $q->status === 'Published'));
            foreach ($rows as $q) {
                $rowSeverity = ($published > 1 && $q->status === 'Published') ? 'error' : 'warning';
                if (count($answers) > 1) {
                    $add($rowSeverity, 'conflicting_duplicate', $q, "same question text and options as {$ids} but a different correct answer");
                } else {
                    $add($rowSeverity, 'duplicate', $q, "same normalized question text, options and correct answer as {$ids}");
                }
            }
        }

        // Missing counterparts where a stable pairing key exists.
        $pairs = [];
        foreach ($questions as $q) {
            $key = self::pairingKey($q);
            if ($key !== null) {
                $pairs[$key][$q->language][] = $q;
            }
        }
        foreach ($pairs as $key => $byLanguage) {
            foreach (['en' => 'ne', 'ne' => 'en'] as $present => $missing) {
                if (! empty($byLanguage[$present]) && empty($byLanguage[$missing])) {
                    foreach ($byLanguage[$present] as $q) {
                        $add('warning', 'missing_counterpart', $q,
                            "no {$missing} counterpart for {$key}");
                    }
                }
            }
        }

        $counts = [];
        foreach ($questions as $q) {
            $counts[$q->category][$q->language ?? 'unknown'] = ($counts[$q->category][$q->language ?? 'unknown'] ?? 0) + 1;
        }
        ksort($counts);

        $errors = array_values(array_filter($issues, fn ($i) => $i['severity'] === 'error'));
        $warnings = array_values(array_filter($issues, fn ($i) => $i['severity'] === 'warning'));
        $failed = $errors !== [] || ($this->option('strict') && $warnings !== []);

        if ($this->option('json')) {
            $this->line(json_encode([
                'checked' => $questions->count(),
                'errors' => $errors, 'warnings' => $warnings,
                'counts_by_category_language' => $counts,
                'ok' => ! $failed,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } else {
            $limit = (int) $this->option('limit');
            foreach (['error' => $errors, 'warning' => $warnings] as $level => $rows) {
                $byType = [];
                foreach ($rows as $row) {
                    $byType[$row['type']] = ($byType[$row['type']] ?? 0) + 1;
                }
                $summary = collect($byType)->map(fn ($n, $type) => "{$type}: {$n}")->implode(', ');
                $this->line(strtoupper($level).'S: '.count($rows).($summary ? " ({$summary})" : ''));
                foreach ($limit > 0 ? array_slice($rows, 0, $limit) : $rows as $row) {
                    $this->line("  [{$row['type']}] #{$row['id']} ({$row['status']}, {$row['language']}, {$row['category']}) {$row['detail']} — {$row['question']}");
                }
                if ($limit > 0 && count($rows) > $limit) {
                    $this->line('  … and '.(count($rows) - $limit).' more (use --limit=0 or --json for all)');
                }
            }
            $this->line('Checked '.$questions->count().' questions. Counts by category/language: '
                .collect($counts)->map(fn ($langs, $cat) => $cat.' ('.collect($langs)->map(fn ($n, $l) => "{$l}: {$n}")->implode(', ').')')->implode('; '));
            $this->line($failed ? 'Question bank validation FAILED.' : 'Question bank validation passed.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private static function normalize(?string $text): string
    {
        return QuestionCompleteness::normalize($text);
    }

    private static function correctText(Question $q): ?string
    {
        $index = ['A' => 1, 'B' => 2, 'C' => 3, 'D' => 4][$q->correctOption] ?? null;

        return $index ? $q->{'option'.$index} : null;
    }

    private static function pairingKey(Question $q): ?string
    {
        if ($q->source && $q->source_number) {
            return "source {$q->source}/{$q->licence_category}/{$q->source_number}";
        }
        if (preg_match('/(?:traffic\s+sign|ट्राफिक\s+चिन्ह)\s+([A-D]\d+)/iu', (string) $q->question, $m)) {
            return 'sign '.strtoupper($m[1]);
        }

        return null;
    }
}
