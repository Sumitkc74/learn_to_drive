<?php
namespace App\Console\Commands;
use App\Services\ChatEvaluator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
class EvaluateChat extends Command {
    protected $signature = 'chat:evaluate {--real : Call real Gemini (needs key, counts toward AI caps)} {--limit=40 : Prompts to run, 1-40 (the frozen set size; a partial run is not comparable to the full 40)}';
    protected $description = 'Run frozen chat evaluation set (stub by default)';
    public function handle(ChatEvaluator $evaluator): int {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1 || $limit > 40) {
            $this->error('--limit must be a whole number from 1 to 40.');
            return self::FAILURE;
        }
        // Fail before writing anything: a --real run without a key must
        // not overwrite the last report with 40 "not configured" rows
        // that could be misread as a 0% model result.
        if ($this->option('real') && !config('pdf-translation.gemini_key')) {
            $this->error('GEMINI_API_KEY is not configured in this environment, so no real evaluation was run and no report was written. Set the key (never commit it) or use Admin -> Chat Evaluation on the deployed site, where the key already exists.');
            return self::FAILURE;
        }
        $report = $evaluator->run((bool)$this->option('real'), $limit);
        $disk = config('filesystems.disks.learning-content.bucket') ? 'learning-content' : 'local';
        Storage::disk($disk)->put('chat-evaluation/report.json', json_encode($report, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
        $this->info("{$report['mode']}: {$report['passed']}/{$report['total']} grounded-correct ({$report['grounded_correct_percent']}%), refusals {$report['refusals_correct']}/{$report['refusals_total']}, hallucination flags {$report['hallucination_flags']}");
        if (!$this->option('real')) $this->warn('Stub run validates harness only; real-model number needs --real with Gemini key.');
        if ($limit < 40) $this->warn("Partial run ({$limit} of 40 prompts): not comparable to a full 40-prompt result.");
        return self::SUCCESS;
    }
}
