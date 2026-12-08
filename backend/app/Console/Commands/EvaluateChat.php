<?php
namespace App\Console\Commands;
use App\Services\ChatEvaluator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
class EvaluateChat extends Command {
    protected $signature = 'chat:evaluate {--real : Call real Gemini (needs key, counts toward AI caps)}';
    protected $description = 'Run frozen chat evaluation set (stub by default)';
    public function handle(ChatEvaluator $evaluator): int {
        $report = $evaluator->run((bool)$this->option('real'));
        $disk = config('filesystems.disks.learning-content.bucket') ? 'learning-content' : 'local';
        Storage::disk($disk)->put('chat-evaluation/report.json', json_encode($report, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
        $this->info("{$report['mode']}: {$report['passed']}/{$report['total']} grounded-correct ({$report['grounded_correct_percent']}%), refusals {$report['refusals_correct']}/{$report['refusals_total']}, hallucination flags {$report['hallucination_flags']}");
        if (!$this->option('real')) $this->warn('Stub run validates harness only; real-model number needs --real with Gemini key.');
        return self::SUCCESS;
    }
}
