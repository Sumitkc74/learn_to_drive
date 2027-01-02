<?php
namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Question;
use App\Models\User;
use App\Services\ContentReadiness;
use App\Support\QuestionCompleteness;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Import independent reviewer verdicts as formal verification —
 * agree rows only, dry-run by default.
 *
 * CSV columns (header row required):
 *   licence_category,source_number,question,correct_option,
 *   key_verdict,wording_verdict,notes
 * A row is identified by licence_category + source_number (official
 * pool) or, when those are blank, by exact question text (authored /
 * live-only rows). Safety rules, all enforced before anything is
 * written:
 *  - only key_verdict=agree with wording_verdict ok/blank is
 *    eligible; disagree/unsure rows are reported as disputed and
 *    are NEVER marked verified or changed (official-fidelity vs
 *    educational-correctness disputes need a source decision, see
 *    docs/verification-reconciliation.md);
 *  - the row must match exactly one live question, and the CSV
 *    question text / correct_option must still match that question
 *    (normalized), so verdicts recorded against older wording are
 *    skipped as drift instead of verifying changed content;
 *  - --apply additionally requires --reviewer (who reviewed) and
 *    --verified-by (admin user id/email recording the import);
 *    each marked row gets answer_verified_at/by + the current
 *    answer_review_hash, exactly like the Content Readiness
 *    verify action, plus one audit-log entry per import.
 * Without --apply nothing is written.
 */
class ImportReviewerVerdicts extends Command
{
    protected $signature = 'questions:import-reviewer-verdicts
        {file : Path to the verdicts CSV}
        {--reviewer= : Reviewer name/provenance, e.g. "Aditya Sewa, independent, no AI"}
        {--verified-by= : Admin user id or email recording the import (required with --apply)}
        {--apply : Actually mark agree rows verified (default is dry-run)}';
    protected $description = 'Import reviewer verdicts: mark only agree rows formally verified (dry-run by default)';

    public function handle(): int
    {
        $path = (string) $this->argument('file');
        if (! is_file($path)) {
            $this->error("Verdicts CSV not found: {$path}");
            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        $reviewer = trim((string) $this->option('reviewer'));
        $actor = null;
        if ($apply) {
            if ($reviewer === '') {
                $this->error('--apply requires --reviewer (provenance is recorded in the audit log).');
                return self::FAILURE;
            }
            $actor = $this->resolveActor((string) $this->option('verified-by'));
            if ($actor === null) {
                $this->error('--apply requires --verified-by naming an existing admin user id or email.');
                return self::FAILURE;
            }
        }

        $rows = $this->readCsv($path);
        if ($rows === null) return self::FAILURE;

        $eligible = $disputed = $skipped = [];
        foreach ($rows as $index => $row) {
            $line = $index + 2; // header is line 1
            $keyVerdict = strtolower(trim((string) ($row['key_verdict'] ?? '')));
            $wordingVerdict = strtolower(trim((string) ($row['wording_verdict'] ?? '')));
            if ($keyVerdict !== 'agree' || ! in_array($wordingVerdict, ['', 'ok'], true)) {
                $disputed[] = "line {$line}: key={$keyVerdict} wording={$wordingVerdict} "
                    .$this->label($row);
                continue;
            }
            $match = $this->matchQuestion($row);
            if (is_string($match)) {
                $skipped[] = "line {$line}: {$match} ".$this->label($row);
                continue;
            }
            $eligible[$match->id] = $match;
        }

        $this->info(sprintf(
            '%d verdict row(s): %d eligible agree, %d disputed/non-agree (never marked), %d skipped.',
            count($rows), count($eligible), count($disputed), count($skipped)
        ));
        foreach ($disputed as $line) $this->line('  disputed: '.$line);
        foreach ($skipped as $line) $this->line('  skipped: '.$line);

        if (! $apply) {
            $this->line('Dry-run: nothing was marked verified. Re-run with --apply --reviewer="..." --verified-by=<admin> to import.');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($eligible, $actor, $reviewer, $path, $disputed, $skipped) {
            foreach ($eligible as $question) {
                // Direct update with the current content hash, like
                // Content Readiness verify; no model events, so
                // publication state is untouched.
                DB::table('questions')->where('id', $question->id)->update([
                    'answer_verified_at' => now(),
                    'answer_verified_by' => $actor->id,
                    'answer_review_hash' => ContentReadiness::answerHash($question),
                ]);
            }
            AuditLog::create([
                'actor_id' => $actor->id,
                'event' => 'question.reviewer_verdicts_imported',
                'subject_type' => Question::class,
                'subject_label' => 'Reviewer verdict import: '.$reviewer,
                'new_values' => [
                    'reviewer' => $reviewer,
                    'file' => basename($path),
                    'marked_verified' => count($eligible),
                    'question_ids' => array_keys($eligible),
                    'disputed_not_marked' => count($disputed),
                    'skipped' => count($skipped),
                ],
            ]);
        });
        $this->info('Marked '.count($eligible).' question(s) formally verified from reviewer verdicts by '.$reviewer.'.');
        return self::SUCCESS;
    }

    private function resolveActor(string $value): ?User
    {
        $value = trim($value);
        if ($value === '') return null;
        $user = ctype_digit($value)
            ? User::find((int) $value)
            : User::where('email', $value)->first();
        return $user && $user->role === 'Admin' ? $user : null;
    }

    /** @return list<array<string,string>>|null */
    private function readCsv(string $path): ?array
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            $this->error("Cannot read {$path}");
            return null;
        }
        $header = fgetcsv($handle);
        if ($header === false) {
            fclose($handle);
            $this->error('Verdicts CSV is empty.');
            return null;
        }
        $header = array_map(fn ($h) => strtolower(trim(str_replace("\u{FEFF}", '', (string) $h))), $header);
        foreach (['question', 'key_verdict'] as $required) {
            if (! in_array($required, $header, true)) {
                fclose($handle);
                $this->error("Verdicts CSV must have a {$required} column.");
                return null;
            }
        }
        $rows = [];
        while (($values = fgetcsv($handle)) !== false) {
            if ($values === [null] || $values === []) continue;
            $rows[] = array_combine($header, array_pad($values, count($header), ''));
        }
        fclose($handle);
        return $rows;
    }

    /** @return Question|string matched question, or the skip reason */
    private function matchQuestion(array $row): Question|string
    {
        $licence = trim((string) ($row['licence_category'] ?? ''));
        $number = trim((string) ($row['source_number'] ?? ''));
        $query = Question::query();
        if ($licence !== '' && $number !== '') {
            $query->where('licence_category', $licence)->where('source_number', (int) $number);
        } else {
            $query->where('question', trim((string) ($row['question'] ?? '')));
        }
        $matches = $query->limit(2)->get();
        if ($matches->isEmpty()) return 'no matching question';
        if ($matches->count() > 1) return 'ambiguous: matches more than one question';
        $question = $matches->first();

        $csvQuestion = trim((string) ($row['question'] ?? ''));
        if ($csvQuestion !== '' && QuestionCompleteness::normalize($csvQuestion)
            !== QuestionCompleteness::normalize($question->question)) {
            return 'wording drift since review';
        }
        $csvCorrect = strtoupper(trim((string) ($row['correct_option'] ?? '')));
        if ($csvCorrect !== '' && $csvCorrect !== strtoupper((string) $question->correctOption)) {
            return 'answer-key drift since review';
        }
        return $question;
    }

    private function label(array $row): string
    {
        $licence = trim((string) ($row['licence_category'] ?? ''));
        $number = trim((string) ($row['source_number'] ?? ''));
        $id = $licence !== '' && $number !== '' ? "{$licence}:{$number} " : '';
        return $id.mb_substr(trim((string) ($row['question'] ?? '')), 0, 80);
    }
}
