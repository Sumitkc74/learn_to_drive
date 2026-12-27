<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ChatEvaluator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Admin runner for the frozen chat evaluation. Queue is sync and Render
 * free has no shell, so a run advances in chunked AJAX steps (5 prompts
 * per request) with state on the private learning-content disk.
 * Dataset v1 (40 EN) or v2 (30 EN/NE + injection/citation); each
 * keeps its own latest report (report.json / report-v2.json) and
 * results are never blended.
 */
class ChatEvaluationController extends Controller
{
    private const CHUNK = 5;

    private function disk(): string
    {
        return config('filesystems.disks.learning-content.bucket') ? 'learning-content' : 'local';
    }

    private function readJson(string $path): ?array
    {
        $disk = Storage::disk($this->disk());
        if (!$disk->exists($path)) return null;
        $data = json_decode($disk->get($path), true);
        return is_array($data) ? $data : null;
    }

    private function writeJson(string $path, array $data): void
    {
        Storage::disk($this->disk())->put($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    private function reportPath(string $dataset): string
    {
        return $dataset === 'v2' ? 'chat-evaluation/report-v2.json' : 'chat-evaluation/report.json';
    }

    public function index(Request $request, ChatEvaluator $evaluator)
    {
        $dataset = $request->validate(['dataset' => ['nullable', 'in:v1,v2']])['dataset'] ?? 'v1';
        $total = count($evaluator->dataset($dataset));
        return view('admin.chat-evaluation', [
            'dataset' => $dataset,
            'report' => $this->readJson($this->reportPath($dataset)),
            'total' => $total,
            'model' => config('premium.chat_model'),
            'configured' => (bool) config('pdf-translation.gemini_key'),
            'caps' => config('ai-usage.features.chat_evaluation'),
            'resume' => $this->latestUnfinishedRun($dataset, $total),
        ]);
    }

    /** Latest run that stopped before finishing (e.g. session expired
     *  mid-run), so its saved progress can be resumed, not restarted. */
    private function latestUnfinishedRun(string $dataset, int $total): ?array
    {
        $disk = Storage::disk($this->disk());
        $best = null;
        foreach ($disk->files('chat-evaluation/runs') as $file) {
            $state = $this->readJson($file);
            // Runs started before dataset support have no key: they are v1.
            if (!$state || ($state['dataset'] ?? 'v1') !== $dataset
                || ($state['offset'] ?? 0) >= $total || ($state['offset'] ?? 0) === 0) continue;
            $state['updated'] = $disk->lastModified($file);
            if (!$best || $state['updated'] > $best['updated']) $best = $state;
        }
        return $best ? ['id' => $best['id'], 'mode' => $best['mode'], 'dataset' => $dataset,
            'done' => $best['offset'], 'total' => $total] : null;
    }

    /** Touch the session and hand back the current CSRF token, so a long
     *  chunked run never dies on a stale token. */
    public function keepalive(Request $request)
    {
        $request->session()->put('chat_evaluation_keepalive', now()->timestamp);
        return response()->json(['csrf' => csrf_token()]);
    }

    public function start(Request $request, ChatEvaluator $evaluator)
    {
        $validated = $request->validate([
            'mode' => ['required', 'in:real,stub'],
            'dataset' => ['nullable', 'in:v1,v2'],
        ]);
        $mode = $validated['mode'];
        $dataset = $validated['dataset'] ?? 'v1';
        if ($mode === 'real' && !config('pdf-translation.gemini_key')) {
            return response()->json(['message' => 'Gemini key is not configured on this server.'], 422);
        }
        $id = (string) Str::uuid();
        $state = ['id' => $id, 'mode' => $mode, 'dataset' => $dataset, 'offset' => 0, 'rows' => [],
            'started_at_nepal' => now('Asia/Kathmandu')->format('d M Y H:i') . ' Nepal time'];
        $this->writeJson("chat-evaluation/runs/$id.json", $state);
        return response()->json(['run_id' => $id, 'dataset' => $dataset,
            'total' => count($evaluator->dataset($dataset)), 'done' => 0]);
    }

    public function chunk(string $run, ChatEvaluator $evaluator)
    {
        abort_unless(Str::isUuid($run), 404);
        $path = "chat-evaluation/runs/$run.json";
        $state = $this->readJson($path);
        abort_if($state === null, 404);
        $version = ($state['dataset'] ?? 'v1') === 'v2' ? 'v2' : 'v1';
        $dataset = $evaluator->dataset($version);
        $real = $state['mode'] === 'real';
        foreach (array_slice($dataset, $state['offset'], self::CHUNK) as $item) {
            $state['rows'][] = $evaluator->evaluateItem($item, $real);
            $state['offset']++;
            // Persist after every prompt: a timeout, restart or expired
            // session mid-chunk loses at most the in-flight prompt.
            $this->writeJson($path, $state);
        }
        $done = $state['offset'] >= count($dataset);
        $report = null;
        if ($done) {
            $report = $evaluator->summarize($state['rows'], $real, $version)
                + ['started_at_nepal' => $state['started_at_nepal']];
            $this->writeJson($this->reportPath($version), $report);
            $archive = $version === 'v2' ? 'chat-evaluation/report-v2-' : 'chat-evaluation/report-';
            $this->writeJson($archive . now('Asia/Kathmandu')->format('Ymd-His') . "-$run.json", $report);
        }
        $this->writeJson($path, $state);
        return response()->json(['dataset' => $version, 'done_count' => $state['offset'], 'total' => count($dataset),
            'finished' => $done, 'report' => $report]);
    }
}
