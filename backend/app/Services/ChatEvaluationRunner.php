<?php
namespace App\Services;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Shared state machine for admin chat-evaluation runs.
 *
 * A run's state is one JSON file on the private learning-content disk
 * (local disk in dev). The queued job (RunChatEvaluationChunk) advances
 * it CHUNK prompts at a time; the admin controller only creates,
 * resumes and reports on runs. Keeping the advance/finalise logic here
 * means the job and any future CLI/admin caller share one definition of
 * progress, report writing and archiving.
 *
 * Status lifecycle: queued -> running -> finished | failed. Runs saved
 * before background jobs existed have no status key; they are reported
 * as "stopped" (resumable) unless every prompt is already done.
 */
class ChatEvaluationRunner
{
    /** Prompts per queued job: 5 real Gemini calls stay well inside the
     *  worker's 180s timeout even with one provider retry each. */
    public const CHUNK = 5;

    public function __construct(private ChatEvaluator $evaluator)
    {
    }

    public function disk(): string
    {
        return config('filesystems.disks.learning-content.bucket') ? 'learning-content' : 'local';
    }

    public function readJson(string $path): ?array
    {
        $disk = Storage::disk($this->disk());
        if (!$disk->exists($path)) return null;
        $data = json_decode($disk->get($path), true);
        return is_array($data) ? $data : null;
    }

    public function writeJson(string $path, array $data): void
    {
        Storage::disk($this->disk())->put($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    public function reportPath(string $dataset): string
    {
        return $dataset === 'v1' ? 'chat-evaluation/report.json' : 'chat-evaluation/report-'.$dataset.'.json';
    }

    private function runPath(string $runId): string
    {
        return "chat-evaluation/runs/$runId.json";
    }

    /** Create a queued run and return its state (dispatch is the caller's job). */
    public function createRun(string $mode, string $dataset): array
    {
        $state = [
            'id' => (string) Str::uuid(),
            'mode' => $mode,
            'dataset' => $dataset,
            'status' => 'queued',
            'error' => null,
            'offset' => 0,
            'total' => count($this->evaluator->dataset($dataset)),
            'rows' => [],
            'started_at_nepal' => now('Asia/Kathmandu')->format('d M Y H:i') . ' Nepal time',
            'updated_at' => now()->timestamp,
        ];
        $this->writeJson($this->runPath($state['id']), $state);
        return $state;
    }

    public function state(string $runId): ?array
    {
        return Str::isUuid($runId) ? $this->readJson($this->runPath($runId)) : null;
    }

    /** Effective status, deriving one for pre-background-job state files. */
    public function statusOf(array $state): string
    {
        if (!empty($state['status'])) return $state['status'];
        $total = $state['total'] ?? count($this->evaluator->dataset(in_array($state['dataset'] ?? 'v1', ['v2','v3','v4'], true) ? $state['dataset'] : 'v1'));
        return ($state['offset'] ?? 0) >= $total ? 'finished' : 'stopped';
    }

    /** Polling payload shared by start/resume/status responses. */
    public function statusPayload(array $state): array
    {
        $dataset = in_array($state['dataset'] ?? 'v1', ['v2','v3','v4'], true) ? $state['dataset'] : 'v1';
        $total = $state['total'] ?? count($this->evaluator->dataset($dataset));
        $status = $this->statusOf($state);
        return [
            'run_id' => $state['id'],
            'dataset' => $dataset,
            'mode' => $state['mode'],
            'status' => $status,
            'done' => min($state['offset'] ?? 0, $total),
            'total' => $total,
            'finished' => $status === 'finished',
            'failed' => $status === 'failed',
            'error' => $state['error'] ?? null,
        ];
    }

    /**
     * Advance one chunk and persist after every prompt, so a worker
     * timeout, restart or retry loses at most the in-flight prompt.
     * Finished runs are a no-op, which makes duplicate or re-queued
     * jobs harmless. Returns the status payload after the chunk.
     */
    public function advance(string $runId): ?array
    {
        $state = $this->state($runId);
        if ($state === null) return null;
        if ($this->statusOf($state) === 'finished') return $this->statusPayload($state);

        $dataset = in_array($state['dataset'] ?? 'v1', ['v2','v3','v4'], true) ? $state['dataset'] : 'v1';
        $items = $this->evaluator->dataset($dataset);
        $real = $state['mode'] === 'real';
        $state['dataset'] = $dataset;
        $state['total'] = count($items);
        $state['status'] = 'running';
        $state['error'] = null;
        $this->persist($state);

        foreach (array_slice($items, $state['offset'], self::CHUNK) as $item) {
            $state['rows'][] = $this->evaluator->evaluateItem($item, $real);
            $state['offset']++;
            $this->persist($state);
        }

        if ($state['offset'] >= count($items)) {
            $report = $this->evaluator->summarize($state['rows'], $real, $dataset)
                + ['started_at_nepal' => $state['started_at_nepal']];
            $this->writeJson($this->reportPath($dataset), $report);
            $archive = $dataset === 'v1' ? 'chat-evaluation/report-' : 'chat-evaluation/report-'.$dataset.'-';
            $this->writeJson($archive . now('Asia/Kathmandu')->format('Ymd-His') . "-$runId.json", $report);
            $state['status'] = 'finished';
            $this->persist($state);
        }
        return $this->statusPayload($state);
    }

    /** Mark a run failed (job exhausted retries); finished runs stay finished. */
    public function markFailed(string $runId, ?\Throwable $error): void
    {
        $state = $this->state($runId);
        if ($state === null || $this->statusOf($state) === 'finished') return;
        $state['status'] = 'failed';
        // Admin-only job detail, scrubbed of emails/keys/tokens.
        $state['error'] = $error ? \App\Support\AiFailureReason::scrub(Str::limit($error->getMessage(), 300)) : 'The background job failed.';
        $this->persist($state);
    }

    /** Reset a stopped/failed (or stuck) run to queued for re-dispatch. */
    public function requeue(string $runId): ?array
    {
        $state = $this->state($runId);
        if ($state === null) return null;
        if ($this->statusOf($state) !== 'finished') {
            $state['status'] = 'queued';
            $state['error'] = null;
            $this->persist($state);
        }
        return $state;
    }

    /**
     * Latest run for a dataset in one of $statuses, newest state file
     * first, or null. Used for the in-progress banner, the resume offer
     * and the one-active-run-per-dataset guard on start.
     */
    public function latestRun(string $dataset, array $statuses): ?array
    {
        $disk = Storage::disk($this->disk());
        $best = null;
        foreach ($disk->files('chat-evaluation/runs') as $file) {
            $state = $this->readJson($file);
            if (!$state || ($state['dataset'] ?? 'v1') !== $dataset) continue;
            if (!in_array($this->statusOf($state), $statuses, true)) continue;
            $state['updated'] = $disk->lastModified($file);
            if (!$best || $state['updated'] > $best['updated']) $best = $state;
        }
        return $best ? $this->statusPayload($best) : null;
    }

    private function persist(array $state): void
    {
        $state['updated_at'] = now()->timestamp;
        $this->writeJson($this->runPath($state['id']), $state);
    }
}
