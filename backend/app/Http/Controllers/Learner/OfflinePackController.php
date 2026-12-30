<?php

namespace App\Http\Controllers\Learner;

use App\Http\Controllers\Controller;
use App\Models\Notice;
use App\Models\Question;
use App\Models\TrafficSign;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Downloadable offline learning pack (Sumit, Dec 23 2026).
 * Public content only: published questions, traffic signs and
 * notices. No personal or signed-in data ever enters the pack, so
 * guests and signed-in learners get the same file and the service
 * worker may cache it safely.
 *
 * The pack carries a short content version (hash of the counts and
 * latest content timestamps) and its generation date, shown both on
 * the download page and inside the downloaded file, so a learner can
 * tell an old pack from a current one. Quiz progress lives only in
 * the downloaded file's browser storage and can be exported to a
 * small JSON file and imported on another device — simple manual
 * sync, no account and no server copy.
 *
 * Sign diagrams are embedded as base64 data URIs in a deduped
 * `images` dictionary (questions/signs reference a key), so sign
 * questions are answerable with no internet. The 99 seeded sign
 * SVGs total ~406 KB, so the whole dictionary is ~544 KB encoded.
 * A diagram that cannot be embedded (missing file, unsupported
 * type, over the size caps) excludes its question when the
 * question text needs the diagram; otherwise the question stays
 * without the image.
 */
class OfflinePackController extends Controller
{
    /** Per-diagram cap: seeded sign SVGs are at most ~14 KB. */
    private const MAX_IMAGE_BYTES = 262144;

    /** Whole-dictionary cap (raw bytes, before base64). */
    private const MAX_TOTAL_IMAGE_BYTES = 4194304;

    private const IMAGE_MIMES = ['image/svg+xml', 'image/png', 'image/jpeg', 'image/webp', 'image/gif'];

    /** Offline page with the current pack version/date/counts. */
    public function page()
    {
        return view('learner.offline', ['packMeta' => $this->meta()]);
    }

    public function json(Request $request)
    {
        return response()->json($this->pack())
            ->header('Content-Disposition', 'attachment; filename="learn-to-drive-offline-pack.json"');
    }

    /** The pack as data, for the learner API (no download header). */
    public function packData(): array
    {
        return $this->pack();
    }

    public function html(Request $request)
    {
        $pack = $this->pack();
        $json = json_encode($pack, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
        $title = __('Learn to Drive offline pack');
        $note = __('Downloaded study pack. Works without internet: open this file in any browser.');
        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width,initial-scale=1">'
            .'<title>'.e($title).'</title><style>body{font-family:system-ui,sans-serif;max-width:720px;margin:24px auto;padding:0 16px;line-height:1.5}'
            .'button{display:block;width:100%;text-align:left;margin:6px 0;padding:10px;border:1px solid #ccc;border-radius:8px;background:#fff;cursor:pointer}'
            .'.ok{background:#e6f4ea}.bad{background:#fdecea}.card{border:1px solid #ddd;border-radius:12px;padding:16px;margin:16px 0}'
            .'.tools button{display:inline-block;width:auto;margin-right:8px}'
            .'.diagram{display:block;max-width:220px;max-height:220px;margin:12px auto}.sign-img{display:block;max-width:160px;max-height:160px;margin:8px 0}</style></head><body>'
            .'<h1>'.e($title).'</h1><p>'.e($note).'</p><p id="meta"></p>'
            .'<p class="tools"><button id="export" type="button">Export progress</button>'
            .'<button id="import" type="button">Import progress</button>'
            .'<button id="restart" type="button">Restart quiz</button>'
            .'<input id="import-file" type="file" accept="application/json" hidden></p>'
            .'<div id="app"></div><div id="signs"></div><div id="notices"></div>'
            .'<script>const PACK='.$json.';'
            .<<<'JS'
const esc=s=>String(s??"").replace(/[&<>"']/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c]));
document.getElementById("meta").textContent=PACK.questions.length+" questions · "+PACK.signs.length+" traffic signs · "+PACK.notices.length+" notices · Version "+PACK.version+" · Generated "+PACK.generated_at.slice(0,10);
const KEY="ltd-offline-progress-"+PACK.version;
let state={i:0,score:0,answered:{}};
try{const saved=JSON.parse(localStorage.getItem(KEY));if(saved&&typeof saved.i==="number")state=saved;}catch(e){}
const app=document.getElementById("app");
function save(){try{localStorage.setItem(KEY,JSON.stringify(state));}catch(e){}}
function show(){
  if(state.i>=PACK.questions.length){app.innerHTML="<div class=card><h2>Done</h2><p>Score: "+state.score+" / "+PACK.questions.length+"</p></div>";return;}
  const q=PACK.questions[state.i];
  app.innerHTML="<div class=card><p><strong>"+(state.i+1)+" / "+PACK.questions.length+"</strong> "+esc(q.category)+"</p><p>"+esc(q.question)+"</p>"
    +(q.image&&PACK.images[q.image]?"<img class=diagram src=\""+PACK.images[q.image]+"\" alt=\""+esc(q.image_alt||"Question illustration")+"\">":"")
    +q.options.map((o,n)=>"<button data-n="+n+">"+esc(o)+"</button>").join("")+"<p id=why></p></div>";
  app.querySelectorAll("button").forEach(b=>b.onclick=()=>{
    const n=+b.dataset.n,right="ABCD"[n]===q.correct;
    b.className=right?"ok":"bad";
    if(!(state.i in state.answered)){state.answered[state.i]=n;if(right)state.score++;}
    document.getElementById("why").textContent=(right?"Correct. ":"Correct answer: "+q.correct+". ")+(q.explanation||"");
    state.i++;save();setTimeout(show,1400);
  });
}
document.getElementById("restart").onclick=()=>{state={i:0,score:0,answered:{}};save();show();};
document.getElementById("export").onclick=()=>{
  const blob=new Blob([JSON.stringify({pack_version:PACK.version,exported_at:new Date().toISOString(),progress:state})],{type:"application/json"});
  const a=document.createElement("a");a.href=URL.createObjectURL(blob);a.download="learn-to-drive-progress.json";a.click();URL.revokeObjectURL(a.href);
};
const file=document.getElementById("import-file");
document.getElementById("import").onclick=()=>file.click();
file.onchange=()=>{const f=file.files[0];if(!f)return;f.text().then(t=>{
  try{const data=JSON.parse(t);const p=data.progress||data;
    if(typeof p.i!=="number"||typeof p.score!=="number")throw new Error("bad");
    state={i:Math.min(p.i,PACK.questions.length),score:p.score,answered:p.answered||{}};save();show();
  }catch(e){alert("That file is not a Learn to Drive progress file.");}
});};
document.getElementById("signs").innerHTML="<h2>Traffic signs</h2>"+PACK.signs.map(s=>"<div class=card><strong>"+esc(s.name)+"</strong>"+(s.nepali_name?" · "+esc(s.nepali_name):"")+(s.image&&PACK.images[s.image]?"<img class=sign-img src=\""+PACK.images[s.image]+"\" alt=\""+esc(s.name)+"\">":"")+"<p>"+esc(s.description)+"</p></div>").join("");
document.getElementById("notices").innerHTML="<h2>Notices</h2>"+PACK.notices.map(n=>"<div class=card><strong>"+esc(n.title)+"</strong>"+(n.original_published_at?"<p>Originally published: "+esc(n.original_published_at.slice(0,10))+"</p>":n.original_date_unknown?"<p>Original publication date unknown</p>":n.published_at?"<p>Announcement published: "+esc(n.published_at.slice(0,10))+"</p>":"")+"<p>"+esc(n.description)+"</p></div>").join("");
show();
JS
            .'</script></body></html>';

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="learn-to-drive-offline-pack.html"',
        ]);
    }

    /** Cheap pack identity: counts + latest timestamps, no full load. */
    private function meta(): array
    {
        $counts = [
            'questions' => Question::where('status', 'Published')->servableInPractice()->count(),
            'signs' => TrafficSign::count(),
            'notices' => Notice::visibleToLearners()->count(),
        ];
        $latest = collect([
            Question::where('status', 'Published')->servableInPractice()->max('updated_at'),
            TrafficSign::max('updated_at'),
            Notice::visibleToLearners()->max('updated_at'),
            // A replaced diagram changes the pack even when the
            // question row itself is untouched.
            Media::whereIn('collection_name', ['question-images', 'default'])
                ->whereIn('model_type', [(new Question)->getMorphClass(), (new TrafficSign)->getMorphClass()])
                ->max('updated_at'),
        ])->filter()->max();

        return $counts + [
            'version' => substr(sha1(json_encode($counts).'|'.$latest), 0, 8),
            'generated_at' => now('Asia/Kathmandu')->toIso8601String(),
            'generated_date' => now('Asia/Kathmandu')->format('j M Y'),
        ];
    }

    private function pack(): array
    {
        // Same guard as practice: an image-dependent question whose
        // diagram is missing is unanswerable in the pack, so it is
        // left out until the diagram is attached. Diagrams that are
        // attached are embedded (see embedImages), so the question
        // stays answerable offline.
        $questionRows = Question::where('status', 'Published')->servableInPractice()
            ->with(['media' => fn ($m) => $m->where('collection_name', 'question-images')])
            ->orderBy('licence_category')->orderBy('source_number')->orderBy('id')
            ->get(['id', 'question', 'option1', 'option2', 'option3', 'option4', 'correctOption', 'category', 'licence_category', 'explanation']);
        $signRows = TrafficSign::with('media')->orderBy('name')
            ->get(['id', 'name', 'nepaliSignName', 'description', 'category']);

        $mediaByOwner = [];
        foreach ($questionRows as $q) {
            $mediaByOwner['q'.$q->id] = $q->media->first();
        }
        foreach ($signRows as $sign) {
            $mediaByOwner['s'.$sign->id] = $sign->media->first();
        }
        [$images, $imageKeyByOwner] = $this->embedImages($mediaByOwner);

        $questions = [];
        foreach ($questionRows as $q) {
            $image = $imageKeyByOwner['q'.$q->id] ?? null;
            if ($image === null && $q->media->isNotEmpty() && $q->requiresImage()) {
                // Diagram exists but could not be embedded (missing
                // file, unsupported type or over the caps): the
                // question is unanswerable offline, so exclude it
                // rather than ship it without its sign.
                continue;
            }
            $questions[] = [
                'question' => $q->question,
                'options' => [$q->option1, $q->option2, $q->option3, $q->option4],
                'correct' => $q->correctOption,
                'category' => $q->category,
                'licence_category' => $q->licence_category,
                'explanation' => $q->explanation,
                'image' => $image,
                'image_alt' => $image ? $q->imageAltText() : null,
            ];
        }
        $signs = $signRows->map(fn ($sign) => [
            'name' => $sign->name, 'nepali_name' => $sign->nepaliSignName,
            'description' => $sign->description, 'category' => $sign->category,
            'image' => $imageKeyByOwner['s'.$sign->id] ?? null,
        ])->all();
        $notices = Notice::visibleToLearners()->with('governmentImport')->orderByDisplayDate()->limit(50)
            ->get()
            ->map(fn ($n) => [
                'title' => $n->title, 'description' => $n->description, 'link' => $n->link,
                // Original government publication date when recorded,
                // null when unknown — never the import, publish or
                // created date. An announcement's published_at is its
                // own publish date, flagged by is_announcement.
                'published_at' => $n->displayDate()?->toIso8601String(),
                'original_published_at' => $n->originalPublishedAt()?->toIso8601String(),
                'is_announcement' => $n->isAnnouncement(),
                'original_date_unknown' => $n->hasUnknownOriginalDate(),
            ])->all();

        $meta = $this->meta();

        return [
            'version' => $meta['version'],
            'generated_at' => $meta['generated_at'],
            'counts' => [
                'questions' => count($questions),
                'signs' => count($signs),
                'notices' => count($notices),
            ],
            'questions' => $questions,
            'signs' => $signs,
            'notices' => $notices,
            // Deduped diagram dictionary: key => data URI. Rendered
            // only through <img src>, so embedded SVG cannot run
            // script in the pack page.
            'images' => $images,
        ];
    }

    /**
     * Embed each owner's first diagram as a base64 data URI, deduped
     * twice over: media rows that are copies of the same file (same
     * name, size and type — the EN/NE sign questions and the sign
     * library all attach copies of one SVG) are read once, and
     * identical bytes share one dictionary entry keyed by content
     * hash. Returns [key => data URI, owner => key|null]; a null key
     * means no diagram or one that could not be embedded.
     */
    private function embedImages(array $mediaByOwner): array
    {
        $images = [];
        $keyByOwner = [];
        $keyByFile = [];
        $totalBytes = 0;

        foreach ($mediaByOwner as $owner => $media) {
            $keyByOwner[$owner] = null;
            if (! $media instanceof Media
                || ! in_array($media->mime_type, self::IMAGE_MIMES, true)
                || (int) $media->size > self::MAX_IMAGE_BYTES) {
                continue;
            }
            $fileKey = $media->disk.'|'.$media->file_name.'|'.$media->size.'|'.$media->mime_type;
            if (array_key_exists($fileKey, $keyByFile)) {
                $keyByOwner[$owner] = $keyByFile[$fileKey];
                continue;
            }
            $keyByFile[$fileKey] = null;

            try {
                $bytes = Storage::disk($media->disk)->get($media->getPathRelativeToRoot());
            } catch (\Throwable) {
                continue;
            }
            if (! is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_IMAGE_BYTES
                || ($media->mime_type === 'image/svg+xml' && stripos($bytes, '<svg') === false)) {
                continue;
            }
            $key = substr(sha1($bytes), 0, 12);
            if (! isset($images[$key])) {
                if ($totalBytes + strlen($bytes) > self::MAX_TOTAL_IMAGE_BYTES) {
                    continue;
                }
                $totalBytes += strlen($bytes);
                $images[$key] = 'data:'.$media->mime_type.';base64,'.base64_encode($bytes);
            }
            $keyByFile[$fileKey] = $key;
            $keyByOwner[$owner] = $key;
        }

        return [$images, $keyByOwner];
    }

    /** Signed-in offline progress sync: load this user's saved progress. */
    public function progressShow(Request $request)
    {
        $row = \Illuminate\Support\Facades\DB::table('user_offline_progress')
            ->where('user_id', $request->user()->id)->first();
        return response()->json(['progress' => $row ? json_decode($row->progress, true) : null,
            'updated_at' => $row?->updated_at]);
    }

    /** Save offline progress JSON (small, validated, per-user only). */
    public function progressSave(Request $request)
    {
        $data = $request->validate(['progress' => ['required', 'array', 'max:2000']]);
        $encoded = json_encode($data['progress']);
        if (strlen($encoded) > 65536) {
            return response()->json(['message' => 'Progress is too large to sync.'], 422);
        }
        \Illuminate\Support\Facades\DB::table('user_offline_progress')->updateOrInsert(
            ['user_id' => $request->user()->id],
            ['progress' => $encoded, 'updated_at' => now(), 'created_at' => now()]);
        return response()->json(['saved' => true]);
    }
}
