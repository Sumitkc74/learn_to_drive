<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\RunChatEvaluationChunk;
use App\Services\ChatEvaluationRunner;
use App\Services\ChatEvaluator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Admin page for the frozen chat evaluation. Runs execute as queued
 * background jobs (RunChatEvaluationChunk on the pdf-extraction
 * database queue, 5 prompts per job, self-re-queuing until done), so
 * the page can be closed mid-run; it only starts/resumes runs and
 * polls their status. State and reports live on the private
 * learning-content disk via ChatEvaluationRunner. Dataset v1 (40 EN)
 * or v2 (30 EN/NE + injection/citation); each keeps its own latest
 * report (report.json / report-v2.json) and results are never blended.
 */
class ChatEvaluationController extends Controller
{
    public function index(Request $request, ChatEvaluator $evaluator, ChatEvaluationRunner $runner)
    {
        $validated = $request->validate([
            'dataset' => ['nullable', 'in:v1,v2,v3,v4'],
            'result' => ['nullable', 'in:all,pass,fail,hallucination'],
            'type' => ['nullable', 'string', 'max:60'],
            'language' => ['nullable', 'in:en,ne'],
            'q' => ['nullable', 'string', 'max:100'],
            'history' => ['nullable', 'string', 'max:120'],
        ]);
        $dataset = $validated['dataset'] ?? 'v1';
        $total = count($evaluator->dataset($dataset));
        $history = $this->history($dataset, $runner);
        $selectedHistory = $validated['history'] ?? null;
        if ($selectedHistory !== null) {
            // Whitelist: only an archived report of this dataset that
            // the history listing itself found — never a raw path.
            abort_unless(collect($history)->contains('file', $selectedHistory), 404);
            $report = $runner->readJson('chat-evaluation/'.$selectedHistory);
            abort_if($report === null, 404);
        } else {
            $report = $runner->readJson($runner->reportPath($dataset));
        }
        $filters = [
            'result' => $validated['result'] ?? 'all',
            'type' => $validated['type'] ?? '',
            'language' => $validated['language'] ?? '',
            'q' => trim((string) ($validated['q'] ?? '')),
        ];
        $types = $report
            ? collect($report['rows'] ?? [])->pluck('type')->filter()->unique()->sort()->values()->all()
            : [];
        if ($report) {
            $report['all_rows_count'] = count($report['rows'] ?? []);
            $report['rows'] = $this->filterRows($report['rows'] ?? [], $filters);
        }
        return view('admin.chat-evaluation', [
            'dataset' => $dataset,
            'report' => $report,
            'total' => $total,
            'model' => config('premium.chat_model'),
            'configured' => (bool) config('pdf-translation.gemini_key'),
            'ai' => app(\App\Services\AiHealth::class)->status(),
            'caps' => config('ai-usage.features.chat_evaluation'),
            // In-progress background run (page polls it on load), else a
            // stopped/failed run whose saved progress can be resumed.
            'active' => $runner->latestRun($dataset, ['queued', 'running']),
            'resume' => $runner->latestRun($dataset, ['stopped', 'failed']),
            'history' => $history,
            'selectedHistory' => $selectedHistory,
            // Recorded v2 results by method (config/chat-evaluation.php),
            // shown next to — never blended with — the live report.
            'historicalV2' => $dataset === 'v2'
                ? config('chat-evaluation.historical_v2_reconciliation') : null,
            'filters' => $filters,
            'types' => $types,
        ]);
    }

    /** Row filter for the report table; headline counts never change. */
    private function filterRows(array $rows, array $filters): array
    {
        return array_values(array_filter($rows, function ($row) use ($filters) {
            if ($filters['result'] === 'pass' && empty($row['pass'])) return false;
            if ($filters['result'] === 'fail' && !empty($row['pass'])) return false;
            if ($filters['result'] === 'hallucination' && empty($row['hallucination'])) return false;
            if ($filters['type'] !== '' && ($row['type'] ?? null) !== $filters['type']) return false;
            if ($filters['language'] !== '' && ($row['language'] ?? 'en') !== $filters['language']) return false;
            if ($filters['q'] !== '') {
                $haystack = mb_strtolower(($row['id'] ?? '').' '.($row['prompt'] ?? '').' '.($row['answer'] ?? '').' '.($row['error'] ?? ''));
                if (!str_contains($haystack, mb_strtolower($filters['q']))) return false;
            }
            return true;
        }));
    }

    /**
     * Archived reports for this dataset, newest first (max 20 shown).
     * Admin runs archive every finished report; CLI runs only
     * overwrite the latest report, so they never appear here.
     */
    private function history(string $dataset, ChatEvaluationRunner $runner): array
    {
        $disk = Storage::disk($runner->disk());
        $pattern = $dataset === 'v1'
            ? '/^report-\d{8}-\d{6}-[0-9a-f-]{36}\.json$/'
            : '/^report-'.$dataset.'-\d{8}-\d{6}-[0-9a-f-]{36}\.json$/';
        $items = [];
        // Filenames embed Ymd-His: newest first without reading
        // every archived report (remote disk) to show 20.
        $files = array_filter($disk->files('chat-evaluation'), fn ($f) => preg_match($pattern, basename($f)));
        rsort($files);
        foreach ($files as $file) {
            $name = basename($file);
            if (!preg_match($pattern, $name)) continue;
            $data = $runner->readJson($file);
            if (!$data) continue;
            $items[] = [
                'file' => $name,
                'mode' => $data['mode'] ?? '—',
                'model' => $data['model'] ?? '—',
                'passed' => $data['passed'] ?? null,
                'total' => $data['total'] ?? null,
                'percent' => $data['grounded_correct_percent'] ?? null,
                'finished_at_nepal' => $data['finished_at_nepal'] ?? null,
                'modified' => $disk->lastModified($file),
            ];
            if (count($items) >= 20) break;
        }
        return $items;
    }

    /** Hand back the current CSRF token so Start/Resume can recover
     *  from a stale token (419) without a page reload. */
    public function keepalive(Request $request)
    {
        $request->session()->put('chat_evaluation_keepalive', now()->timestamp);
        return response()->json(['csrf' => csrf_token()]);
    }

    /**
     * Queue a background run and return immediately; the page polls
     * status and may be closed — the job chain keeps going. One active
     * run per dataset: a second start gets 409 with the active run so
     * the page polls that instead of double-spending Gemini quota.
     * Demo admins never reach here: DemoReadOnly blocks web POSTs.
     */
    public function start(Request $request, ChatEvaluationRunner $runner)
    {
        $validated = $request->validate([
            'mode' => ['required', 'in:real,stub'],
            'dataset' => ['nullable', 'in:v1,v2,v3,v4'],
        ]);
        $mode = $validated['mode'];
        $dataset = $validated['dataset'] ?? 'v1';
        if ($mode === 'real' && !config('pdf-translation.gemini_key')) {
            return response()->json(['message' => 'Gemini key is not configured on this server.'], 422);
        }
        if ($active = $runner->latestRun($dataset, ['queued', 'running'])) {
            return response()->json($active + [
                'message' => "A $dataset evaluation is already running in the background.",
            ], 409);
        }
        $state = $runner->createRun($mode, $dataset);
        return $this->dispatchRun($runner, $state);
    }

    /**
     * Re-queue a stopped/failed run from its saved progress. Also safe
     * on a queued/running run (the job's WithoutOverlapping lock and
     * the runner's finished no-op make duplicates harmless), which is
     * the recovery path if a worker died mid-chain.
     */
    public function resume(string $run, ChatEvaluationRunner $runner)
    {
        $state = $runner->state($run);
        abort_if($state === null, 404);
        if ($runner->statusOf($state) === 'finished') {
            return response()->json($runner->statusPayload($state));
        }
        if ($state['mode'] === 'real' && !config('pdf-translation.gemini_key')) {
            return response()->json(['message' => 'Gemini key is not configured on this server.'], 422);
        }
        return $this->dispatchRun($runner, $runner->requeue($run));
    }

    /** Polling endpoint: done/total plus finished/failed for the UI. */
    public function status(string $run, ChatEvaluationRunner $runner)
    {
        $state = $runner->state($run);
        abort_if($state === null, 404);
        return response()->json($runner->statusPayload($state));
    }

    private function dispatchRun(ChatEvaluationRunner $runner, array $state)
    {
        try {
            RunChatEvaluationChunk::dispatch($state['id']);
        } catch (\Throwable $e) {
            $runner->markFailed($state['id'], $e);
            return response()->json([
                'message' => 'The run could not be queued. Please try again.',
            ] + $runner->statusPayload($runner->state($state['id'])), 503);
        }
        return response()->json($runner->statusPayload($state));
    }
}
