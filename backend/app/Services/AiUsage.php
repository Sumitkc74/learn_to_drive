<?php
namespace App\Services;

use App\Models\{AiUsageLog,User};
use Illuminate\Support\Facades\Cache;

/**
 * Central AI usage monitoring + misuse caps.
 *
 * Every provider call opens a pending row before the HTTP request and
 * closes it success/failed afterwards. Caps count pending + success
 * rows for the Nepal calendar day, so parallel requests cannot bypass
 * a cap and a failed provider call never burns allowance. Blocked
 * attempts are logged (status=blocked) for admin visibility but do
 * not count toward caps. No prompt/response text is stored.
 */
class AiUsage
{
    public function day(): string
    {
        return now('Asia/Kathmandu')->toDateString();
    }

    public function begin(string $feature, ?int $userId, string $provider, ?string $model, int $inputChars = 0): AiUsageLog
    {
        $day = $this->day();
        $limits = config("ai-usage.features.$feature", []);
        // Serialize check+insert per feature/day so concurrent requests
        // cannot both pass the same cap slot.
        $lock = Cache::lock("ai-usage:$feature:$day", 10);
        $lock->block(5);
        try {
            $counted = fn () => AiUsageLog::whereDate('day', $day)->where('feature', $feature)
                ->whereIn('status', ['pending', 'success']);
            $blocked = null;
            $global = $limits['global_daily'] ?? null;
            if ($global !== null && $counted()->count() >= max(0, (int) $global)) {
                $blocked = 'Daily AI limit reached for this feature. Try again tomorrow (Nepal time).';
            }
            $actor = $userId !== null ? User::find($userId) : null;
            $isDemo = (bool) ($actor?->is_demo ?? false);
            if ($feature === 'learner_chat' && $isDemo) {
                $allDemo = (int) config('demo.ai_all_demos_daily', 50);
                if ($counted()->where('is_demo', true)->count() >= max(0,$allDemo)) {
                    $blocked = 'The demo AI limit for today has been reached. Try again tomorrow (Nepal time).';
                } elseif ($actor?->demo_session_id) {
                    $perSession = (int) config('demo.ai_per_session_daily', 5);
                    if ($counted()->where('demo_session_id', $actor->demo_session_id)->count() >= max(0,$perSession)) {
                        $blocked = 'You have reached the demo AI limit for this visit. Try again tomorrow (Nepal time).';
                    }
                }
            }
            $perUser = $limits['per_user_daily'] ?? null;
            if ($blocked === null && $perUser !== null && $userId !== null
                && $counted()->where('user_id', $userId)->count() >= max(0, (int) $perUser)) {
                $blocked = 'You have reached today’s AI limit. Try again tomorrow (Nepal time).';
            }
            $log = AiUsageLog::create([
                'day' => $day, 'feature' => $feature, 'user_id' => $userId,
                'provider' => $provider, 'model' => $model,
                'status' => $blocked ? 'blocked' : 'pending',
                'input_chars' => max(0, $inputChars), 'is_demo' => $isDemo ?? false, 'demo_session_id' => $actor?->demo_session_id ?? null,
                'error' => $blocked,
            ]);
            if ($blocked) {
                throw new AiUsageLimitException($blocked);
            }
            return $log;
        } finally {
            $lock->release();
        }
    }

    public function finish(AiUsageLog $log, bool $success, ?array $tokens = null, ?int $durationMs = null, ?string $error = null, int $attempts = 1): void
    {
        $log->update([
            'status' => $success ? 'success' : 'failed',
            'attempts' => max(1, $attempts),
            'prompt_tokens' => $tokens['prompt'] ?? null,
            'completion_tokens' => $tokens['completion'] ?? null,
            'total_tokens' => $tokens['total'] ?? null,
            'duration_ms' => $durationMs,
            // Store only the plain-English category, never the raw
            // provider message (it can embed emails/keys/tokens).
            'error' => $error ? \App\Support\AiFailureReason::fromMessage($error) : null,
        ]);
    }

    /** Gemini usageMetadata -> token array (nulls when absent). */
    public static function geminiTokens($response): array
    {
        $int = fn ($v) => is_int($v) && $v >= 0 ? $v : null;
        return [
            'prompt' => $int($response->json('usageMetadata.promptTokenCount')),
            'completion' => $int($response->json('usageMetadata.candidatesTokenCount')),
            'total' => $int($response->json('usageMetadata.totalTokenCount')),
        ];
    }
}
