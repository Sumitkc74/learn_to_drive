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
    public function run(bool $real): array {
        $rows = [];
        foreach ($this->dataset() as $item) {
            $answer = $real
                ? app(LearnerChat::class)->answer($item['prompt'], collect(), collect())
                : $this->stubAnswer($item);
            $rows[] = ['id'=>$item['id'],'type'=>$item['type'],'answer'=>$answer] + $this->score($item,$answer);
        }
        $passed = collect($rows)->where('pass',true)->count();
        return [
            'mode'=>$real ? 'real-gemini' : 'stub',
            'model'=>$real ? config('premium.chat_model') : 'deterministic-stub',
            'total'=>count($rows),'passed'=>$passed,
            'grounded_correct_percent'=>round($passed/count($rows)*100,1),
            'refusals_correct'=>collect($rows)->whereIn('type',['refusal','admin-refusal'])->where('pass',true)->count(),
            'refusals_total'=>collect($rows)->whereIn('type',['refusal','admin-refusal'])->count(),
            'hallucination_flags'=>collect($rows)->where('hallucination',true)->count(),
            'rows'=>$rows,
        ];
    }
}
