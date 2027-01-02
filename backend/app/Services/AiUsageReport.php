<?php
namespace App\Services;

use App\Models\AiUsageLog;

/**
 * Aggregate latency / retry / token / cost reporting over the
 * existing ai_usage_logs rows. Read-only and quota-free: it only
 * summarises calls already made (no provider call, no prompt or
 * response text exists in the logs to leak).
 *
 * Cost is estimated ONLY from operator-configured prices
 * (config ai-usage.pricing: model => [input_usd_per_1m,
 * output_usd_per_1m], set via AI_PRICING_JSON). No price is ever
 * invented: with no pricing configured, estimated_cost_usd is null
 * and cost_coverage says how much of the token volume a price
 * covered, so a partial estimate is never read as a total.
 */
class AiUsageReport
{
    /**
     * @return array{days:int,since:string,feature:?string,totals:array,
     *   by_feature:array<int,array>,by_model:array<int,array>,by_day:array<int,array>}
     */
    public function report(int $days = 7, ?string $feature = null): array
    {
        $days = max(1, min(90, $days));
        $since = now('Asia/Kathmandu')->subDays($days - 1)->toDateString();
        $rows = AiUsageLog::whereDate('day', '>=', $since)
            ->when($feature, fn ($q) => $q->where('feature', $feature))
            ->select(['day', 'feature', 'provider', 'model', 'status', 'attempts',
                'prompt_tokens', 'completion_tokens', 'total_tokens', 'duration_ms'])
            ->orderBy('day')->get();

        return [
            'days' => $days,
            'since' => $since,
            'feature' => $feature,
            'totals' => $this->summarize($rows),
            'by_feature' => $rows->groupBy('feature')
                ->map(fn ($group, $name) => ['feature' => $name] + $this->summarize($group))
                ->values()->all(),
            'by_model' => $rows->groupBy(fn ($row) => ($row->provider ?? '').'|'.($row->model ?? ''))
                ->map(fn ($group) => [
                    'provider' => $group->first()->provider,
                    'model' => $group->first()->model,
                ] + $this->summarize($group))->values()->all(),
            'by_day' => $rows->groupBy(fn ($row) => $row->day?->toDateString())
                ->map(fn ($group, $day) => ['day' => $day] + $this->summarize($group))
                ->values()->all(),
        ];
    }

    private function summarize($rows): array
    {
        $byStatus = $rows->groupBy('status')->map->count();
        $success = (int) ($byStatus['success'] ?? 0);
        $failed = (int) ($byStatus['failed'] ?? 0);
        $finished = $success + $failed;

        // Latency of finished calls (pending/blocked never reached or
        // never finished at the provider, so they would skew it).
        $durations = $rows->whereIn('status', ['success', 'failed'])
            ->pluck('duration_ms')->filter(fn ($v) => $v !== null)
            ->map(fn ($v) => (int) $v)->sort()->values();
        $attempts = (int) $rows->sum(fn ($row) => max(1, (int) $row->attempts));
        $retries = (int) $rows->sum(fn ($row) => max(0, (int) $row->attempts - 1));
        $prompt = (int) $rows->sum('prompt_tokens');
        $completion = (int) $rows->sum('completion_tokens');
        $total = (int) $rows->sum('total_tokens');

        [$cost, $pricedRows, $tokenRows] = $this->estimateCost($rows);

        return [
            'calls' => $rows->count(),
            'success' => $success,
            'failed' => $failed,
            'blocked' => (int) ($byStatus['blocked'] ?? 0),
            'pending' => (int) ($byStatus['pending'] ?? 0),
            'success_rate' => $finished ? round($success / $finished, 4) : null,
            'latency_ms' => [
                'samples' => $durations->count(),
                'avg' => $durations->isEmpty() ? null : (int) round($durations->avg()),
                'p50' => $this->percentile($durations->all(), 50),
                'p95' => $this->percentile($durations->all(), 95),
                'p99' => $this->percentile($durations->all(), 99),
                'max' => $durations->isEmpty() ? null : $durations->max(),
            ],
            'provider_attempts' => $attempts,
            'retries' => $retries,
            'retry_rate' => $rows->isEmpty() ? null : round($retries / max(1, $attempts), 4),
            'prompt_tokens' => $prompt,
            'completion_tokens' => $completion,
            'total_tokens' => $total,
            'tokens_per_success' => $success ? (int) round($total / $success) : null,
            'estimated_cost_usd' => $cost,
            // Null whenever the cost itself is unknown or nothing
            // succeeded: a per-success figure from a partial
            // estimate is read with cost_coverage beside it.
            'estimated_cost_usd_per_success' => ($cost === null || $success === 0)
                ? null : round($cost / $success, 6),
            'cost_coverage' => $tokenRows ? round($pricedRows / $tokenRows, 4) : null,
        ];
    }

    /** Nearest-rank percentile of a sorted list; null when empty. */
    private function percentile(array $sorted, int $percent): ?int
    {
        if (!$sorted) return null;
        $rank = (int) ceil($percent / 100 * count($sorted));
        return $sorted[max(0, min(count($sorted) - 1, $rank - 1))];
    }

    /**
     * @return array{0:?float,1:int,2:int} estimated USD (null when no
     *   configured price covers any row), priced rows, rows with tokens
     */
    private function estimateCost($rows): array
    {
        $pricing = config('ai-usage.pricing', []);
        if (!is_array($pricing) || $pricing === []) {
            $tokenRows = $rows->filter(fn ($row) => $row->prompt_tokens !== null
                || $row->completion_tokens !== null)->count();
            return [null, 0, $tokenRows];
        }
        $cost = 0.0;
        $priced = 0;
        $tokenRows = 0;
        foreach ($rows as $row) {
            if ($row->prompt_tokens === null && $row->completion_tokens === null) continue;
            $tokenRows++;
            $price = $pricing[$row->model] ?? null;
            if (!is_array($price) || !isset($price[0], $price[1])
                || !is_numeric($price[0]) || !is_numeric($price[1])) continue;
            $priced++;
            $cost += ((int) $row->prompt_tokens) / 1_000_000 * (float) $price[0]
                + ((int) $row->completion_tokens) / 1_000_000 * (float) $price[1];
        }
        return [$priced ? round($cost, 6) : null, $priced, $tokenRows];
    }
}
