<?php
namespace App\Console\Commands;

use App\Services\AiUsageReport;
use Illuminate\Console\Command;

/** Read-only aggregate over ai_usage_logs; spends no AI quota. */
class AiUsageReportCommand extends Command
{
    protected $signature = 'ai:usage-report {--days=7 : Nepal-calendar days to include (1-90)} {--feature= : Only this feature} {--json : Output JSON}';
    protected $description = 'Aggregate AI latency, retries, tokens and estimated cost from existing usage logs';

    public function handle(AiUsageReport $report): int
    {
        $data = $report->report((int) $this->option('days'), $this->option('feature') ?: null);
        if ($this->option('json')) {
            $this->line(json_encode($data, JSON_PRETTY_PRINT));
            return self::SUCCESS;
        }
        $t = $data['totals'];
        $this->info("AI usage, last {$data['days']} day(s) since {$data['since']} (Nepal time)"
            .($data['feature'] ? ", feature {$data['feature']}" : ''));
        $this->table(['Metric', 'Value'], [
            ['Calls (success/failed/blocked/pending)', "{$t['calls']} ({$t['success']}/{$t['failed']}/{$t['blocked']}/{$t['pending']})"],
            ['Success rate', $t['success_rate'] === null ? 'n/a' : $t['success_rate']],
            ['Latency ms avg/p50/p95/p99/max', implode('/', array_map(fn ($v) => $v ?? 'n/a',
                [$t['latency_ms']['avg'], $t['latency_ms']['p50'], $t['latency_ms']['p95'], $t['latency_ms']['p99'], $t['latency_ms']['max']]))],
            ['Provider attempts / retries (retry rate)', "{$t['provider_attempts']} / {$t['retries']}"
                .' ('.($t['retry_rate'] === null ? 'n/a' : $t['retry_rate']).')'],
            ['Tokens prompt/completion/total', "{$t['prompt_tokens']}/{$t['completion_tokens']}/{$t['total_tokens']}"],
            ['Estimated cost USD (per success, coverage)', $t['estimated_cost_usd'] === null
                ? 'unknown (no AI_PRICING_JSON configured)'
                : $t['estimated_cost_usd'].' ('.($t['estimated_cost_usd_per_success'] ?? 'n/a')
                    .', coverage '.($t['cost_coverage'] ?? 'n/a').')'],
        ]);
        return self::SUCCESS;
    }
}
