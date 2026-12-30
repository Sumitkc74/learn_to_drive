<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data for the admin health page (Slice A, item 17): queue failed
 * jobs, recent structured errors, and external-service status.
 * Configuration presence alone never reads as healthy: a configured
 * service with a failure recorded in the last 24 hours (and, for
 * Gemini, no newer success — see AiHealth) is "Degraded". Booleans
 * and labels only — never secret values.
 */
class AdminHealthSnapshot
{
    public function __construct(private Monitoring $monitoring) {}

    public function snapshot(): array
    {
        return [
            'queue' => $this->queue(),
            'recent_errors' => $this->monitoring->recent('errors', 20),
            'recent_job_failures' => $this->monitoring->recent('jobs', 10),
            'external' => $this->external(),
            'system' => $this->safeSystemHealth(),
        ];
    }

    private function queue(): array
    {
        $failed = [];
        $failedCount = 0;
        if (Schema::hasTable('failed_jobs')) {
            $failedCount = DB::table('failed_jobs')->count();
            $failed = DB::table('failed_jobs')->latest('failed_at')->limit(10)->get()
                ->map(fn ($row) => [
                    'uuid' => $row->uuid,
                    'connection' => $row->connection,
                    'queue' => $row->queue,
                    'job' => $this->jobName($row->payload),
                    // First line only: full traces can embed payloads.
                    'exception' => mb_substr(strtok((string) $row->exception, "\n") ?: '', 0, 300),
                    'failed_at' => $row->failed_at,
                ])->all();
        }
        $pending = Schema::hasTable('jobs') ? DB::table('jobs')->count() : null;
        $pdfPending = Schema::hasTable('pdf_extraction_jobs')
            ? DB::table('pdf_extraction_jobs')->whereNull('reserved_at')->count() : null;

        return [
            'connection' => config('queue.default'),
            'failed_count' => $failedCount,
            'failed' => $failed,
            'pending' => $pending,
            'pdf_pending' => $pdfPending,
        ];
    }

    private function jobName(?string $payload): string
    {
        $decoded = json_decode((string) $payload, true);

        return is_array($decoded) && is_string($decoded['displayName'] ?? null)
            ? $decoded['displayName'] : 'Unknown job';
    }

    private function external(): array
    {
        $offer = app(PremiumOffer::class);
        $services = [
            ['name' => 'Gemini (study chat / translation)', 'configured' => (bool) config('pdf-translation.gemini_key'), 'key' => 'gemini'],
            ['name' => 'Khalti checkout', 'configured' => in_array('khalti', $offer->gateways(), true), 'key' => 'khalti'],
            ['name' => 'eSewa checkout', 'configured' => in_array('esewa', $offer->gateways(), true), 'key' => 'esewa'],
            ['name' => 'Manual Premium payment', 'configured' => $offer->manualAvailable(), 'key' => 'manual'],
            ['name' => 'Google sign-in', 'configured' => (bool) (config('services.google.client_id') && config('services.google.client_secret')), 'key' => 'google'],
            ['name' => 'Email (Resend)', 'configured' => (bool) config('services.resend.key'), 'key' => 'mail'],
            ['name' => 'Media/backup storage disk', 'configured' => (bool) config('filesystems.default'), 'key' => 'storage'],
        ];
        $failures = $this->monitoring->recent('external', 50);
        $ai = app(AiHealth::class)->status();
        foreach ($services as &$service) {
            $last = collect($failures)->first(
                fn ($entry) => ($entry['context']['service'] ?? null) === $service['key']
            );
            $service['last_failure_at'] = $last['datetime'] ?? null;
            $service['last_failure'] = $last
                ? mb_substr((string) \App\Support\AiFailureReason::scrub(
                    (string) ($last['context']['message'] ?? $last['message'] ?? '')), 0, 300)
                : null;
            // One status vocabulary everywhere: Not configured /
            // Degraded / Configured. Gemini uses AiHealth (recorded
            // calls + external failures, success recovers); other
            // services degrade on a failure inside the same window.
            if ($service['key'] === 'gemini') {
                $service['configured'] = $ai['configured'];
                $service['state'] = $ai['state'];
                $service['status'] = $ai['label'];
                $service['detail'] = $ai['detail'];
                $service['last_failure_at'] = $ai['last_failure_at'] ?? $service['last_failure_at'];
                $service['last_failure'] = $ai['last_failure'] ?? $service['last_failure'];
            } else {
                $recentFailure = false;
                if (! empty($service['last_failure_at'])) {
                    try {
                        $recentFailure = \Illuminate\Support\Carbon::parse($service['last_failure_at'])
                            ->gte(now()->subHours(AiHealth::WINDOW_HOURS));
                    } catch (\Throwable) {
                    }
                }
                $service['state'] = ! $service['configured'] ? 'not_configured'
                    : ($recentFailure ? 'degraded' : 'configured');
                $service['status'] = match ($service['state']) {
                    'not_configured' => 'Not configured',
                    'degraded' => 'Degraded — configured, recent failures',
                    default => 'Configured',
                };
                $service['detail'] = $service['state'] === 'degraded'
                    ? 'Configuration is present, but a failure was recorded in the last '.AiHealth::WINDOW_HOURS.' hours.'
                    : null;
            }
            unset($service['key']);
        }

        // Gemini entries show the plain-English category, not the
        // raw provider message; other services keep scrubbed detail.
        $recentFailures = array_map(function ($entry) {
            if (($entry['context']['service'] ?? null) === 'gemini'
                && ! empty($entry['context']['message'])) {
                $entry['context']['message'] = \App\Support\AiFailureReason::display(
                    (string) $entry['context']['message']);
            }

            return $entry;
        }, array_slice($failures, 0, 20));

        return ['services' => $services, 'recent_failures' => $recentFailures];
    }

    private function safeSystemHealth(): ?array
    {
        try {
            return app(AdminSystemHealth::class)->snapshot();
        } catch (\Throwable) {
            return null;
        }
    }
}
