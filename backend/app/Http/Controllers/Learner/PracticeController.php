<?php
namespace App\Http\Controllers\Learner;
use App\Models\{Question,LearnerPracticeAttempt};
use App\Services\{PracticeAttemptGrader,WrongAnswerExplainer};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class PracticeController extends \App\Http\Controllers\Controller {
    public function index(){
        // Counts/categories must match what start() can actually serve:
        // published with a valid answer key in a selectable language.
        $base=fn()=>Question::where('status','Published')->whereIn('correctOption',['A','B','C','D'])->whereIn('language',['en','ne'])->servableInPractice();
        $categories=$base()->select('category')->distinct()->orderBy('category')->pluck('category');
        $count=$base()->count();
        $samples=$this->dedupe($base()->where('language',app()->getLocale())->inRandomOrder()->limit(25)->get(),5);
        if($samples->isEmpty())$samples=$this->dedupe(Question::where('status','Published')->whereIn('correctOption',['A','B','C','D'])->servableInPractice()->inRandomOrder()->limit(25)->get(),5);
        $weakTopics=auth()->check()?app(\App\Services\PracticeRevision::class)->weakTopics(auth()->id()):collect();
        $reviewSummary=auth()->check()?app(\App\Services\SpacedReview::class)->summary(auth()->id()):null;
        return view('learner.practice-start',compact('categories','count','samples','weakTopics','reviewSummary'));
    }
    /** Drop exact/near duplicates within one session: same normalized
     *  question text (sign questions keyed by correct answer too, since
     *  the diagram differs) or same correct-answer text + topic. */
    private function dedupe($questions,int $limit){
        $seen=[];$out=collect();
        foreach($questions as $q){
            $norm=preg_replace('/\W+/u',' ',mb_strtolower(trim($q->question)));
            $correct=$q->{'option'.['A'=>1,'B'=>2,'C'=>3,'D'=>4][$q->correctOption]} ?? '';
            $key=str_contains($norm,'traffic sign') ? $norm.'|'.mb_strtolower(trim((string)$correct)) : $norm;
            if(isset($seen[$key]))continue;
            $seen[$key]=true;$out->push($q);
            if($out->count()>=$limit)break;
        }
        return $out;
    }
    public function start(Request $request){
        $data=$request->validate(['category'=>['nullable','string','max:100'],'count'=>['required','in:5,10,20,25'],'mode'=>['nullable','in:revision,personalized,mock,review'],'language'=>['nullable','in:en,ne'],'licence_category'=>['nullable','in:A/K,B']]);
        $data['language']=$data['language'] ?? app()->getLocale();
        if($request->hasSession() && $request->has('language'))$request->session()->put('practice_language',$data['language'] ?? '');
        if(($data['mode'] ?? '')==='mock')$data['count']=25;
        $query=Question::where('status','Published')->whereIn('correctOption',['A','B','C','D'])->servableInPractice();
        if(!empty($data['language']) && ($data['mode'] ?? '')!=='review')$query->where('language',$data['language']);
        if(in_array($request->input('mode'),['revision','personalized'])){
            // Simple mistake retry (revision) is free for every signed-in
            // account; the personalized mix with related questions and
            // the AI coach stay Premium.
            abort_if($request->input('mode')==='personalized' && !$request->user()->hasPremium(),403);
            $query->whereIn('id',app(\App\Services\PracticeRevision::class)->questions($request->user()->id)->pluck('id'));
        }
        // Spaced review: only questions whose 1/3/7-day check is due,
        // in whichever language they were missed.
        if($request->input('mode')==='review'){
            $query->whereIn('id',app(\App\Services\SpacedReview::class)->dueQuestionIds($request->user()->id));
        }
        if(!empty($data['category']))$query->where('category',$data['category']);
        // Licence category: official-pool questions for that category,
        // plus app-written general questions (no category) in practice;
        // mocks draw only from the chosen official pool when set.
        if(!empty($data['licence_category'])){
            if(($data['mode'] ?? '')==='mock')$query->where('licence_category',$data['licence_category']);
            else $query->where(fn($q)=>$q->where('licence_category',$data['licence_category'])->orWhereNull('licence_category'));
        }
        $questions=$this->dedupe($query->inRandomOrder()->limit((int)$data['count']*4)->get(),(int)$data['count']);
        if($request->input('mode')==='personalized')$questions=app(\App\Services\PracticeRevision::class)->personalized($request->user()->id,(int)$data['count'],$data['category'] ?? null,$data['language'] ?? null);
        if($questions->isEmpty() && $request->expectsJson())throw \Illuminate\Validation\ValidationException::withMessages(['practice'=>__('No questions match this topic and language. Try another selection.')]);
        if($questions->isEmpty() && in_array($request->input('mode'),['revision','personalized']))return redirect()->route('learn.revision')->with('success',__('No current mistakes to practise in this topic. Complete a regular session to update your recommendations.'));
        if($questions->isEmpty() && $request->input('mode')==='review')return redirect()->route('learn.review')->with('success',__('Nothing is due right now.'));
        if($questions->isEmpty())return back()->withErrors(['practice'=>__('No questions match this topic and language. Try another selection.')])->withInput();
        // Snapshot everything show/grade needs (including the image URL):
        // later edits, archival or deletion must not brick the attempt.
        $snapshot=$questions->map(fn($q)=>['id'=>$q->id,'hash'=>hash('sha256',json_encode($q->only(['question','option1','option2','option3','option4','correctOption','explanation']))),'text'=>$q->question,'options'=>['A'=>$q->option1,'B'=>$q->option2,'C'=>$q->option3,'D'=>$q->option4],'correct'=>$q->correctOption,'category'=>$q->category,'licence_category'=>$q->licence_category,'explanation'=>$q->explanation,'source'=>$q->source,'source_number'=>$q->source_number,'source_page'=>$q->source_page,'image_url'=>$q->image_url,'image_alt'=>$q->image_url?$q->imageAltText():null,'image_media_id'=>$q->getFirstMedia('question-images')?->id])->all();
        $attempt=LearnerPracticeAttempt::create(['user_id'=>$request->user()->id,'questions'=>$snapshot,'mode'=>$data['mode'] ?? 'practice','expires_at'=>($data['mode'] ?? '')==='mock'?now()->addMinutes(30):now()->addHours(2)]);
        if($request->expectsJson())return $this->show($request,$attempt->id);
        return redirect()->route('learn.practice.attempt',$attempt);
    }
    public function show(Request $request,int $id){
        $attempt=LearnerPracticeAttempt::where('user_id',$request->user()->id)->findOrFail($id);
        // An expired mock is graded on any access, from its saved draft.
        if(!$attempt->completed_at && $attempt->mode==='mock' && $attempt->expires_at->isPast()) {
            app(PracticeAttemptGrader::class)->finalizeExpiredMock($attempt->id);
            $attempt->refresh();
        }
        if(!$attempt->completed_at)abort_if($attempt->expires_at->isPast(),410,__('This practice session expired. Start a new session.'));
        app(PracticeAttemptGrader::class)->assertSnapshot($attempt);
        // Display from the snapshot; legacy snapshots without an image URL
        // fall back to the live question's image when it still exists.
        $legacyIds=collect($attempt->questions)->filter(fn($q)=>!array_key_exists('image_url',$q))->pluck('id');
        // Point legacy snapshots at the published route (not the admin
        // review route image_url yields once unpublished): the media
        // controller serves it to the attempt owner from the snapshot.
        $liveImages=$legacyIds->isEmpty()?collect():Question::withTrashed()->whereIn('id',$legacyIds)->get()->mapWithKeys(fn($q)=>[$q->id=>($m=$q->getFirstMedia('question-images'))?route('media.published',$m->id):null]);
        $questions=collect($attempt->questions)->mapWithKeys(fn($q)=>[$q['id'] => (object)['image_url'=>$q['image_url'] ?? $liveImages->get($q['id']),'image_alt'=>$q['image_alt'] ?? Question::imageAltTextFor($q['text'] ?? null)]]);
        if($request->expectsJson())return response()->json(['data'=>[
            'id'=>$attempt->id,'mode'=>$attempt->mode,'questions'=>collect($attempt->questions)->map(function($q)use($attempt,$questions){
                $row=$attempt->completed_at?$q:collect($q)->except(['correct','explanation','hash','image_media_id'])->all();
                if($attempt->completed_at){$display=app(\App\Services\QuestionExplanationDisplay::class)->forSnapshot($q);$row['explanation']=$display['text'];$row['explanation_is_fallback']=$display['is_fallback'];}
                return array_merge($row,['image_url'=>$questions[$q['id']]->image_url,'image_alt'=>$questions[$q['id']]->image_alt]);
            })->values(),
            'answers'=>(object)($attempt->answers ?? []),'score'=>$attempt->completed_at?$attempt->score:null,
            'completed_at'=>$attempt->completed_at,'expires_at'=>$attempt->expires_at,'server_time'=>now()->toIso8601String(),
        ]]);
        return view('learner.practice',compact('attempt','questions'));
    }
    public function submit(Request $request,int $id){
        $data=$request->validate(['answers'=>['required','array','max:25'],'answers.*'=>['required','in:A,B,C,D']]);
        $attempt=LearnerPracticeAttempt::where('user_id',$request->user()->id)->findOrFail($id);
        // A late mock submit grades the submitted answers only within
        // the grader's grace window; after that the saved draft is
        // graded. completed_at stays the expiry time either way.
        if(!$attempt->completed_at && $attempt->mode==='mock' && $attempt->expires_at->isPast()) {
            app(PracticeAttemptGrader::class)->finalizeExpiredMock($attempt->id,$data['answers']);
        } else {
            DB::transaction(function()use($request,$id,$data){
                $attempt=LearnerPracticeAttempt::where('user_id',$request->user()->id)->lockForUpdate()->findOrFail($id);
                if($attempt->completed_at)return;
                abort_if($attempt->expires_at->isPast(),410,__('This practice session expired.'));
                app(PracticeAttemptGrader::class)->complete($attempt,$data['answers']);
            });
        }
        if($request->expectsJson())return $this->show($request,$id);
        return redirect()->route('learn.practice.attempt',$id);
    }

    public function saveDraft(Request $request,int $id)
    {
        $data=$request->validate(['answers'=>['nullable','array','max:25'],'answers.*'=>['required','in:A,B,C,D']]);
        $attempt=LearnerPracticeAttempt::where('user_id',$request->user()->id)->findOrFail($id);
        if(!$attempt->completed_at && $attempt->mode==='mock' && $attempt->expires_at->isPast()) {
            app(PracticeAttemptGrader::class)->finalizeExpiredMock($attempt->id,$data['answers'] ?? []);
            return $request->expectsJson() ? response()->json(['message'=>__('Answers saved.')])
                : redirect()->route('learn.practice.attempt',$id);
        }
        DB::transaction(function()use($request,$id,$data){
            $attempt=LearnerPracticeAttempt::where('user_id',$request->user()->id)->lockForUpdate()->findOrFail($id);
            abort_if($attempt->completed_at,409);
            abort_if($attempt->expires_at->isPast(),410);
            app(PracticeAttemptGrader::class)->assertSnapshot($attempt);
            $answers=$data['answers'] ?? [];
            abort_if(array_diff(array_keys($answers),array_column($attempt->questions,'id')),422);
            $attempt->update(['answers'=>array_replace($attempt->answers ?? [],$answers)]);
        });
        return $request->expectsJson() ? response()->json(['message'=>__('Answers saved.')])
            : redirect()->route('learn.account')->with('success',__('Answers saved.'));
    }

    public function explain(Request $request,int $id,WrongAnswerExplainer $explainer){
        $data=$request->validate(['question_id'=>'required|integer']);
        $attempt=LearnerPracticeAttempt::where('user_id',$request->user()->id)->findOrFail($id);
        abort_unless($attempt->completed_at,422);
        $saved=collect($attempt->questions)->firstWhere('id',(int)$data['question_id']);
        abort_unless($saved,404);
        $chosen=$attempt->answers[$saved['id']] ?? null;
        abort_if(!$chosen || $chosen===$saved['correct'],422);
        $question=Question::findOrFail($saved['id']);
        try{
            [$explanation,$source]=$explainer->explain($question,$chosen,$request->user()->hasPremium());
        }catch(\DomainException $e){
            if($request->expectsJson())return response()->json(['message'=>__('AI explanations are a Premium feature.'),'upgrade_url'=>route('learn.premium')],403);
            return redirect()->route('learn.premium')->with('error',__('AI explanations are a Premium feature.'));
        }catch(\App\Services\AiUsageLimitException $e){
            if($request->expectsJson())return response()->json(['message'=>__($e->getMessage())],429);
            return back()->with('error',__($e->getMessage()));
        }catch(\Throwable $e){
            report($e);
            if($request->expectsJson())return response()->json(['message'=>__('The explanation could not be generated. Please try again later.')],503);
            return back()->with('error',__('The explanation could not be generated. Please try again later.'));
        }
        if($request->expectsJson())return response()->json(['explanation'=>$explanation,'source'=>$source]);
        return back()->with('explanation_'.$saved['id'],$explanation);
    }
}
