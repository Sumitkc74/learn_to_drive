<?php

namespace App\Http\Controllers\Learner;

use App\Http\Controllers\Controller;
use App\Models\Notice;
use App\Models\Question;
use App\Models\TrafficSign;
use Illuminate\Http\Request;

/**
 * Downloadable offline learning pack (Sumit, Dec 23 2026).
 * Public content only: published questions, traffic signs and
 * notices. No personal or signed-in data ever enters the pack, so
 * guests and signed-in learners get the same file and the service
 * worker may cache it safely.
 */
class OfflinePackController extends Controller
{
    public function json(Request $request)
    {
        return response()->json($this->pack())
            ->header('Content-Disposition', 'attachment; filename="learn-to-drive-offline-pack.json"');
    }

    public function html(Request $request)
    {
        $pack = $this->pack();
        $json = json_encode($pack, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
        $title = __('Learn to Drive offline pack');
        $note = __('Downloaded study pack. Works without internet: open this file in any browser.');
        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<title>'.e($title).'</title><style>body{font-family:system-ui,sans-serif;max-width:720px;margin:24px auto;padding:0 16px;line-height:1.5}'
            .'button{display:block;width:100%;text-align:left;margin:6px 0;padding:10px;border:1px solid #ccc;border-radius:8px;background:#fff;cursor:pointer}'
            .'.ok{background:#e6f4ea}.bad{background:#fdecea}.card{border:1px solid #ddd;border-radius:12px;padding:16px;margin:16px 0}</style></head><body>'
            .'<h1>'.e($title).'</h1><p>'.e($note).'</p><p id="meta"></p><div id="app"></div>'
            .'<script>const PACK='.$json.';'
            .'document.getElementById("meta").textContent=PACK.questions.length+" questions · "+PACK.signs.length+" traffic signs · "+PACK.notices.length+" notices · "+PACK.generated_at;'
            .'let i=0,score=0;const app=document.getElementById("app");'
            .'function show(){if(i>=PACK.questions.length){app.innerHTML="<div class=card><h2>Done</h2><p>Score: "+score+" / "+PACK.questions.length+"</p></div>";return;}'
            .'const q=PACK.questions[i];app.innerHTML="<div class=card><p><strong>"+(i+1)+" / "+PACK.questions.length+"</strong> "+q.category+"</p><p>"+q.question+"</p>"'
            .'+q.options.map((o,n)=>"<button data-n="+n+">"+o+"</button>").join("")+"<p id=why></p></div>";'
            .'app.querySelectorAll("button").forEach(b=>b.onclick=()=>{const n=+b.dataset.n;const right="ABCD"[n]===q.correct;'
            .'b.className=right?"ok":"bad";if(right)score++;document.getElementById("why").textContent=(right?"Correct. ":"Correct answer: "+q.correct+". ")+(q.explanation||"");'
            .'setTimeout(()=>{i++;show();},1400);});}'
            .'show();</script></body></html>';

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="learn-to-drive-offline-pack.html"',
        ]);
    }

    private function pack(): array
    {
        $questions = Question::where('status', 'Published')
            ->orderBy('licence_category')->orderBy('source_number')->orderBy('id')
            ->get(['question', 'option1', 'option2', 'option3', 'option4', 'correctOption', 'category', 'licence_category', 'explanation'])
            ->map(fn ($q) => [
                'question' => $q->question,
                'options' => [$q->option1, $q->option2, $q->option3, $q->option4],
                'correct' => $q->correctOption,
                'category' => $q->category,
                'licence_category' => $q->licence_category,
                'explanation' => $q->explanation,
            ])->all();
        $signs = TrafficSign::orderBy('name')->get(['name', 'nepaliSignName', 'description'])
            ->map(fn ($s) => ['name' => $s->name, 'nepali_name' => $s->nepaliSignName, 'description' => $s->description])->all();
        $notices = Notice::visibleToLearners()->orderByRaw('COALESCE(publish_at, created_at) DESC')->limit(50)
            ->get(['title', 'description', 'link', 'publish_at', 'created_at'])
            ->map(fn ($n) => [
                'title' => $n->title, 'description' => $n->description, 'link' => $n->link,
                'published_at' => ($n->publish_at ?? $n->created_at)?->toIso8601String(),
            ])->all();

        return [
            'generated_at' => now('Asia/Kathmandu')->toIso8601String(),
            'questions' => $questions,
            'signs' => $signs,
            'notices' => $notices,
        ];
    }
}
