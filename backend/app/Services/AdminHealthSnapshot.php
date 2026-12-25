<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Data for the admin health page (Slice A, item 17): queue failed
 * jobs, recent structured errors, and external-service status derived
 * from configuration presence (booleans only — never secret values)
 * plus the last recorded external failure per service.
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
        foreach ($services as &$service) {
            $last = collect($failures)->first(
                fn ($entry) => ($entry['context']['service'] ?? null) === $service['key']
            );
            $service['last_failure_at'] = $last['datetime'] ?? null;
            $service['last_failure'] = $last
                ? mb_substr((string) ($last['context']['message'] ?? $last['message'] ?? ''), 0, 300)
                : null;
            unset($service['key']);
        }

        return ['services' => $services, 'recent_failures' => array_slice($failures, 0, 20)];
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
