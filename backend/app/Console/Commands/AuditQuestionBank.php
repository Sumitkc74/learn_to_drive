<?php
namespace App\Console\Commands;

use App\Models\Question;
use App\Services\QuestionBankAudit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Compare the live question table against the seeded bank
 * (official pools + authored rows). Read-only unless
 * --backfill-keys is given, which only fills the derived bank_key
 * column. Run on the deployment to identify the live-only rows;
 * nothing is merged or deleted automatically.
 */
class AuditQuestionBank extends Command
{
    protected $signature = 'questions:audit-bank
        {--json : Output the full report as JSON}
        {--seeded= : Path to a JSON manifest fixture instead of the repo seeded bank}
        {--backfill-keys : Fill missing/stale questions.bank_key values first}
        {--limit=20 : Rows listed per section in text output}
        {--strict : Exit non-zero when live-only, outdated or duplicate rows exist}';
    protected $description = 'Audit live questions vs the seeded bank: live-only, outdated, duplicates, missing seeded rows';

    public function handle(QuestionBankAudit $audit): int
    {
        if ($this->option('backfill-keys')) {
            $this->backfillKeys();
        }

        $seeded = $this->option('seeded')
            ? $this->seededFixture((string) $this->option('seeded'))
            : $audit->seededManifest();
        if ($seeded === null) return self::FAILURE;

        $columns = ['id', 'question', 'option1', 'option2', 'option3', 'option4',
            'correctOption', 'status', 'source', 'licence_category', 'source_number'];
        if (Schema::hasColumn('questions', 'bank_key')) $columns[] = 'bank_key';
        $live = [];
        Question::query()->select($columns)->orderBy('id')
            ->chunk(500, function ($chunk) use (&$live) {
                foreach ($chunk as $question) $live[] = $question->toArray();
            });

        $report = $audit->audit($live, $seeded);
        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        } else {
            $this->printReport($report);
        }

        $counts = $report['counts'];
        if ($this->option('strict') && ($counts['live_only'] || $counts['outdated']
            || $counts['duplicate_key_groups'] || $counts['duplicate_content_groups'])) {
            return self::FAILURE;
        }
        return self::SUCCESS;
    }

    private function backfillKeys(): void
    {
        if (!Schema::hasColumn('questions', 'bank_key')) {
            $this->warn('questions.bank_key column is missing; run migrations first.');
            return;
        }
        $updated = 0;
        Question::query()->select(['id', 'question', 'option1', 'option2', 'option3', 'option4',
            'correctOption', 'source', 'licence_category', 'source_number', 'bank_key'])
            ->orderBy('id')->chunk(500, function ($chunk) use (&$updated) {
                foreach ($chunk as $question) {
                    $key = QuestionBankAudit::stableKey($question->toArray());
                    if ($question->bank_key !== $key) {
                        // Direct update: derived column only, no model
                        // events (an audit must not unpublish anything).
                        DB::table('questions')->where('id', $question->id)
                            ->update(['bank_key' => $key]);
                        $updated++;
                    }
                }
            });
        $this->info("bank_key backfilled/updated on {$updated} question(s).");
    }

    private function seededFixture(string $path): ?array
    {
        if (!is_file($path)) {
            $this->error("Seeded manifest fixture not found: {$path}");
            return null;
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded)) {
            $this->error("Seeded manifest fixture is not a JSON array: {$path}");
            return null;
        }
        return $decoded;
    }

    private function printReport(array $report): void
    {
        $counts = $report['counts'];
        $limit = max(0, (int) $this->option('limit'));
        $this->info("Question bank audit: {$counts['live']} live, {$counts['seeded']} seeded, "
            ."{$counts['matched']} matched, {$counts['live_only']} live-only, "
            ."{$counts['outdated']} outdated, {$counts['seeded_missing']} seeded missing, "
            ."{$counts['duplicate_key_groups']} duplicate key group(s), "
            ."{$counts['duplicate_content_groups']} duplicate content group(s), "
            ."{$counts['missing_bank_key']} missing bank_key, {$counts['stale_bank_key']} stale bank_key.");
        foreach (['live_only' => 'Live-only (not in seeded bank)',
            'outdated' => 'Outdated (seeded key, drifted content)',
            'seeded_missing' => 'Seeded but missing live'] as $section => $title) {
            if (!$report[$section]) continue;
            $this->line($title.':');
            foreach (array_slice($report[$section], 0, $limit) as $row) {
                $this->line('  - '.($row['id'] ?? '-').' ['.$row['bank_key'].'] '
                    .($row['status'] ?? '').' '.$row['question']
                    .(isset($row['fields']) ? ' (fields: '.implode(',', $row['fields']).')' : ''));
            }
            if (count($report[$section]) > $limit) {
                $this->line('  … and '.(count($report[$section]) - $limit).' more (use --json or --limit)');
            }
        }
        foreach (['duplicate_keys' => 'Duplicate bank keys', 'duplicate_content' => 'Duplicate content'] as $section => $title) {
            if (!$report[$section]) continue;
            $this->line($title.':');
            foreach (array_slice($report[$section], 0, $limit) as $group) {
                $this->line('  - '.$group['key'].' ids '.implode(',', $group['ids']));
            }
        }
        $this->line('Read-only audit: no rows were changed'
            .($this->option('backfill-keys') ? ' except derived bank_key values.' : '.'));
    }
}
