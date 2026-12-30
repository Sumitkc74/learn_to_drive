<?php
namespace App\Http\Controllers\Learner;
use App\Models\{Question,TrafficSign,VisionTest,ExamPaper,ExamInformation,Tutorial,Notice,LearnerPracticeAttempt};
use Illuminate\Http\Request;
class LibraryController extends \App\Http\Controllers\Controller {
    public const TYPES=[
        'traffic-sign'=>[TrafficSign::class,'Traffic signs','name','Learn the signs before you meet them on the road.'],
        'question-bank'=>[ExamPaper::class,'Question banks','name','Download question collections in English or Nepali.'],
        'exam-information'=>[ExamInformation::class,'Exam information','name','Find guidance and documents for your next step.'],
        'tutorial'=>[Tutorial::class,'Tutorials','title','Build your understanding, one lesson at a time.'],
        'vision-test'=>[VisionTest::class,'Vision practice','testNumber','Explore visual recognition exercises for learning.'],
        'notice'=>[Notice::class,'Notices','title','Keep up with current updates and announcements.'],
    ];
    public function home(){
        if(auth()->check() && !session()->has('premium_offer'))return redirect()->route('learn.account');
        $counts=\App\Support\PublicCache::remember('home','stats',\App\Support\PublicCache::TTL_HOME,fn()=>['questions'=>Question::where('status','Published')->whereIn('correctOption',['A','B','C','D'])->count(),'signs'=>TrafficSign::count(),'banks'=>ExamPaper::count()]);
        return view('learner.home',compact('counts'));
    }
    public function search(Request $request){
        $data=$request->validate(['q'=>['nullable','string','max:100']]);
        $q=trim($data['q'] ?? '');
        $groups=self::searchGroups($q);
        return view('learner.library-search',compact('q','groups'));
    }
    // Grouped library search shared by the web page and the learner
    // API, so ranking cannot drift between them.
    public static function searchGroups(string $q): array {
        $groups=[];
        if($q!==''){
            foreach(self::TYPES as $type=>[$class,$title,$field,$intro]){
                $query=$class::query();
                if($type==='notice') $query->visibleToLearners();else $query->with('media');
                $like=\App\Support\SearchLike::operator($query);
                $items=$query->where(fn($w)=>$w->where($field,$like,'%'.$q.'%')
                    ->when(in_array('description',(new $class)->getFillable(),true),fn($w)=>$w->orWhere('description',$like,'%'.$q.'%'))
                    ->when(in_array('nepaliSignName',(new $class)->getFillable(),true),fn($w)=>$w->orWhere('nepaliSignName',$like,'%'.$q.'%'))
                // Quote the column through the grammar: camelCase fields
                // (testNumber) fold to lowercase unquoted on PostgreSQL
                // and 500. CAST keeps LOWER() valid on non-text columns.
                )->orderByRaw('CASE WHEN LOWER(CAST('.$query->getQuery()->getGrammar()->wrap($field).' AS '.($query->getConnection()->getDriverName()==='pgsql'?'TEXT':'CHAR').')) = LOWER(?) THEN 0 WHEN LOWER(CAST('.$query->getQuery()->getGrammar()->wrap($field).' AS '.($query->getConnection()->getDriverName()==='pgsql'?'TEXT':'CHAR').')) LIKE LOWER(?) THEN 1 ELSE 2 END',[$q,$q.'%'])->latest('id')->limit(10)->get();
                if($items->isNotEmpty()) $groups[$type]=['title'=>$title,'field'=>$field,'items'=>$items];
            }
        }
        return $groups;
    }
    public function flashcards(\Illuminate\Http\Request $request){
        $category=in_array($request->query('category'),['Mandatory','Prohibitory','Warning','Information'],true)?$request->query('category'):null;
        $mode=$request->query('mode')==='reverse'?'reverse':'normal';
        $ids=collect(explode(',',(string)$request->query('ids','')))->map(fn($i)=>(int)$i)->filter()->take(50)->values();
        $pool=fn()=>TrafficSign::whereHas('media')->when($ids->isNotEmpty(),fn($q)=>$q->whereIn('id',$ids))->when($category,fn($q)=>$q->where('category',$category));
        $total=$pool()->count();
        // Filters that must survive next/previous/shuffle/mode links;
        // dropping them silently reset the deck to every sign.
        $filters=array_filter(['category'=>$category,'mode'=>$mode==='reverse'?'reverse':null,'ids'=>$ids->isNotEmpty()?$ids->implode(','):null]);
        if($request->boolean('shuffle') && $total>1){
            return redirect()->route('learn.flashcards',$filters+['page'=>random_int(1,$total)]);
        }
        $signs=$pool()->with('media')->orderBy('id')->simplePaginate(1)->withPath(route('learn.flashcards',[],false))->appends($filters);
        $sign=$signs->first();
        $choices=collect();
        $choice=null;
        if($mode==='reverse' && $sign){
            $choices=$this->reverseChoices($sign,$category);
            $picked=(int)$request->query('choice',0);
            // Only a choice actually offered for this card counts, so a
            // hand-edited URL cannot mark an unrelated sign correct.
            $choice=$choices->contains('id',$picked)?$picked:null;
        }
        $data=compact('signs','total','ids','category','mode','choices','choice');
        // Progressive enhancement: the JS next/previous fetch asks for
        // just the card; without JS the same URL is the full page.
        if($sign && $request->header('X-Flashcard-Fragment')==='1'){
            return view('learner.flashcard-card',$data+['sign'=>$sign]);
        }
        return view('learner.flashcards',$data);
    }
    /**
     * Reverse mode options: the card's sign plus up to three others,
     * preferring the same category so the distractors look alike.
     * Selection and order are deterministic for a given sign, so the
     * no-JS check-answer reload shows the same options in the same
     * places instead of reshuffling under the learner.
     */
    private function reverseChoices(TrafficSign $sign,?string $category){
        $candidates=TrafficSign::with('media')->whereHas('media')->where('id','!=',$sign->id)
            ->when($category,fn($q)=>$q->where('category',$category))->orderBy('id')->get();
        if($candidates->count()<3){
            $extra=TrafficSign::with('media')->whereHas('media')->where('id','!=',$sign->id)
                ->whereNotIn('id',$candidates->pluck('id'))->orderBy('id')->get();
            $candidates=$candidates->concat($extra);
        }
        if($candidates->isNotEmpty()){
            $offset=$sign->id % $candidates->count();
            $candidates=$candidates->slice($offset)->concat($candidates->slice(0,$offset));
        }
        return $candidates->take(3)->push($sign)
            ->sortBy(fn($item)=>md5($sign->id.':'.$item->id))->values();
    }
    public function index(Request $request,string $type){
        abort_unless(isset(self::TYPES[$type]),404);[$class,$title,$field,$intro]=self::TYPES[$type];
        $data=$request->validate(['q'=>['nullable','string','max:100'],'language'=>['nullable','in:English,Nepali'],'period'=>['nullable','in:30d,year'],'category'=>['nullable','in:Exam,Licence,Renewal,Vehicle,General,Mandatory,Prohibitory,Warning,Information,distribution,exam,licence,renewal,vehicle,general'],'location'=>['nullable','string','max:100'],'office'=>['nullable','string','max:120'],'district'=>['nullable','string','max:120'],'days'=>['nullable','integer','min:1','max:365']]);
        $query=$class::query();if($type==='notice') $query->visibleToLearners()->with('governmentImport');else $query->with('media');
        $like=\App\Support\SearchLike::operator($query);
        if(!empty($data['q'])) $query->where($field,$like,'%'.$data['q'].'%');
        if(in_array($type,['question-bank','exam-information']) && !empty($data['language'])) $query->where('language',$data['language']);
        if($type==='traffic-sign' && !empty($data['category'])) $query->where('category',$data['category']);
        if($type==='question-bank'){
            // Full collections first, then the topic splits, newest first
            // within each group. The full collections are the ones whose
            // attached PDF is question-bank-english.pdf or
            // question-bank-nepali.pdf, so admin-added banks land in the
            // splits group instead of needing a hardcoded id.
            $table=(new $class)->getTable();
            $query->orderByRaw("(SELECT CASE WHEN file_name IN ('question-bank-english.pdf','question-bank-nepali.pdf') THEN 0 ELSE 1 END FROM media WHERE media.model_type = ? AND media.model_id = {$table}.id ORDER BY media.id LIMIT 1)",[(new $class)->getMorphClass()]);
        }
        if($type==='notice'){
            if(($data['period'] ?? null)==='30d') $query->whereDisplayDateAtLeast(now()->subDays(30));
            if(!empty($data['category'])){
                if($data['category']==='distribution') $query->where(fn($q)=>$q->where('title',$like,'%licence%')->orWhere('title',$like,'%distribution%')->orWhere('title',$like,'%printed%'));
                else $query->where('category',ucfirst($data['category']));
            }
            // Office/district filters match the recorded values; the
            // free-text location search also derives a match from the
            // notice text itself, so imported notices whose office or
            // district has not been recorded yet are still findable.
            if(!empty($data['office'])) $query->where('transport_office',$data['office']);
            if(!empty($data['district'])) $query->where('district',$data['district']);
            if(!empty($data['location'])) $query->where(fn($q)=>$q->where('title',$like,'%'.$data['location'].'%')->orWhere('description',$like,'%'.$data['location'].'%')->orWhere('nepaliTitle',$like,'%'.$data['location'].'%')->orWhere('nepaliDescription',$like,'%'.$data['location'].'%')->orWhere('transport_office',$like,'%'.$data['location'].'%')->orWhere('district',$like,'%'.$data['location'].'%'));
            if(!empty($data['days'])) $query->whereDisplayDateAtLeast(now()->subDays((int)$data['days']));
            if(($data['period'] ?? null)==='year') $query->whereDisplayDateAtLeast(now()->startOfYear());
            $query->orderByDisplayDate()->orderByDesc('id');
        }
        else $query->latest('id');
        $items=$type==='notice'
            ? \App\Support\PublicCache::remember('notices','list:'.md5(($data['q'] ?? '').'|'.($data['period'] ?? '').'|'.($data['category'] ?? '').'|'.($data['location'] ?? '').'|'.($data['office'] ?? '').'|'.($data['district'] ?? '').'|'.($data['days'] ?? '').'|'.max(1,(int)$request->query('page',1))),\App\Support\PublicCache::TTL_NOTICES,fn()=>clone $query->paginate(25)->withQueryString())
            : $query->paginate(12)->withQueryString();
        // "Last synced" is the last successful government-notice
        // check, not the newest notice edit: editing an old notice
        // must not make a stale feed look fresh.
        $history=app(\App\Services\ContentSourceHistory::class);
        $lastSynced=$type==='notice' ? $history->lastSuccessfulSync('government-notices') : null;
        $noticeStale=$type==='notice' && $history->isStale('government-notices');
        $noticeOffices=$type==='notice' ? \App\Models\Notice::visibleToLearners()->whereNotNull('transport_office')->distinct()->orderBy('transport_office')->pluck('transport_office') : collect();
        $noticeDistricts=$type==='notice' ? \App\Models\Notice::visibleToLearners()->whereNotNull('district')->distinct()->orderBy('district')->pluck('district') : collect();
        return view('learner.library',compact('type','title','field','intro','items','lastSynced','noticeStale','noticeOffices','noticeDistricts'));
    }
    public function show(string $type,int $id){
        abort_unless(isset(self::TYPES[$type]),404);[$class,$title,$field,$intro]=self::TYPES[$type];
        $query=$class::query();if($type==='notice')$query->visibleToLearners()->with('governmentImport');else $query->with('media');
        $item=$type==='notice'
            ? \App\Support\PublicCache::remember('notices','detail:'.$id,\App\Support\PublicCache::TTL_NOTICES,fn()=>clone $query->findOrFail($id))
            : $query->findOrFail($id);
        if($type==='notice' && auth()->check()) \App\Models\NoticeRead::firstOrCreate(['user_id'=>auth()->id(),'notice_id'=>$item->id],['read_at'=>now()]);
        $relatedQuery=$class::query()->where('id','!=',$item->id);
        if($type==='notice') $relatedQuery->visibleToLearners();
        $related=$relatedQuery->latest('id')->limit(3)->get();
        return view('learner.detail',compact('type','title','field','item','related'));
    }
    public function account(Request $request){
        $progress=app(\App\Services\LearnerProgress::class)->forUser($request->user()->id);
        $attempts=LearnerPracticeAttempt::where('user_id',$request->user()->id)->whereNotNull('completed_at')->latest('id')->paginate(10);
        $total=LearnerPracticeAttempt::where('user_id',$request->user()->id)->whereNotNull('completed_at')->count();
        $nextStep=app(\App\Services\LearnerNextStep::class)->forUser($request->user()->id);
        $enrollments=$request->user()->schoolMemberships()->where('role','Student')->with('school')->latest('id')->get();
        $premiumActive=$request->user()->hasPremium();
        // Same rule as User::hasPremium(): a practice enrollment only
        // carries Premium while the school is still practice.
        $schoolPremium=$enrollments->contains(fn($e)=>$e->isEnrollmentActive() && $e->school?->status==='Approved' && (!$e->isPracticeBooking() || $e->school->isPracticeBooking()));
        $reviewSummary=app(\App\Services\SpacedReview::class)->summary($request->user()->id);
        $studyPlan=app(\App\Services\StudyPlan::class)->forUser($request->user(),$reviewSummary['due']);
        return view('learner.account',compact('attempts','total','progress','nextStep','enrollments','premiumActive','schoolPremium','reviewSummary','studyPlan'));
    }
}
