<?php
namespace App\Jobs;

use App\Services\ChatEvaluationRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * One chunk (5 prompts) of an admin chat-evaluation run, on the existing
 * persistent pdf-extraction database queue whose worker already runs in
 * docker/entrypoint.sh (queue:work --timeout=180). Each job re-queues
 * the next chunk until the run finishes, so the run continues with the
 * admin page closed and survives web-process restarts; state is the
 * JSON file ChatEvaluationRunner persists after every prompt.
 */
class RunChatEvaluationChunk implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Well under the worker's 180s timeout and the connection's 240s retry_after. */
    public int $timeout = 150;

    public int $tries = 3;

    public function __construct(public string $runId)
    {
        $this->onConnection('pdf-extraction')->onQueue('pdf-extraction');
    }

    public function backoff(): array
    {
        return [30, 120];
    }

    public function middleware(): array
    {
        // One chunk of a run at a time. releaseAfter (not dontRelease):
        // the next chunk is dispatched from inside this job, so it may
        // be picked up before this job's lock is released — it must be
        // retried, not dropped, or the run would stall. A duplicate
        // that arrives after finishing no-ops in the runner.
        return [(new WithoutOverlapping('chat-evaluation-' . $this->runId))
            ->releaseAfter(10)->expireAfter(240)];
    }

    public function handle(ChatEvaluationRunner $runner): void
    {
        $status = $runner->advance($this->runId);
        if ($status === null || $status['finished'] || $status['failed']) return;
        self::dispatch($this->runId);
    }

    public function failed(?\Throwable $error): void
    {
        // Retries exhausted: record it on the run so the admin page can
        // show the failure and offer Resume instead of polling forever.
        app(ChatEvaluationRunner::class)->markFailed($this->runId, $error);
    }
}
