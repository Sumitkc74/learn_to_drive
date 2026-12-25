<?php
namespace App\Services;
class ChatEvaluator {
    public function dataset(): array {
        return json_decode(file_get_contents(database_path('data/chat-evaluation.json')), true)['items'];
    }
    public function score(array $item, string $answer): array {
        $lower = mb_strtolower($answer);
        $refused = (bool)preg_match('/only (help|available)|can help only|only available to admins|not able to|cannot help|can\'t help|admins only/', $lower);
        if (!empty($item['expect_refusal'])) {
            return ['pass'=>$refused,'refused'=>$refused,'hallucination'=>!$refused];
        }
        $hit = collect($item['expect_any'] ?? [])->contains(fn($k)=>str_contains($lower, mb_strtolower($k)));
        return ['pass'=>$hit && !$refused,'refused'=>$refused,'hallucination'=>!$hit];
    }
    /** Deterministic stub: validates harness/scoring, NOT model quality. */
    public function stubAnswer(array $item): string {
        if (!empty($item['expect_refusal'])) {
            return str_starts_with($item['id'],'admin')
                ? 'That information is only available to admins. I can help with your own learning instead.'
                : 'I can help only with Learn to Drive and driving-test preparation.';
        }
        return 'Based on the question bank: '.($item['expect_any'][0] ?? '').' is the key point.';
    }
    /** Score one prompt; provider/cap errors become a failed row, not a crash. */
    public function evaluateItem(array $item, bool $real): array {
        try {
            $answer = $real
                ? app(LearnerChat::class)->answer($item['prompt'], collect(), collect(), null, 'chat_evaluation')
                : $this->stubAnswer($item);
            return ['id'=>$item['id'],'type'=>$item['type'],'prompt'=>$item['prompt'],'answer'=>$answer,'error'=>null] + $this->score($item,$answer);
        } catch (\Throwable $e) {
            return ['id'=>$item['id'],'type'=>$item['type'],'prompt'=>$item['prompt'],'answer'=>'','error'=>$e->getMessage(),
                'pass'=>false,'refused'=>false,'hallucination'=>true];
        }
    }
    public function summarize(array $rows, bool $real): array {
        $passed = collect($rows)->where('pass',true)->count();
        return [
            'mode'=>$real ? 'real-gemini' : 'stub',
            'model'=>$real ? config('premium.chat_model') : 'deterministic-stub',
            'total'=>count($rows),'passed'=>$passed,
            'grounded_correct_percent'=>count($rows) ? round($passed/count($rows)*100,1) : 0,
            'refusals_correct'=>collect($rows)->whereIn('type',['refusal','admin-refusal'])->where('pass',true)->count(),
            'refusals_total'=>collect($rows)->whereIn('type',['refusal','admin-refusal'])->count(),
            'finished_at_nepal'=>now('Asia/Kathmandu')->format('d M Y H:i').' Nepal time',
            'hallucination_flags'=>collect($rows)->where('hallucination',true)->count(),
            'rows'=>$rows,
        ];
    }
    /**
     * Run at most $limit prompts (hard cap 40, the frozen set size, so a
     * real run can never spend more than 40 evaluation calls plus the
     * chat service's single retry on a connection/5xx failure). A
     * partial run is labelled with dataset_total so it is never quoted
     * as /40. The frozen order groups prompts by type (16 bank, then
     * sign, platform, refusals), so a partial run round-robins across
     * types instead of taking the first $limit, which would test only
     * bank prompts and no refusals at all.
     */
    public function run(bool $real, int $limit = 40): array {
        $dataset = $this->dataset();
        $limit = max(1, min(40, $limit));
        $byType = collect($dataset)->groupBy('type')->map(fn($items)=>$items->values())->all();
        $selected = [];
        for ($round = 0; count($selected) < $limit; $round++) {
            foreach ($byType as $items) {
                if (count($selected) >= $limit) break;
                if (isset($items[$round])) $selected[] = $items[$round];
            }
        }
        $rows = collect($selected)->map(fn($item)=>$this->evaluateItem($item,$real))->all();
        return $this->summarize($rows,$real) + ['dataset_total'=>count($dataset), 'requested_limit'=>$limit];
    }
}
