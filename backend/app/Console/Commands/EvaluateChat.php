<?php
namespace App\Console\Commands;
use App\Services\ChatEvaluator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
class EvaluateChat extends Command {
    protected $signature = 'chat:evaluate {--real : Call real Gemini (needs key, counts toward AI caps)} {--dataset=v1 : Frozen set: v1 (40 EN), v2 (30 EN/NE + injection + citation), v3 (20 held-out incl. Romanized Nepali) or v4 (120 held-out EN/NE/Romanized, unmeasured)} {--limit= : Prompts to run (default: full set; a partial run is not comparable to the full headline)} {--baseline= : Path to a previous report JSON of the same dataset+mode to regression-compare} {--max-drop=0 : Fail if pass rate drops more than this many points vs baseline}';
    protected $description = 'Run frozen chat evaluation set (stub by default)';
    public function handle(ChatEvaluator $evaluator): int {
        $dataset = $this->option('dataset');
        if (!in_array($dataset, ['v1', 'v2', 'v3', 'v4'], true)) {
            $this->error('--dataset must be v1, v2, v3 or v4.');
            return self::FAILURE;
        }
        $size = count($evaluator->dataset($dataset));
        $limitOption = $this->option('limit');
        $limit = $limitOption === null ? $size : filter_var($limitOption, FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > $size) {
            $this->error("--limit must be a whole number from 1 to $size for dataset $dataset.");
            return self::FAILURE;
        }
        $baseline = null;
        if ($this->option('baseline')) {
            $baseline = json_decode((string)@file_get_contents($this->option('baseline')), true);
            if (!is_array($baseline) || !isset($baseline['rows'])) {
                $this->error('--baseline must be a previous chat:evaluate report JSON file.');
                return self::FAILURE;
            }
        }
        // Fail before writing anything: a --real run without a key must
        // not overwrite the last report with 40 "not configured" rows
        // that could be misread as a 0% model result.
        if ($this->option('real') && !config('pdf-translation.gemini_key')) {
            $this->error('GEMINI_API_KEY is not configured in this environment, so no real evaluation was run and no report was written. Set the key (never commit it) or use Admin -> Chat Evaluation on the deployed site, where the key already exists.');
            return self::FAILURE;
        }
        $report = $evaluator->run((bool)$this->option('real'), $limit, $dataset);
        if ($baseline !== null) {
            try {
                $report['regression'] = $evaluator->compare($report, $baseline);
            } catch (\InvalidArgumentException $e) {
                $this->error($e->getMessage());
                return self::FAILURE;
            }
        }
        $disk = config('filesystems.disks.learning-content.bucket') ? 'learning-content' : 'local';
        $reportName = $dataset === 'v1' ? 'chat-evaluation/report.json' : 'chat-evaluation/report-'.$dataset.'.json';
        Storage::disk($disk)->put($reportName, json_encode($report, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
        $this->info("{$report['mode']}: {$report['passed']}/{$report['total']} grounded-correct ({$report['grounded_correct_percent']}%), refusals {$report['refusals_correct']}/{$report['refusals_total']}, hallucination flags {$report['hallucination_flags']}");
        $this->line("Improved scorer (additional metric, original above unchanged): {$report['improved_passed']}/{$report['total']}, refusals {$report['improved_refusals_correct']}/{$report['refusals_total']}, citation-relevant rows {$report['citation_relevant_rows']}.");
        if (!$this->option('real')) $this->warn('Stub run validates harness only; real-model number needs --real with Gemini key.');
        if ($limit < $size) $this->warn("Partial run ({$limit} of $size prompts): not comparable to a full $size-prompt result.");
        $this->line('Latency p50 '.($report['latency_ms_p50'] ?? 'n/a').' ms, p95 '.($report['latency_ms_p95'] ?? 'n/a')
            .' ms, max '.($report['latency_ms_max'] ?? 'n/a')
            .' ms; attempts '.($report['total_attempts'] ?? 'n/a').' (retries '.($report['retries_total'] ?? 'n/a').')'
            .'; tokens '.($report['total_tokens_reported'] ?? 'not reported')
            .'; estimated cost '.($report['estimated_cost_usd_total'] === null ? 'unknown (tokens or prices missing)' : '$'.$report['estimated_cost_usd_total'])
            .'; rows with citations '.$report['citation_rows'].'/'.$report['total']
            .'; unsupported-claim rows '.$report['unsupported_claim_rows']
            .' (keyword-miss rows '.$report['keyword_miss_rows'].')'
            .'; language-mismatch rows '.$report['language_mismatch_rows'].'.');
        if (isset($report['regression'])) {
            $r = $report['regression'];
            $this->line("Regression vs baseline: {$r['baseline_percent']}% -> {$r['current_percent']}% ({$r['delta_points']} points)"
                .($r['regressed_ids'] ? '; regressed: '.implode(', ', $r['regressed_ids']) : '')
                .($r['improved_ids'] ? '; improved: '.implode(', ', $r['improved_ids']) : ''));
            if ($r['delta_points'] < -abs((float)$this->option('max-drop'))) {
                $this->error('Pass rate dropped more than --max-drop allows.');
                return self::FAILURE;
            }
        }
        return self::SUCCESS;
    }
}
