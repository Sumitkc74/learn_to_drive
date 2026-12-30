<?php

namespace App\Services;

use App\Models\AiUsageLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Single source of truth for "is AI healthy?" on admin surfaces
 * (Health page, Settings, Chat Evaluation).
 *
 * Configuration presence alone is not health: a configured Gemini key
 * whose recent calls are failing is "Degraded", not "Configured".
 * The evidence is recorded calls, never a live probe — probing would
 * spend Gemini quota on every page load.
 *
 * Rule (24-hour window):
 * - no key                       -> Not configured
 * - latest completed Gemini call in the window failed, or a recorded
 *   external Gemini failure is newer than the latest success
 *                                -> Degraded
 * - otherwise (a success is the latest evidence, or no calls at all)
 *                                -> Configured
 *
 * Cap-blocked attempts (status=blocked) are not provider failures and
 * never degrade health. A success after a failure recovers the status
 * immediately; the failure stays visible in the detail line.
 */
class AiHealth
{
    public const WINDOW_HOURS = 24;

    public function __construct(private Monitoring $monitoring) {}

    /**
     * @return array{configured:bool,state:string,label:string,detail:string,
     *     failures_24h:int,successes_24h:int,last_failure_at:?string,
     *     last_failure:?string,last_success_at:?string}
     */
    public function status(): array
    {
        $configured = (bool) config('pdf-translation.gemini_key');
        $since = now()->subHours(self::WINDOW_HOURS);

        $failures = 0;
        $successes = 0;
        $lastFailureAt = null;
        $lastFailure = null;
        $lastSuccessAt = null;

        if (Schema::hasTable('ai_usage_logs')) {
            $window = AiUsageLog::where('provider', 'gemini')
                ->where('updated_at', '>=', $since);
            $failures = (clone $window)->where('status', 'failed')->count();
            $successes = (clone $window)->where('status', 'success')->count();

            $lastFailed = AiUsageLog::where('provider', 'gemini')->where('status', 'failed')
                ->latest('updated_at')->latest('id')->first();
            if ($lastFailed) {
                $lastFailureAt = $lastFailed->updated_at;
                // Category sentence only; historical raw provider
                // messages are reclassified, never shown as-is.
                $lastFailure = \App\Support\AiFailureReason::display($lastFailed->error);
            }
            $lastSuccessAt = AiUsageLog::where('provider', 'gemini')->where('status', 'success')
                ->latest('updated_at')->latest('id')->value('updated_at');
            $lastSuccessAt = $lastSuccessAt ? Carbon::parse($lastSuccessAt) : null;
        }

        // External-channel Gemini failures (e.g. premium chat) count as
        // failure evidence too, so Health never disagrees with the
        // recent-external-failures table on the same page.
        foreach ($this->monitoring->recent('external', 50) as $entry) {
            if (($entry['context']['service'] ?? null) !== 'gemini' || empty($entry['datetime'])) {
                continue;
            }
            try {
                $at = Carbon::parse($entry['datetime']);
            } catch (\Throwable) {
                continue;
            }
            if ($at->lt($since)) {
                continue;
            }
            if ($lastFailureAt === null || $at->gt($lastFailureAt)) {
                $lastFailureAt = $at;
                $lastFailure = ! empty($entry['context']['message'])
                    ? \App\Support\AiFailureReason::display((string) $entry['context']['message'])
                    : $lastFailure;
            }
            break; // recent() is newest first; first Gemini entry is latest
        }

        $degraded = $configured
            && $lastFailureAt !== null
            && $lastFailureAt->gte($since)
            && ($lastSuccessAt === null || $lastFailureAt->gt($lastSuccessAt));

        if (! $configured) {
            $state = 'not_configured';
            $label = 'Not configured';
            $detail = 'No Gemini API key is set, so AI screening and the study chatbot cannot run.';
        } elseif ($degraded) {
            $state = 'degraded';
            $label = 'Degraded — configured, recent failures';
            $detail = sprintf(
                '%d failed and %d successful recorded Gemini call(s) in the last %d hours, and the newest failure evidence is after the last success. Configuration is present, but AI calls are failing.',
                $failures, $successes, self::WINDOW_HOURS
            );
        } else {
            $state = 'configured';
            $label = 'Configured';
            $detail = $successes > 0
                ? sprintf('%d successful Gemini call(s) in the last %d hours and no newer failure.', $successes, self::WINDOW_HOURS)
                : sprintf('Key is set; no completed Gemini calls recorded in the last %d hours, so reachability is unproven (no live probe is made).', self::WINDOW_HOURS);
        }

        return [
            'configured' => $configured,
            'state' => $state,
            'label' => $label,
            'detail' => $detail,
            'failures_24h' => $failures,
            'successes_24h' => $successes,
            'last_failure_at' => $lastFailureAt?->toIso8601String(),
            'last_failure' => $lastFailure,
            'last_success_at' => $lastSuccessAt?->toIso8601String(),
        ];
    }
}
